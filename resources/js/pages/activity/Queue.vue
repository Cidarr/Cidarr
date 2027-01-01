<script setup lang="ts">
import {
    faAnglesUp,
    faArrowsRotate,
    faBolt,
    faCheck,
    faCircleCheck,
    faCircleInfo,
    faCircleXmark,
    faClock,
    faClockRotateLeft,
    faCopy,
    faFilm,
    faGear,
    faGears,
    faListCheck,
    faPause,
    faPlay,
    faSpinner,
    faTrashCan,
    faTriangleExclamation,
    faTv,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import type { Ref } from 'vue';
import QueueController from '@/actions/App/Http/Controllers/Activity/QueueController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import WorkTypeBadge from '@/components/library/WorkTypeBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatDurationClock } from '@/lib/formatMedia';
import { history as historyRoute } from '@/routes/activity';
import { index as arrIndex } from '@/routes/settings/arr';
import { edit as editMediaManagement } from '@/routes/settings/media-management';
import { status as systemStatus } from '@/routes/system';
import { index as wantedIndex } from '@/routes/wanted';

type ConversionSource = {
    name: string;
    type: 'radarr' | 'sonarr';
};

type CompatibilityCheck = {
    area: string;
    label: string;
    passed: boolean;
    detail: string;
};

type QueuedConversion = {
    id: number;
    fileName: string;
    directory: string;
    path: string;
    mediaUrl: string | null;
    status: string;
    statusLabel: string;
    phaseDetail: string | null;
    workType: string | null;
    workTypeLabel: string | null;
    source: ConversionSource | null;
    percent: number | null;
    duration: number | null;
    secondsDone: number | null;
    speed: number | null;
    secondsLeft: number | null;
    steps: string[];
    checks: CompatibilityCheck[];
    command: string | null;
    createdAt: string | null;
    startedAt: string | null;
    pausedAt: string | null;
    pausedSeconds: number;
    cancelRequested: boolean;
    convertNow: boolean;
};

const props = defineProps<{
    hasArrConnections: boolean;
    encoderRunning: boolean;
    queuePaused: boolean;
    schedule: { isSet: boolean; isOpen: boolean; opensAt: string | null };
    conversions: QueuedConversion[];
}>();

const page = usePage<{ requireApproval?: boolean; needsWorkCount?: number }>();
const requireApproval = computed(() => Boolean(page.props.requireApproval));
const needsWorkCount = computed(() => page.props.needsWorkCount ?? 0);

const emptyDescription = computed(() => {
    if (!props.hasArrConnections) {
        return requireApproval.value
            ? 'Connect Radarr or Sonarr to get started. New imports wait in Needs Work until you convert them, because Approve Before Converting is on. Files that were already in your library are only converted when you choose to.'
            : 'Connect Radarr or Sonarr to get started. New imports for managed titles are then converted automatically. Files that were already in your library are only converted when you choose to.';
    }

    return requireApproval.value
        ? 'New imports and upgrades from Radarr and Sonarr wait in Needs Work until you convert them, because Approve Before Converting is on.'
        : 'New imports and upgrades from Radarr and Sonarr will appear here automatically.';
});

usePoll(2000, {
    only: [
        'conversions',
        'queueCount',
        'encoderRunning',
        'queuePaused',
        'schedule',
        'needsWorkCount',
        'systemHealth',
    ],
});

const cancellingIds = ref<number[]>([]);
const movingIds = ref<number[]>([]);
const convertingNowIds = ref<number[]>([]);
const isRefreshing = ref(false);
const isTogglingPause = ref(false);
const isClearing = ref(false);
const isClearDialogOpen = ref(false);
const inspectingId = ref<number | null>(null);
const confirmCancelTarget = ref<QueuedConversion | null>(null);
const now = ref(Date.now());
let clockTimer: ReturnType<typeof setInterval> | null = null;

const { copy: copyCommand, copied: copiedCommand } = useClipboard({
    legacy: true,
});

onMounted(() => {
    clockTimer = setInterval(() => {
        now.value = Date.now();
    }, 1000);
});

onUnmounted(() => {
    if (clockTimer !== null) {
        clearInterval(clockTimer);
    }
});

const activeConversions = computed(() =>
    props.conversions.filter((conversion) => conversion.status !== 'queued'),
);

const queuedConversions = computed(() =>
    props.conversions.filter((conversion) => conversion.status === 'queued'),
);

const isWaitingForHours = computed(
    () =>
        !props.schedule.isOpen &&
        props.conversions.some((conversion) => !conversion.convertNow),
);

