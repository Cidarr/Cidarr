<script setup lang="ts">
import {
    faArrowsRotate,
    faCheck,
    faCircleCheck,
    faCircleInfo,
    faCircleXmark,
    faClock,
    faCopy,
    faSpinner,
    faUser,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router, usePoll } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import TasksController from '@/actions/App/Http/Controllers/System/TasksController';
import EmptyState from '@/components/EmptyState.vue';
import FieldSet from '@/components/FieldSet.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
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
import { formatDurationHuman } from '@/lib/formatMedia';

type ScheduledTaskItem = {
    key: string;
    name: string;
    interval: string;
    lastExecution: string | null;
    lastDurationMs: number | null;
    lastStatus: string | null;
    lastMessage: string | null;
    nextExecution: string | null;
};

type RecentTaskRun = {
    id: number;
    task: string;
    name: string;
    trigger: 'scheduled' | 'manual';
    status: 'running' | 'completed' | 'failed';
    startedAt: string;
    finishedAt: string | null;
    durationMs: number | null;
    message: string | null;
};

const props = defineProps<{
    scheduled: ScheduledTaskItem[];
    recentRuns: RecentTaskRun[];
}>();

const isRefreshing = ref(false);
const runningKeys = ref<string[]>([]);
const inspectingRunId = ref<number | null>(null);

const inspectingRun = computed(
    () =>
        props.recentRuns.find((run) => run.id === inspectingRunId.value) ??
        null,
);

const { copy: copyMessage, copied: copiedMessage } = useClipboard({
    legacy: true,
});

const { formatDateCell, formatFutureDateCell, formatDateTime } =
    useDateFormat();

const hasRunningTask = computed(
    () =>
        props.recentRuns.some((run) => run.status === 'running') ||
        props.scheduled.some((task) => task.lastStatus === 'running'),
);

const { start: startPoll, stop: stopPoll } = usePoll(
    2000,
    { only: ['scheduled', 'recentRuns', 'systemHealth'] },
    { autoStart: false },
);

watch(
    hasRunningTask,
    (running) => {
        if (running) {
            startPoll();
        } else {
            stopPoll();
        }
    },
    { immediate: true },
);

const isInspectingOpen = computed({
    get: () => inspectingRun.value !== null,
    set: (open: boolean) => {
        if (!open) {
            inspectingRunId.value = null;
        }
    },
});

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['scheduled', 'recentRuns', 'systemHealth'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

function runTask(task: ScheduledTaskItem): void {
    if (runningKeys.value.includes(task.key)) {
        return;
    }

    runningKeys.value = [...runningKeys.value, task.key];

    router.post(
        TasksController.run.url(task.key),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                runningKeys.value = runningKeys.value.filter(
                    (key) => key !== task.key,
                );
            },
        },
    );
}

