<script setup lang="ts">
import { faArrowsRotate } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';

type LibrarySyncState = {
    active: boolean;
    syncing: string[];
    pendingFiles: number;
    totalFiles: number;
    currentFile: string | null;
};

const RELOAD_THROTTLE_MS = 5000;
const DIALOG_RETRY_MS = 2000;

const page = usePage<{
    librarySync?: LibrarySyncState | null;
    queueCount?: number;
}>();

const queueCount = computed(() => page.props.queueCount ?? 0);

const librarySync = computed<LibrarySyncState>(
    () =>
        page.props.librarySync ?? {
            active: false,
            syncing: [],
            pendingFiles: 0,
            totalFiles: 0,
            currentFile: null,
        },
);

const isActive = computed(() => librarySync.value.active);

const batchInitialPending = ref(0);

watch(
    () => librarySync.value.pendingFiles,
    (pending) => {
        if (pending <= 0) {
            batchInitialPending.value = 0;

            return;
        }

        if (
            batchInitialPending.value === 0 ||
            pending > batchInitialPending.value
        ) {
            batchInitialPending.value = pending;
        }
    },
    { immediate: true },
);

const batchTotal = computed(() =>
    Math.max(batchInitialPending.value, librarySync.value.pendingFiles),
);

const batchCompleted = computed(() =>
    Math.max(0, batchTotal.value - librarySync.value.pendingFiles),
);

const progressPercent = computed(() => {
    if (batchTotal.value <= 0) {
        return 0;
    }

    return Math.min(
        100,
        Math.round((batchCompleted.value / batchTotal.value) * 100),
    );
});

const isLibraryPage = computed(
    () =>
        page.component.startsWith('movies/') ||
        page.component.startsWith('series/') ||
        page.component.startsWith('wanted/'),
);

const shouldPoll = computed(
    () => isActive.value || (isLibraryPage.value && queueCount.value > 0),
);

const { start, stop } = usePoll(
    2000,
    { only: ['librarySync', 'queueCount', 'needsWorkCount', 'systemHealth'] },
    { autoStart: false },
);

watch(
    shouldPoll,
    (active) => {
        if (active) {
            start();
        } else {
            stop();
        }
    },
    { immediate: true },
);

let lastReloadAt = 0;
let reloadTimer: ReturnType<typeof setTimeout> | null = null;

function clearReloadTimer(): void {
    if (reloadTimer !== null) {
        clearTimeout(reloadTimer);
        reloadTimer = null;
    }
}

function hasOpenDialog(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    return (
        document.querySelector(
            '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]',
        ) !== null
    );
}

function scheduleLibraryReload(immediate: boolean): void {
    if (!isLibraryPage.value) {
        return;
    }

    if (hasOpenDialog()) {
        if (reloadTimer === null) {
            reloadTimer = setTimeout(() => {
                reloadTimer = null;
                scheduleLibraryReload(immediate);
            }, DIALOG_RETRY_MS);
        }

        return;
    }

    const elapsed = Date.now() - lastReloadAt;

    if (immediate || elapsed >= RELOAD_THROTTLE_MS) {
        clearReloadTimer();
        lastReloadAt = Date.now();
        router.reload();

        return;
    }

    if (reloadTimer === null) {
        reloadTimer = setTimeout(() => {
            reloadTimer = null;
            scheduleLibraryReload(false);
        }, RELOAD_THROTTLE_MS - elapsed);
    }
}

onUnmounted(clearReloadTimer);

watch(
    () => ({
        active: librarySync.value.active,
        syncingCount: librarySync.value.syncing.length,
        pendingFiles: librarySync.value.pendingFiles,
        queueCount: queueCount.value,
    }),
    (next, prev) => {
        if (!prev || !isLibraryPage.value) {
            return;
        }

        const finished = prev.active && !next.active;
        const syncCompleted = next.syncingCount < prev.syncingCount;
        const analysisProgressed = next.pendingFiles < prev.pendingFiles;
        const conversionCompleted = next.queueCount < prev.queueCount;

        if (finished || syncCompleted || conversionCompleted) {
            scheduleLibraryReload(true);
        } else if (analysisProgressed) {
            scheduleLibraryReload(false);
        }
    },
);
</script>

<template>
    <div
        v-if="isActive"
        class="mt-auto border-t border-sidebar-border py-2"
        data-test="sidebar-library-sync"
    >
        <div
            v-if="librarySync.syncing.length > 0"
            class="flex items-center gap-3 border-l-[3px] border-sky-400 px-5 py-2 text-[13px] text-sidebar-foreground dark:border-info"
        >
            <FontAwesomeIcon
                :icon="faArrowsRotate"
                spin
                class="shrink-0 text-sky-300 dark:text-info"
            />
            <span class="truncate">
                Syncing {{ librarySync.syncing.join(', ') }}…
            </span>
        </div>

        <div
            v-if="librarySync.pendingFiles === 1"
            class="flex flex-col gap-0.5 border-l-[3px] border-sky-400 px-5 py-2 text-[13px] text-sidebar-foreground dark:border-info"
        >
            <div class="flex items-center gap-3">
                <FontAwesomeIcon
                    :icon="faArrowsRotate"
                    spin
                    class="shrink-0 text-sky-300 dark:text-info"
                />
                <span class="truncate">Analysing file</span>
            </div>
            <div
                v-if="librarySync.currentFile"
                class="truncate pl-6 text-[11px] text-sidebar-foreground/75"
                :title="librarySync.currentFile"
            >
                {{ librarySync.currentFile }}
            </div>
        </div>

        <div
            v-else-if="librarySync.pendingFiles > 1"
            class="flex flex-col gap-1.5 border-l-[3px] border-sky-400 px-5 py-2 text-[13px] text-sidebar-foreground dark:border-info"
        >
            <div class="flex items-center gap-3">
                <FontAwesomeIcon
                    :icon="faArrowsRotate"
                    spin
                    class="shrink-0 text-sky-300 dark:text-info"
                />
                <span class="truncate">Analysing library</span>
            </div>
            <div
                role="progressbar"
                aria-label="Library analysis progress"
                :aria-valuenow="progressPercent"
                aria-valuemin="0"
                aria-valuemax="100"
                class="h-1 w-full overflow-hidden rounded-full bg-sidebar-accent"
            >
                <div
                    class="h-full bg-sky-400 transition-all duration-300 dark:bg-info"
                    :style="{ width: `${progressPercent}%` }"
                />
            </div>
            <div class="text-[11px] text-sidebar-foreground/75 tabular-nums">
                {{ librarySync.pendingFiles.toLocaleString() }} files remaining
            </div>
        </div>
    </div>
</template>
