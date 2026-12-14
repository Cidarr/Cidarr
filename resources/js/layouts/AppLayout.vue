<script setup lang="ts">
import { faArrowsRotate } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useEventListener, useMediaQuery } from '@vueuse/core';
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import AppHeader from '@/components/AppHeader.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import { Toaster } from '@/components/ui/sonner';
import { useAppearance } from '@/composables/useAppearance';
import { index as wantedIndex } from '@/routes/wanted';

type LibrarySyncState = {
    active: boolean;
    syncing: string[];
    pendingFiles: number;
    totalFiles: number;
    currentFile: string | null;
};

const page = usePage<{
    librarySync?: LibrarySyncState | null;
}>();

const { resolvedAppearance } = useAppearance();

const isMobile = useMediaQuery('(max-width: 767px)');
const isSidebarVisible = ref(false);
const appHeaderRef = ref<InstanceType<typeof AppHeader> | null>(null);

function closeSidebar(restoreFocus = false): void {
    if (!isSidebarVisible.value) {
        return;
    }

    isSidebarVisible.value = false;

    if (restoreFocus && isMobile.value) {
        void nextTick(() => {
            appHeaderRef.value?.focusSidebarToggle();
        });
    }
}

function toggleSidebar(): void {
    if (isSidebarVisible.value) {
        closeSidebar(true);

        return;
    }

    isSidebarVisible.value = true;
}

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

const mobileSyncLabel = computed<string | null>(() => {
    if (!librarySync.value.active) {
        return null;
    }

    if (librarySync.value.syncing.length > 0) {
        return `Syncing ${librarySync.value.syncing.join(', ')}…`;
    }

    if (librarySync.value.pendingFiles === 1) {
        return librarySync.value.currentFile
            ? `Analysing ${librarySync.value.currentFile}`
            : 'Analysing file…';
    }

    if (librarySync.value.pendingFiles > 1) {
        return `Analysing ${librarySync.value.pendingFiles.toLocaleString()} files remaining…`;
    }

    return null;
});

watch(isMobile, (mobile) => {
    if (!mobile && isSidebarVisible.value) {
        isSidebarVisible.value = false;
    }
});

watch(isSidebarVisible, async (visible) => {
    if (!visible || !isMobile.value) {
        return;
    }

    await nextTick();

    const sidebar = document.getElementById('app-sidebar');
    const focusTarget =
        sidebar?.querySelector<HTMLElement>('a[aria-current="page"]') ??
        sidebar?.querySelector<HTMLElement>('a[href], button:not(:disabled)');

    focusTarget?.focus();
});

const stopListening = router.on('navigate', () => {
    closeSidebar(false);
});

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && isSidebarVisible.value) {
        closeSidebar(true);
    }
});

onUnmounted(stopListening);
</script>

<template>
    <div class="flex h-dvh flex-col">
        <AppHeader
            ref="appHeaderRef"
            :is-sidebar-visible="isSidebarVisible"
            @toggle-sidebar="toggleSidebar"
        />

        <Link
            v-if="mobileSyncLabel && !isSidebarVisible"
            :href="wantedIndex()"
            class="flex shrink-0 items-center gap-2.5 border-b border-sidebar-border bg-sidebar px-4 py-1.5 text-xs text-sidebar-foreground transition-colors hover:bg-sidebar-accent hover:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset md:hidden"
            data-test="mobile-library-sync"
        >
            <FontAwesomeIcon
                :icon="faArrowsRotate"
                spin
                class="shrink-0 text-sky-300 dark:text-info"
            />
            <span role="status" aria-live="polite" class="truncate">
                {{ mobileSyncLabel }}
            </span>
        </Link>

        <div class="relative flex min-h-0 flex-1">
            <AppSidebar :is-visible="isSidebarVisible" />

            <div
                v-if="isSidebarVisible"
                aria-hidden="true"
                class="fixed inset-0 top-15 z-10 bg-black/50 transition-opacity md:hidden"
                @click="closeSidebar(true)"
            />

            <main
                :inert="(isMobile && isSidebarVisible) || undefined"
                class="flex min-w-0 flex-1 flex-col overflow-x-hidden"
            >
                <slot />
            </main>
        </div>

        <Toaster :theme="resolvedAppearance" close-button />
    </div>
</template>