const inspecting = computed(
    () =>
        props.conversions.find(
            (conversion) => conversion.id === inspectingId.value,
        ) ?? null,
);

const inspectingFailedChecks = computed(
    () => inspecting.value?.checks.filter((check) => !check.passed) ?? [],
);

const inspectingPassedChecks = computed(
    () => inspecting.value?.checks.filter((check) => check.passed) ?? [],
);

const isInspectingOpen = computed({
    get: () => inspecting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            inspectingId.value = null;
        }
    },
});

const isCancelDialogOpen = computed({
    get: () => confirmCancelTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            confirmCancelTarget.value = null;
        }
    },
});

const isCancelDialogLoading = computed(
    () =>
        confirmCancelTarget.value !== null &&
        cancellingIds.value.includes(confirmCancelTarget.value.id),
);

const clearDescription = computed(() => {
    const count = queuedConversions.value.length;
    const files =
        count === 1 ? 'the 1 waiting file' : `all ${count} waiting files`;
    const running =
        activeConversions.value.length === 0
            ? ''
            : activeConversions.value.length === 1
              ? ' The file that is converting now continues.'
              : ' The files that are converting now continue.';

    return `This removes ${files} from the queue. Nothing is deleted from disk.${running}`;
});

const toolbarSummary = computed(() => {
    const parts: string[] = [];

    if (activeConversions.value.length > 0) {
        parts.push(`${activeConversions.value.length} active`);
    }

    if (queuedConversions.value.length > 0) {
        parts.push(`${queuedConversions.value.length} queued`);
    }

    return parts.join(' · ');
});

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: [
            'conversions',
            'queueCount',
            'encoderRunning',
            'queuePaused',
            'schedule',
            'needsWorkCount',
            'systemHealth',
        ],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

function togglePause(): void {
    if (isTogglingPause.value) {
        return;
    }

    isTogglingPause.value = true;

    router.post(
        props.queuePaused
            ? QueueController.resume.url()
            : QueueController.pause.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isTogglingPause.value = false;
            },
        },
    );
}

function confirmClear(): void {
    if (isClearing.value) {
        return;
    }

    isClearing.value = true;

    router.post(
        QueueController.clear.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                isClearDialogOpen.value = false;
            },
            onFinish: () => {
                isClearing.value = false;
            },
        },
    );
}

function elapsedSeconds(conversion: QueuedConversion): number | null {
    if (!conversion.startedAt) {
        return null;
    }

    const until = conversion.pausedAt
        ? new Date(conversion.pausedAt).getTime()
        : now.value;

    return Math.max(
        0,
        (until - new Date(conversion.startedAt).getTime()) / 1000 -
            conversion.pausedSeconds,
    );
}

const { formatDateCell, formatDateTime } = useDateFormat();

function isFinalizing(conversion: QueuedConversion): boolean {
    return (
        conversion.status === 'verifying' || conversion.status === 'replacing'
    );
}

function phaseStatusMessage(conversion: QueuedConversion): string {
    if (conversion.status === 'replacing') {
        return 'Replacing original file with converted output…';
    }

    return 'Verifying output before replacing original…';
}

function previewSteps(steps: string[]): string[] {
    const isMutating = (step: string): boolean =>
        !/^Copy\b/i.test(step) || /\b(rewrite|strip)\b/i.test(step);
    const mutating = steps.filter(isMutating);
    const copyOnly = steps.filter((step) => !isMutating(step));

    return [...mutating, ...copyOnly].slice(0, 2);
}

function canConvertNow(conversion: QueuedConversion): boolean {
    if (!props.schedule.isSet || conversion.convertNow) {
        return false;
    }

    return (
        conversion.status === 'queued' ||
        (conversion.pausedAt !== null &&
            !props.schedule.isOpen &&
            !conversion.cancelRequested)
    );
}

function moveToTop(conversion: QueuedConversion): void {
    postOnce(
        QueueController.moveToTop.url(conversion.id),
        conversion,
        movingIds,
    );
}

function convertNow(conversion: QueuedConversion): void {
    postOnce(
        QueueController.convertNow.url(conversion.id),
        conversion,
        convertingNowIds,
    );
}

function canCancel(conversion: QueuedConversion): boolean {
    return (
        ['queued', 'sampling', 'converting'].includes(conversion.status) &&
        !conversion.cancelRequested
    );
}

function requestCancel(conversion: QueuedConversion): void {
    if (cancellingIds.value.includes(conversion.id)) {
        return;
    }

    if (['sampling', 'converting'].includes(conversion.status)) {
        confirmCancelTarget.value = conversion;

        return;
    }

    executeCancel(conversion);
}

