<script setup lang="ts">
import {
    faArrowsRotate,
    faCircleCheck,
    faCircleXmark,
    faClock,
    faUser,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import TasksController from '@/actions/App/Http/Controllers/System/TasksController';
import FieldSet from '@/components/FieldSet.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import { Badge } from '@/components/ui/badge';
import { useDateFormat } from '@/composables/useDateFormat';

type ScheduledTaskItem = {
    key: string;
    name: string;
    interval: string;
    lastExecution: string | null;
    lastDurationMs: number | null;
    lastStatus: string | null;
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

defineProps<{
    scheduled: ScheduledTaskItem[];
    recentRuns: RecentTaskRun[];
}>();

const isRefreshing = ref(false);
const runningKeys = ref<string[]>([]);

const { formatDateCell, formatFutureDateCell, formatDateTime } =
    useDateFormat();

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

function formatDuration(durationMs: number | null): string {
    if (durationMs === null) {
        return '—';
    }

    if (durationMs < 1000) {
        return `${durationMs} ms`;
    }

    const seconds = durationMs / 1000;

    if (seconds < 60) {
        return `${seconds.toFixed(1)}s`;
    }

    const minutes = Math.floor(seconds / 60);
    const remainingSeconds = Math.round(seconds % 60);

    return `${minutes}m ${remainingSeconds}s`;
}
</script>

<template>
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
                <table class="w-full text-sm">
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
                            <td class="px-3 py-2.5 font-medium">
                                {{ task.name }}
                            </td>
                            <td
                                class="px-3 py-2.5 whitespace-nowrap text-muted-foreground"
                            >
                                {{ task.interval }}
                            </td>
                            <td
                                class="px-3 py-2.5 whitespace-nowrap text-muted-foreground"
                                :title="formatDateTime(task.lastExecution)"
                            >
                                {{ formatDateCell(task.lastExecution) }}
                            </td>
                            <td
                                class="px-3 py-2.5 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ formatDuration(task.lastDurationMs) }}
                            </td>
                            <td
                                class="px-3 py-2.5 whitespace-nowrap text-muted-foreground"
                                :title="formatDateTime(task.nextExecution)"
                            >
                                {{ formatFutureDateCell(task.nextExecution) }}
                            </td>
                            <td class="px-3 py-2.5 text-right">
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:text-primary disabled:opacity-50"
                                    :disabled="runningKeys.includes(task.key)"
                                    :title="`Run ${task.name}`"
                                    :aria-label="`Run ${task.name}`"
                                    :data-test="`run-task-${task.key}`"
                                    @click="runTask(task)"
                                >
                                    <FontAwesomeIcon
                                        :icon="faArrowsRotate"
                                        :spin="runningKeys.includes(task.key)"
                                    />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </FieldSet>

        <FieldSet legend="Recent Runs">
            <p
                v-if="recentRuns.length === 0"
                class="text-sm text-muted-foreground"
                data-test="recent-runs-empty"
            >
                No tasks have run yet.
            </p>

            <div
                v-else
                class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <table class="w-full text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/60 text-left text-xs text-muted-foreground"
                        >
                            <th class="w-10 px-3 py-2.5" />
                            <th class="px-3 py-2.5 font-medium">Name</th>
                            <th class="w-28 px-3 py-2.5 font-medium">Status</th>
                            <th class="w-40 px-3 py-2.5 font-medium">
                                Started
                            </th>
                            <th class="w-40 px-3 py-2.5 font-medium">Ended</th>
                            <th class="w-28 px-3 py-2.5 font-medium">
                                Duration
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="run in recentRuns"
                            :key="run.id"
                            class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                            data-test="recent-run-row"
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
                            <td class="px-3 py-2.5">
                                <div class="font-medium">{{ run.name }}</div>
                                <div
                                    v-if="
                                        run.status === 'failed' && run.message
                                    "
                                    class="truncate text-xs text-destructive"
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
                                <Badge v-else variant="outline">Running</Badge>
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
                                {{ formatDuration(run.durationMs) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </FieldSet>
    </PageContentBody>
</template>