function formatRunDuration(durationMs: number | null): string {
    return formatDurationHuman(durationMs !== null ? durationMs / 1000 : null);
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Tasks" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                data-test="refresh-tasks"
                @click="refresh"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet legend="Scheduled">
                <div
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full min-w-[600px] text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="px-3 py-2.5 font-medium">Name</th>
                                <th class="w-28 px-3 py-2.5 font-medium">
                                    Interval
                                </th>
                                <th class="w-40 px-3 py-2.5 font-medium">
                                    Last Execution
                                </th>
                                <th class="w-32 px-3 py-2.5 font-medium">
                                    Last Duration
                                </th>
                                <th class="w-40 px-3 py-2.5 font-medium">
                                    Next Execution
                                </th>
                                <th class="w-12 px-3 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="task in scheduled"
                                :key="task.key"
                                class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                data-test="scheduled-task-row"
                            >
                                <td class="px-3 py-2.5">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span class="font-medium">{{
                                            task.name
                                        }}</span>
                                        <Badge
                                            v-if="
                                                task.lastStatus === 'running' ||
                                                runningKeys.includes(task.key)
                                            "
                                            variant="outline"
                                            class="px-1.5 py-0 text-[11px]"
                                            :data-test="`task-running-badge-${task.key}`"
                                        >
                                            <FontAwesomeIcon
                                                :icon="faSpinner"
                                                spin
                                                class="text-[10px]"
                                            />
                                            Running
                                        </Badge>
                                        <Badge
                                            v-else-if="
                                                task.lastStatus === 'failed'
                                            "
                                            variant="outline"
                                            class="border-destructive/50 px-1.5 py-0 text-[11px] text-destructive"
                                            :title="
                                                task.lastMessage ??
                                                'Last run failed'
                                            "
                                            :data-test="`task-failed-badge-${task.key}`"
                                        >
                                            <FontAwesomeIcon
                                                :icon="faCircleXmark"
                                                class="text-[10px]"
                                            />
                                            Failed
                                        </Badge>
                                    </div>
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                >
                                    {{ task.interval }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="formatDateTime(task.lastExecution)"
                                >
                                    {{ formatDateCell(task.lastExecution) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{ formatRunDuration(task.lastDurationMs) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="formatDateTime(task.nextExecution)"
                                >
                                    {{
                                        formatFutureDateCell(task.nextExecution)
                                    }}
                                </td>
                                <td class="px-3 py-2.5 text-right">
                                    <button
                                        type="button"
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                        :disabled="
                                            runningKeys.includes(task.key) ||
                                            task.lastStatus === 'running'
                                        "
                                        :title="`Run ${task.name}`"
                                        :aria-label="`Run ${task.name}`"
                                        :data-test="`run-task-${task.key}`"
                                        @click="runTask(task)"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faArrowsRotate"
                                            :spin="
                                                runningKeys.includes(
                                                    task.key,
                                                ) ||
                                                task.lastStatus === 'running'
                                            "
                                        />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </FieldSet>

            <FieldSet legend="Recent Runs">
                <EmptyState
                    v-if="recentRuns.length === 0"
                    :icon="faClock"
                    title="No tasks have run yet"
                    description="Run a task manually above or wait for the next scheduled execution."
                    data-test="recent-runs-empty"
                />

                <div
                    v-else
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full min-w-[640px] text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="w-10 px-3 py-2.5" />
                                <th class="w-full px-3 py-2.5 font-medium">
                                    Name
                                </th>
                                <th class="w-28 px-3 py-2.5 font-medium">
                                    Status
                                </th>
                                <th class="w-36 px-3 py-2.5 font-medium">
                                    Started
                                </th>
                                <th class="w-36 px-3 py-2.5 font-medium">
                                    Ended
                                </th>
                                <th class="w-28 px-3 py-2.5 font-medium">
                                    Duration
                                </th>
                                <th class="w-12 px-3 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="run in recentRuns"
                                :key="run.id"
                                tabindex="0"
                                class="cursor-pointer border-b border-border/40 last:border-b-0 hover:bg-accent/50 focus-visible:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                                data-test="recent-run-row"
                                @click="inspectingRunId = run.id"
                                @keydown.enter.self="inspectingRunId = run.id"
                                @keydown.space.prevent.self="
                                    inspectingRunId = run.id
                                "
                            >
                                <td
                                    class="px-3 py-2.5 text-center text-muted-foreground"
                                    :title="
                                        run.trigger === 'manual'
                                            ? 'Manual'
                                            : 'Scheduled'
                                    "
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            run.trigger === 'manual'
                                                ? faUser
                                                : faClock
                                        "
                                        class="text-xs"
                                    />
                                </td>
                                <td class="max-w-0 min-w-[220px] px-3 py-2.5">
                                    <div class="truncate font-medium">
                                        {{ run.name }}
                                    </div>
                                    <div
                                        v-if="run.message"
                                        class="truncate text-xs"
                                        :class="
                                            run.status === 'failed'
                                                ? 'text-destructive'
                                                : 'text-muted-foreground'
                                        "
                                        :title="run.message"
                                    >
                                        {{ run.message }}
                                    </div>
                                </td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <Badge
                                        v-if="run.status === 'completed'"
                                        variant="outline"
                                        class="border-success/50 text-success"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleCheck"
                                            class="mr-1 text-[10px]"
                                        />
                                        Completed
                                    </Badge>
                                    <Badge
                                        v-else-if="run.status === 'failed'"
                                        variant="outline"
                                        class="border-destructive/50 text-destructive"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleXmark"
                                            class="mr-1 text-[10px]"
                                        />
                                        Failed
                                    </Badge>
                                    <Badge v-else variant="outline">
                                        <FontAwesomeIcon
                                            :icon="faSpinner"
                                            spin
                                            class="mr-1 text-[10px]"
                                        />
                                        Running
                                    </Badge>
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="formatDateTime(run.startedAt)"
                                >
                                    {{ formatDateCell(run.startedAt) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="formatDateTime(run.finishedAt)"
                                >
                                    {{ formatDateCell(run.finishedAt) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{ formatRunDuration(run.durationMs) }}
                                </td>
                                <td class="px-3 py-2.5 text-right" @click.stop>
                                    <button
                                        type="button"
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :aria-label="`Inspect ${run.name} run`"
                                        title="Details"
                                        :data-test="`inspect-run-${run.id}`"
                                        @click="inspectingRunId = run.id"
                                    >
                                        <FontAwesomeIcon :icon="faCircleInfo" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </FieldSet>
        </PageContentBody>

        <Dialog v-model:open="isInspectingOpen">
            <DialogContent
                class="overflow-x-hidden overflow-y-auto sm:max-w-[650px]"
                data-test="task-run-details-dialog"
            >
                <template v-if="inspectingRun">
                    <DialogHeader>
                        <DialogTitle class="truncate pr-6">
                            {{ inspectingRun.name }}
                        </DialogTitle>
                        <DialogDescription>
                            {{
                                inspectingRun.trigger === 'manual'
                                    ? 'Manual run'
                                    : 'Scheduled run'
                            }}
                            · {{ formatDateTime(inspectingRun.startedAt) }}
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
                                <div class="font-medium capitalize">
                                    {{ inspectingRun.status }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Trigger
                                </div>
                                <div class="font-medium capitalize">
                                    {{ inspectingRun.trigger }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Duration
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{
                                        formatRunDuration(
                                            inspectingRun.durationMs,
                                        )
                                    }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Ended
                                </div>
                                <div
                                    class="font-medium"
                                    :title="
                                        formatDateTime(inspectingRun.finishedAt)
                                    "
                                >
                                    {{
                                        formatDateCell(inspectingRun.finishedAt)
                                    }}
                                </div>
                            </div>
                        </div>

                        <div v-if="inspectingRun.message">
                            <div
                                class="mb-1.5 flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-xs font-medium text-muted-foreground"
                                >
                                    {{
                                        inspectingRun.status === 'failed'
                                            ? 'Error output'
                                            : 'Output'
                                    }}
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="h-8 px-2.5 text-xs"
                                    @click="copyMessage(inspectingRun.message)"
                                >
                                    <FontAwesomeIcon
                                        :icon="copiedMessage ? faCheck : faCopy"
                                    />
                                    {{ copiedMessage ? 'Copied' : 'Copy' }}
                                </Button>
                            </div>
                            <pre
                                class="max-h-72 overflow-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap"
                                :class="
                                    inspectingRun.status === 'failed'
                                        ? 'text-destructive'
                                        : ''
                                "
                                >{{ inspectingRun.message }}</pre>
                        </div>
                        <p v-else class="text-xs text-muted-foreground">
                            No output was recorded for this run.
                        </p>
                    </div>
                </template>
            </DialogContent>
        </Dialog>
    </div>
</template>