function confirmActiveCancel(): void {
    if (!confirmCancelTarget.value) {
        return;
    }

    executeCancel(confirmCancelTarget.value, () => {
        confirmCancelTarget.value = null;
    });
}

function executeCancel(
    conversion: QueuedConversion,
    onSuccess?: () => void,
): void {
    postOnce(
        QueueController.cancel.url(conversion.id),
        conversion,
        cancellingIds,
        onSuccess,
    );
}

function postOnce(
    url: string,
    conversion: QueuedConversion,
    pendingIds: Ref<number[]>,
    onSuccess?: () => void,
): void {
    if (pendingIds.value.includes(conversion.id)) {
        return;
    }

    pendingIds.value = [...pendingIds.value, conversion.id];

    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                onSuccess?.();
            },
            onFinish: () => {
                pendingIds.value = pendingIds.value.filter(
                    (id) => id !== conversion.id,
                );
            },
        },
    );
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Queue" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                @click="refresh"
            />
            <PageToolbarButton
                :label="queuePaused ? 'Resume' : 'Pause'"
                :icon="queuePaused ? faPlay : faPause"
                :is-spinning="isTogglingPause"
                data-test="queue-toggle-pause"
                @click="togglePause"
            />
            <PageToolbarButton
                label="Clear Queue"
                :icon="faTrashCan"
                :is-spinning="isClearing"
                :is-disabled="queuedConversions.length === 0"
                data-test="clear-queue"
                @click="isClearDialogOpen = true"
            />

            <template #right>
                <span
                    v-if="toolbarSummary"
                    class="flex items-center text-xs text-toolbar-foreground/80"
                >
                    {{ toolbarSummary }}
                </span>
            </template>
        </PageToolbar>

        <PageContentBody>
            <Alert
                v-if="queuePaused"
                class="mb-5 border-warning/40 bg-warning/10"
                data-test="queue-paused-notice"
            >
                <FontAwesomeIcon :icon="faPause" class="text-warning" />
                <AlertDescription class="inline">
                    The queue is paused. New imports are still added, but
                    nothing is converted until you select Resume.
                </AlertDescription>
            </Alert>

            <Alert
                v-else-if="isWaitingForHours"
                class="mb-5 border-info/40 bg-info/10"
                data-test="queue-outside-hours-notice"
            >
                <FontAwesomeIcon :icon="faClock" class="text-info" />
                <AlertDescription class="inline">
                    The queue is waiting for your
                    <Link
                        :href="editMediaManagement()"
                        class="text-link hover:text-link-hover hover:underline"
                    >
                        conversion hours</Link
                    >.
                    <template v-if="schedule.opensAt">
                        Converting continues on
                        {{ formatDateTime(schedule.opensAt) }}.
                    </template>
                    Select
                    <FontAwesomeIcon :icon="faBolt" class="mx-0.5" />
                    Convert Now on a file if you don't want to wait.
                </AlertDescription>
            </Alert>

            <Alert
                v-if="!encoderRunning && queuedConversions.length > 0"
                class="mb-5 border-warning/40 bg-warning/10"
                data-test="encoder-stopped-warning"
            >
                <FontAwesomeIcon
                    :icon="faTriangleExclamation"
                    class="text-warning"
                />
                <AlertDescription class="inline">
                    The Cidarr encoder service does not appear to be running.
                    Queued conversions won't start until it is running. Check
                    <Link
                        :href="systemStatus()"
                        class="text-link hover:text-link-hover hover:underline"
                    >
                        System Status
                    </Link>
                    for details.
                </AlertDescription>
            </Alert>

            <EmptyState
                v-if="conversions.length === 0"
                :icon="hasArrConnections ? faCircleCheck : faFilm"
                :variant="hasArrConnections ? 'success' : 'info'"
                :title="
                    hasArrConnections ? 'Queue is empty' : 'Welcome to Cidarr'
                "
                :description="emptyDescription"
                data-test="queue-empty"
            >
                <template v-if="!hasArrConnections" #actions>
                    <Button as-child size="sm" data-test="queue-connect-radarr">
                        <Link :href="arrIndex('radarr')">
                            <FontAwesomeIcon :icon="faFilm" />
                            Connect Radarr
                        </Link>
                    </Button>
                    <Button as-child size="sm" data-test="queue-connect-sonarr">
                        <Link :href="arrIndex('sonarr')">
                            <FontAwesomeIcon :icon="faTv" />
                            Connect Sonarr
                        </Link>
                    </Button>
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        data-test="queue-media-management"
                    >
                        <Link :href="editMediaManagement()">
                            <FontAwesomeIcon :icon="faGears" />
                            Media Management
                        </Link>
                    </Button>
                </template>
                <template v-else #actions>
                    <Button
                        as-child
                        :variant="needsWorkCount > 0 ? 'default' : 'outline'"
                        size="sm"
                        data-test="queue-view-needs-work"
                    >
                        <Link :href="wantedIndex()">
                            <FontAwesomeIcon :icon="faListCheck" />
                            View Needs Work
                            <span
                                v-if="needsWorkCount > 0"
                                class="rounded-full bg-primary-foreground/20 px-1.5 py-0.5 text-[11px] leading-none tabular-nums"
                                data-test="queue-needs-work-count"
                            >
                                {{ needsWorkCount }}
                            </span>
                        </Link>
                    </Button>
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        data-test="queue-view-history"
                    >
                        <Link :href="historyRoute()">
                            <FontAwesomeIcon :icon="faClockRotateLeft" />
                            View History
                        </Link>
                    </Button>
                </template>
            </EmptyState>

            <div v-else class="space-y-6">
                <section v-if="activeConversions.length > 0" class="space-y-3">
                    <div
                        v-for="conversion in activeConversions"
                        :key="conversion.id"
                        class="rounded-[4px] bg-card p-4 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                        :data-test="`queue-row-${conversion.id}`"
                    >
                        <div
                            class="mb-2 flex flex-wrap items-center justify-between gap-2"
                        >
                            <div class="flex flex-wrap items-center gap-1.5">
                                <Badge
                                    v-if="conversion.cancelRequested"
                                    variant="outline"
                                    class="border-destructive/60 text-destructive"
                                >
                                    <FontAwesomeIcon :icon="faSpinner" spin />
                                    Cancelling
                                </Badge>
                                <Badge
                                    v-else-if="conversion.pausedAt"
                                    variant="outline"
                                    class="border-warning/60 text-warning"
                                >
                                    <FontAwesomeIcon :icon="faPause" />
                                    Paused
                                </Badge>
                                <Badge
                                    v-else-if="conversion.status === 'sampling'"
                                    variant="outline"
                                    class="border-primary/60 text-primary"
                                >
                                    <FontAwesomeIcon :icon="faSpinner" spin />
                                    {{ conversion.statusLabel }}
                                </Badge>
                                <Badge
                                    v-else-if="
                                        conversion.status === 'converting'
                                    "
                                    variant="default"
                                >
                                    <FontAwesomeIcon :icon="faGear" spin />
                                    {{ conversion.statusLabel }}
                                </Badge>
                                <Badge
                                    v-else-if="
                                        conversion.status === 'verifying'
                                    "
                                    variant="outline"
                                    class="border-warning/60 text-warning"
                                >
                                    <FontAwesomeIcon :icon="faSpinner" spin />
                                    {{ conversion.statusLabel }}
                                </Badge>
                                <Badge
                                    v-else
                                    variant="outline"
                                    class="border-success/50 text-success"
                                >
                                    <FontAwesomeIcon :icon="faSpinner" spin />
                                    {{ conversion.statusLabel }}
                                </Badge>

                                <Badge
                                    v-if="conversion.source"
                                    variant="outline"
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            conversion.source.type === 'sonarr'
                                                ? faTv
                                                : faFilm
                                        "
                                    />
                                    {{ conversion.source.name }}
                                </Badge>

                                <WorkTypeBadge
                                    v-if="conversion.workType"
                                    :work-type="conversion.workType"
                                    :label="
                                        conversion.workTypeLabel ?? undefined
                                    "
                                />
                            </div>

                            <div class="flex items-center gap-1">
                                <Button
                                    v-if="
                                        conversion.steps.length > 0 ||
                                        conversion.checks.length > 0 ||
                                        conversion.command
                                    "
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    :data-test="`inspect-conversion-${conversion.id}`"
                                    @click="inspectingId = conversion.id"
                                >
                                    <FontAwesomeIcon :icon="faCircleInfo" />
                                    Details
                                </Button>
                                <Button
                                    v-if="canConvertNow(conversion)"
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    title="Continue without waiting for the conversion hours"
                                    :disabled="
                                        convertingNowIds.includes(conversion.id)
                                    "
                                    :data-test="`convert-now-${conversion.id}`"
                                    @click="convertNow(conversion)"
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            convertingNowIds.includes(
                                                conversion.id,
                                            )
                                                ? faSpinner
                                                : faBolt
                                        "
                                        :spin="
                                            convertingNowIds.includes(
                                                conversion.id,
                                            )
                                        "
                                    />
                                    Convert Now
                                </Button>
                                <Button
                                    v-if="canCancel(conversion)"
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="text-muted-foreground hover:text-destructive"
                                    :disabled="
                                        cancellingIds.includes(conversion.id)
                                    "
                                    :aria-label="`Remove ${conversion.fileName} from the queue`"
                                    :data-test="`cancel-conversion-${conversion.id}`"
                                    @click="requestCancel(conversion)"
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            cancellingIds.includes(
                                                conversion.id,
                                            )
                                                ? faSpinner
                                                : faXmark
                                        "
                                        :spin="
                                            cancellingIds.includes(
                                                conversion.id,
                                            )
                                        "
                                    />
                                    Cancel
                                </Button>
                            </div>
                        </div>

                        <div class="mb-3 min-w-0">
                            <div
                                class="truncate text-lg font-normal"
                                :title="conversion.fileName"
                            >
                                <Link
                                    v-if="conversion.mediaUrl"
                                    :href="conversion.mediaUrl"
                                    class="text-link hover:text-link-hover hover:underline"
                                >
                                    {{ conversion.fileName }}
                                </Link>
                                <template v-else>
                                    {{ conversion.fileName }}
                                </template>
                            </div>
                            <div
                                class="truncate text-xs text-muted-foreground"
                                :title="conversion.path"
                            >
                                {{ conversion.directory }}
                            </div>
                        </div>

                        <div
                            v-if="
                                conversion.status === 'sampling' ||
                                (conversion.phaseDetail &&
                                    conversion.percent === null)
                            "
                            class="mb-2.5"
                        >
                            <div
                                class="relative h-5 overflow-hidden rounded-[4px] bg-muted"
                                role="progressbar"
                                aria-busy="true"
                                :aria-valuetext="
                                    conversion.phaseDetail ??
                                    'Sampling video to pick optimal quality…'
                                "
                                data-test="sampling-progress"
                            >
                                <div
                                    class="h-full w-full bg-primary/80"
                                    :class="{
                                        'animate-pulse': !conversion.pausedAt,
                                    }"
                                />
                                <span
                                    class="absolute inset-0 truncate px-2 text-center text-xs leading-5 font-medium text-primary-foreground"
                                >
                                    {{
                                        conversion.phaseDetail ??
                                        'Sampling video to pick optimal quality…'
                                    }}
                                </span>
                            </div>
                        </div>

                        <div
                            v-else-if="isFinalizing(conversion)"
                            class="mb-2.5"
                        >
                            <div
                                class="relative h-5 overflow-hidden rounded-[4px] bg-muted"
                                role="progressbar"
                                aria-busy="true"
                                :aria-valuetext="phaseStatusMessage(conversion)"
                                data-test="finalizing-progress"
                            >
                                <div
                                    class="h-full w-full animate-pulse"
                                    :class="
                                        conversion.status === 'replacing'
                                            ? 'bg-success'
                                            : 'bg-warning'
                                    "
                                />
                                <span
                                    class="absolute inset-0 truncate px-2 text-center text-xs leading-5 font-medium text-white dark:text-neutral-950"
                                >
                                    {{ phaseStatusMessage(conversion) }}
                                </span>
                            </div>
                        </div>

                        <div
                            v-else-if="conversion.percent !== null"
                            class="relative mb-2.5 h-5 overflow-hidden rounded-[4px] bg-muted"
                            role="progressbar"
                            :aria-valuenow="conversion.percent"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <span
                                class="absolute inset-0 text-center text-xs leading-5 font-medium text-foreground"
                            >
                                {{ conversion.percent.toFixed(1) }}%
                            </span>
                            <div
                                class="h-full bg-primary transition-[width] duration-500"
                                :style="{ width: `${conversion.percent}%` }"
                            />
                            <span
                                aria-hidden="true"
                                class="absolute inset-0 text-center text-xs leading-5 font-medium text-primary-foreground transition-[clip-path] duration-500"
                                :style="{
                                    clipPath: `inset(0 ${100 - conversion.percent}% 0 0)`,
                                }"
                            >
                                {{ conversion.percent.toFixed(1) }}%
                            </span>
                        </div>

                        <div
                            class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-muted-foreground"
                        >
                            <span
                                v-if="
                                    conversion.phaseDetail &&
                                    conversion.percent !== null
                                "
                                class="font-medium text-foreground tabular-nums"
                                data-test="phase-detail"
                            >
                                {{ conversion.phaseDetail }}
                            </span>
                            <span
                                v-else-if="
                                    conversion.secondsDone !== null &&
                                    conversion.duration !== null
                                "
                            >
                                Position:
                                <strong class="font-medium text-foreground">
                                    {{
                                        formatDurationClock(
                                            conversion.secondsDone,
                                        )
                                    }}
                                    /
                                    {{
                                        formatDurationClock(conversion.duration)
                                    }}
                                </strong>
                            </span>
                            <span v-if="conversion.speed !== null">
                                Speed:
                                <strong class="font-medium text-foreground">
                                    {{ conversion.speed.toFixed(1) }}×
                                </strong>
                            </span>
                            <span v-if="conversion.startedAt">
                                {{
                                    conversion.status === 'sampling'
                                        ? 'Time sampling:'
                                        : 'Time converting:'
                                }}
                                <strong
                                    class="font-medium text-foreground tabular-nums"
                                >
                                    {{
                                        formatDurationClock(
                                            elapsedSeconds(conversion),
                                        )
                                    }}
                                </strong>
                            </span>
                            <span v-if="conversion.secondsLeft !== null">
                                Time left:
                                <strong
                                    class="font-medium text-foreground tabular-nums"
                                >
                                    {{
                                        formatDurationClock(
                                            conversion.secondsLeft,
                                        )
                                    }}
                                </strong>
                            </span>
                        </div>

                        <div
                            v-if="conversion.steps.length > 0"
                            class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-border/50 pt-2.5 text-xs text-muted-foreground"
                        >
                            <span class="truncate">
                                {{ previewSteps(conversion.steps).join(' · ') }}
                            </span>
                            <button
                                v-if="conversion.steps.length > 2"
                                type="button"
                                class="shrink-0 text-link hover:text-link-hover hover:underline"
                                @click="inspectingId = conversion.id"
                            >
                                +{{ conversion.steps.length - 2 }} more
                            </button>
                        </div>
                    </div>
                </section>

                <section v-if="queuedConversions.length > 0">
                    <h2 class="mb-2 text-sm font-medium text-muted-foreground">
                        {{
                            activeConversions.length > 0
                                ? `Up next (${queuedConversions.length})`
                                : `Queued (${queuedConversions.length})`
                        }}
                    </h2>

                    <div
                        class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <table class="w-full min-w-[680px] text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="px-3 py-2.5 font-medium">
                                        Source
                                    </th>
                                    <th class="w-full px-3 py-2.5 font-medium">
                                        File
                                    </th>
                                    <th
                                        class="px-3 py-2.5 font-medium whitespace-nowrap"
                                    >
                                        Change type
                                    </th>
                                    <th
                                        class="px-3 py-2.5 font-medium whitespace-nowrap"
                                    >
                                        Queued
                                    </th>
                                    <th class="px-3 py-2.5" />
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(
                                        conversion, index
                                    ) in queuedConversions"
                                    :key="conversion.id"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    :data-test="`queue-row-${conversion.id}`"
                                >
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <Badge
                                            v-if="conversion.source"
                                            variant="outline"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    conversion.source.type ===
                                                    'sonarr'
                                                        ? faTv
                                                        : faFilm
                                                "
                                            />
                                            {{ conversion.source.name }}
                                        </Badge>
                                        <span
                                            v-else
                                            class="text-xs text-muted-foreground"
                                        >
                                            Manual
                                        </span>
                                    </td>
                                    <td
                                        class="max-w-0 min-w-[220px] px-3 py-2.5"
                                    >
                                        <div
                                            class="truncate"
                                            :title="conversion.fileName"
                                        >
                                            <Link
                                                v-if="conversion.mediaUrl"
                                                :href="conversion.mediaUrl"
                                                class="text-link hover:text-link-hover hover:underline"
                                            >
                                                {{ conversion.fileName }}
                                            </Link>
                                            <template v-else>
                                                {{ conversion.fileName }}
                                            </template>
                                        </div>
                                        <div
                                            class="truncate text-xs text-muted-foreground"
                                            :title="conversion.path"
                                        >
                                            {{ conversion.directory }}
                                        </div>
                                    </td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <WorkTypeBadge
                                            v-if="conversion.workType"
                                            :work-type="conversion.workType"
                                            :label="
                                                conversion.workTypeLabel ??
                                                undefined
                                            "
                                            size="sm"
                                        />
                                        <span
                                            v-else
                                            class="text-xs text-muted-foreground"
                                        >
                                            —
                                        </span>
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                        :title="
                                            formatDateTime(conversion.createdAt)
                                        "
                                    >
                                        {{
                                            formatDateCell(
                                                conversion.createdAt,
                                                now,
                                            )
                                        }}
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-right whitespace-nowrap"
                                    >
                                        <button
                                            v-if="index > 0"
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                            :disabled="
                                                movingIds.includes(
                                                    conversion.id,
                                                )
                                            "
                                            title="Move to Top"
                                            :aria-label="`Move ${conversion.fileName} to the top of the queue`"
                                            :data-test="`move-to-top-${conversion.id}`"
                                            @click="moveToTop(conversion)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    movingIds.includes(
                                                        conversion.id,
                                                    )
                                                        ? faSpinner
                                                        : faAnglesUp
                                                "
                                                :spin="
                                                    movingIds.includes(
                                                        conversion.id,
                                                    )
                                                "
                                            />
                                        </button>
                                        <Badge
                                            v-if="conversion.convertNow"
                                            variant="outline"
                                            class="mr-1 border-info/60 text-info"
                                            title="Converts without waiting for the conversion hours"
                                        >
                                            <FontAwesomeIcon :icon="faBolt" />
                                            Convert Now
                                        </Badge>
                                        <button
                                            v-if="canConvertNow(conversion)"
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                            :disabled="
                                                convertingNowIds.includes(
                                                    conversion.id,
                                                )
                                            "
                                            title="Convert Now, without waiting for the conversion hours"
                                            :aria-label="`Convert ${conversion.fileName} now, without waiting for the conversion hours`"
                                            :data-test="`convert-now-${conversion.id}`"
                                            @click="convertNow(conversion)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    convertingNowIds.includes(
                                                        conversion.id,
                                                    )
                                                        ? faSpinner
                                                        : faBolt
                                                "
                                                :spin="
                                                    convertingNowIds.includes(
                                                        conversion.id,
                                                    )
                                                "
                                            />
                                        </button>
                                        <button
                                            v-if="canCancel(conversion)"
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-destructive focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                            :disabled="
                                                cancellingIds.includes(
                                                    conversion.id,
                                                )
                                            "
                                            title="Remove from queue"
                                            :aria-label="`Remove ${conversion.fileName} from the queue`"
                                            :data-test="`cancel-conversion-${conversion.id}`"
                                            @click="requestCancel(conversion)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    cancellingIds.includes(
                                                        conversion.id,
                                                    )
                                                        ? faSpinner
                                                        : faXmark
                                                "
                                                :spin="
                                                    cancellingIds.includes(
                                                        conversion.id,
                                                    )
                                                "
                                            />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </PageContentBody>

        <Dialog v-model:open="isInspectingOpen">
            <DialogContent
                class="overflow-x-hidden overflow-y-auto sm:max-w-[650px]"
            >
                <template v-if="inspecting">
                    <DialogHeader>
                        <DialogTitle
                            class="truncate pr-6"
                            :title="inspecting.fileName"
                        >
                            <Link
                                v-if="inspecting.mediaUrl"
                                :href="inspecting.mediaUrl"
                                class="text-link hover:text-link-hover hover:underline"
                            >
                                {{ inspecting.fileName }}
                            </Link>
                            <template v-else>
                                {{ inspecting.fileName }}
                            </template>
                        </DialogTitle>
                        <DialogDescription class="font-mono text-xs break-all">
                            {{ inspecting.path }}
                        </DialogDescription>
                    </DialogHeader>

                    <div class="space-y-4 text-sm">
                        <div
                            class="grid grid-cols-2 gap-3 rounded-[4px] bg-muted/50 p-3 sm:grid-cols-4"
                        >
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Status
                                </div>
                                <div class="font-medium">
                                    {{
                                        inspecting.cancelRequested
                                            ? 'Cancelling'
                                            : inspecting.statusLabel
                                    }}
                                </div>
                            </div>
                            <div v-if="inspecting.workType">
                                <div class="text-xs text-muted-foreground">
                                    Change type
                                </div>
                                <div class="mt-0.5">
                                    <WorkTypeBadge
                                        :work-type="inspecting.workType"
                                        :label="
                                            inspecting.workTypeLabel ??
                                            undefined
                                        "
                                        size="sm"
                                    />
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Source
                                </div>
                                <div class="font-medium">
                                    {{ inspecting.source?.name ?? 'Manual' }}
                                </div>
                            </div>
                            <div v-if="inspecting.startedAt">
                                <div class="text-xs text-muted-foreground">
                                    Time converting
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{
                                        formatDurationClock(
                                            elapsedSeconds(inspecting),
                                        )
                                    }}
                                </div>
                            </div>
                            <div v-else-if="inspecting.duration !== null">
                                <div class="text-xs text-muted-foreground">
                                    Duration
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{
                                        formatDurationClock(inspecting.duration)
                                    }}
                                </div>
                            </div>
                            <div v-if="inspecting.speed !== null">
                                <div class="text-xs text-muted-foreground">
                                    Speed
                                </div>
                                <div class="font-medium">
                                    {{ inspecting.speed.toFixed(1) }}×
                                </div>
                            </div>
                        </div>

                        <div v-if="inspecting.checks.length > 0">
                            <div
                                class="mb-2 flex items-center justify-between gap-2"
                            >
                                <h3
                                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                                >
                                    Profile checks
                                </h3>
                                <span class="text-xs text-muted-foreground">
                                    <span
                                        v-if="inspectingFailedChecks.length > 0"
                                        class="text-destructive"
                                    >
                                        {{ inspectingFailedChecks.length }}
                                        failed
                                    </span>
                                    <template
                                        v-if="
                                            inspectingFailedChecks.length > 0 &&
                                            inspectingPassedChecks.length > 0
                                        "
                                    >
                                        ·
                                    </template>
                                    <span
                                        v-if="inspectingPassedChecks.length > 0"
                                        class="text-success"
                                    >
                                        {{ inspectingPassedChecks.length }}
                                        passed
                                    </span>
                                </span>
                            </div>

                            <ul
                                class="divide-y divide-border/40 rounded-[4px] border border-border/50"
                            >
                                <li
                                    v-for="(check, index) in [
                                        ...inspectingFailedChecks,
                                        ...inspectingPassedChecks,
                                    ]"
                                    :key="index"
                                    class="flex items-start gap-2.5 px-3 py-2 text-xs"
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            check.passed
                                                ? faCircleCheck
                                                : faCircleXmark
                                        "
                                        class="mt-0.5 shrink-0"
                                        :class="
                                            check.passed
                                                ? 'text-success'
                                                : 'text-destructive'
                                        "
                                    />
                                    <span class="w-28 shrink-0 font-medium">
                                        {{ check.label }}
                                    </span>
                                    <span
                                        class="min-w-0 flex-1"
                                        :class="
                                            check.passed
                                                ? 'text-muted-foreground'
                                                : 'text-foreground'
                                        "
                                    >
                                        {{ check.detail }}
                                    </span>
                                </li>
                            </ul>
                        </div>

                        <div v-if="inspecting.steps.length > 0">
                            <h3
                                class="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                            >
                                Conversion plan
                            </h3>
                            <ul class="space-y-1.5 text-sm">
                                <li
                                    v-for="(step, index) in inspecting.steps"
                                    :key="index"
                                    class="flex gap-2"
                                >
                                    <span class="text-muted-foreground">•</span>
                                    <span>{{ step }}</span>
                                </li>
                            </ul>
                        </div>

                        <details v-if="inspecting.command" class="text-xs">
                            <summary
                                class="cursor-pointer font-medium text-muted-foreground hover:text-foreground"
                            >
                                ffmpeg command
                            </summary>
                            <div class="mt-2 space-y-1.5">
                                <div class="flex justify-end">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        class="h-8 px-2.5 text-xs"
                                        @click="copyCommand(inspecting.command)"
                                    >
                                        <FontAwesomeIcon
                                            :icon="
                                                copiedCommand ? faCheck : faCopy
                                            "
                                        />
                                        {{ copiedCommand ? 'Copied' : 'Copy' }}
                                    </Button>
                                </div>
                                <pre
                                    class="overflow-x-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-all whitespace-pre-wrap"
                                    >{{ inspecting.command }}</pre>
                            </div>
                        </details>
                    </div>
                </template>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isCancelDialogOpen"
            title="Cancel conversion?"
            :description="
                confirmCancelTarget
                    ? `Stop converting ${confirmCancelTarget.fileName}? Any encoding progress will be discarded.`
                    : ''
            "
            confirm-label="Cancel Conversion"
            variant="destructive"
            :loading="isCancelDialogLoading"
            @confirm="confirmActiveCancel"
        />

        <ConfirmDialog
            v-model:open="isClearDialogOpen"
            title="Clear the queue?"
            :description="clearDescription"
            confirm-label="Clear Queue"
            variant="destructive"
            :loading="isClearing"
            @confirm="confirmClear"
        />
    </div>
</template>
