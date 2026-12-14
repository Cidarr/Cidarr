<script setup lang="ts">
import {
    faArrowsRotate,
    faBug,
    faCheck,
    faCircleInfo,
    faCopy,
    faFilter,
    faSliders,
    faTrashCan,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, ref } from 'vue';
import EventsController from '@/actions/App/Http/Controllers/System/EventsController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PaginationBar from '@/components/PaginationBar.vue';
import TableOptionsModal from '@/components/TableOptionsModal.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDateFormat } from '@/composables/useDateFormat';
import { useTablePageSize } from '@/composables/useTablePageSize';
import { events as eventsRoute } from '@/routes/system';

type SystemEventItem = {
    id: number;
    level: 'info' | 'warning' | 'error';
    levelLabel: string;
    component: string;
    message: string;
    context: Record<string, unknown> | null;
    exception: string | null;
    createdAt: string;
};

type PaginatedEvents = {
    data: SystemEventItem[];
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
    prevPageUrl: string | null;
    nextPageUrl: string | null;
};

const props = defineProps<{
    levelFilter: string | null;
    pageSize: number;
    totalEvents: number;
    events: PaginatedEvents;
}>();

const filters = [
    { value: null, label: 'All' },
    { value: 'info', label: 'Info' },
    { value: 'warning', label: 'Warning' },
    { value: 'error', label: 'Error' },
] as const;

const isRefreshing = ref(false);
const isClearing = ref(false);
const isClearDialogOpen = ref(false);
const isOptionsOpen = ref(false);
const inspecting = ref<SystemEventItem | null>(null);

const { copy: copyMessage, copied: copiedMessage } = useClipboard({
    legacy: true,
});
const { copy: copyContext, copied: copiedContext } = useClipboard({
    legacy: true,
});
const { copy: copyException, copied: copiedException } = useClipboard({
    legacy: true,
});

const { formatDateCell, formatDateTime } = useDateFormat();

const isInspectingOpen = computed({
    get: () => inspecting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            inspecting.value = null;
        }
    },
});

const activeFilterLabel = computed(
    () =>
        filters.find((item) => item.value === props.levelFilter)?.label ??
        'Filter',
);

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['events', 'totalEvents'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

function requestClearEvents(): void {
    if (isClearing.value || props.totalEvents === 0) {
        return;
    }

    isClearDialogOpen.value = true;
}

function confirmClearEvents(): void {
    if (isClearing.value) {
        return;
    }

    isClearing.value = true;

    router.delete(EventsController.destroy.url(), {
        preserveScroll: true,
        onSuccess: () => {
            isClearDialogOpen.value = false;
        },
        onFinish: () => {
            isClearing.value = false;
        },
    });
}

const { applyPageSize, buildQuery } = useTablePageSize(
    'events',
    50,
    () => props.pageSize,
    (query) => eventsRoute.url({ query }),
    () => ({ level: props.levelFilter }),
);

function setFilter(level: string | null): void {
    const query = buildQuery({ level, page: null });

    router.get(
        eventsRoute.url(Object.keys(query).length > 0 ? { query } : undefined),
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function goToPage(page: number): void {
    const query = buildQuery({ page: page <= 1 ? null : page });

    router.get(
        eventsRoute.url(Object.keys(query).length > 0 ? { query } : undefined),
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function levelIcon(level: SystemEventItem['level']) {
    switch (level) {
        case 'error':
            return faBug;
        case 'warning':
            return faTriangleExclamation;
        default:
            return faCircleInfo;
    }
}

function levelIconClass(level: SystemEventItem['level']): string {
    switch (level) {
        case 'error':
            return 'text-destructive';
        case 'warning':
            return 'text-warning';
        default:
            return 'text-info';
    }
}

function formatContext(context: Record<string, unknown>): string {
    return JSON.stringify(context, null, 2);
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Events" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                data-test="refresh-events"
                @click="refresh"
            />
            <PageToolbarButton
                label="Clear All"
                :icon="faTrashCan"
                :is-spinning="isClearing"
                :is-disabled="totalEvents === 0"
                data-test="clear-events"
                @click="requestClearEvents"
            />
            <PageToolbarButton
                label="Options"
                :icon="faSliders"
                data-test="events-options"
                @click="isOptionsOpen = true"
            />

            <template #right>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            :label="levelFilter ? activeFilterLabel : 'Filter'"
                            :icon="faFilter"
                            :is-active="levelFilter !== null"
                            data-test="events-filter-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>Filter by level</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="filter in filters"
                            :key="filter.label"
                            :data-test="`filter-${filter.value ?? 'all'}`"
                            @click="setFilter(filter.value)"
                        >
                            <span
                                :class="
                                    levelFilter === filter.value
                                        ? 'font-semibold text-primary'
                                        : ''
                                "
                            >
                                {{ filter.label }}
                            </span>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
        </PageToolbar>

        <PageContentBody>
            <EmptyState
                v-if="events.data.length === 0"
                :icon="faCircleInfo"
                :variant="levelFilter ? 'default' : 'info'"
                :title="
                    levelFilter
                        ? `No ${levelFilter} events found`
                        : 'No events found'
                "
                :description="
                    levelFilter
                        ? 'Try clearing the level filter to view all recorded events.'
                        : 'System events and warnings will appear here as Cidarr runs.'
                "
                data-test="events-empty"
            >
                <template v-if="levelFilter" #actions>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        data-test="events-show-all"
                        @click="setFilter(null)"
                    >
                        Show all
                    </Button>
                </template>
            </EmptyState>

            <div v-else class="space-y-4">
                <div
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full min-w-[600px] text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="w-10 px-3 py-2.5" />
                                <th class="w-44 px-3 py-2.5 font-medium">
                                    Component
                                </th>
                                <th class="w-full px-3 py-2.5 font-medium">
                                    Message
                                </th>
                                <th class="w-40 px-3 py-2.5 font-medium">
                                    Time
                                </th>
                                <th class="w-12 px-3 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="event in events.data"
                                :key="event.id"
                                tabindex="0"
                                class="cursor-pointer border-b border-border/40 last:border-b-0 hover:bg-accent/50 focus-visible:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                                data-test="event-row"
                                @click="inspecting = event"
                                @keydown.enter.self="inspecting = event"
                                @keydown.space.prevent.self="inspecting = event"
                            >
                                <td class="px-3 py-2.5 text-center">
                                    <FontAwesomeIcon
                                        :icon="levelIcon(event.level)"
                                        :class="levelIconClass(event.level)"
                                        :title="event.levelLabel"
                                    />
                                </td>
                                <td
                                    class="px-3 py-2.5 font-medium whitespace-nowrap text-muted-foreground"
                                >
                                    {{ event.component }}
                                </td>
                                <td class="max-w-0 min-w-[220px] px-3 py-2.5">
                                    <div
                                        class="truncate"
                                        :title="event.message"
                                    >
                                        {{ event.message }}
                                    </div>
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="formatDateTime(event.createdAt)"
                                >
                                    {{ formatDateCell(event.createdAt) }}
                                </td>
                                <td class="px-3 py-2.5 text-right" @click.stop>
                                    <button
                                        type="button"
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :aria-label="`Inspect ${event.component} event`"
                                        title="Details"
                                        :data-test="`inspect-event-${event.id}`"
                                        @click="inspecting = event"
                                    >
                                        <FontAwesomeIcon :icon="faCircleInfo" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <PaginationBar
                    :current-page="events.currentPage"
                    :last-page="events.lastPage"
                    :total="events.total"
                    :from="events.from"
                    :to="events.to"
                    item-label="events"
                    @page="goToPage"
                />
            </div>
        </PageContentBody>

        <Dialog v-model:open="isInspectingOpen">
            <DialogContent
                class="overflow-x-hidden overflow-y-auto sm:max-w-[700px]"
                data-test="event-details-dialog"
            >
                <template v-if="inspecting">
                    <DialogHeader>
                        <DialogTitle class="flex items-center gap-2 pr-6">
                            <FontAwesomeIcon
                                :icon="levelIcon(inspecting.level)"
                                :class="levelIconClass(inspecting.level)"
                            />
                            <span>{{ inspecting.component }}</span>
                        </DialogTitle>
                        <DialogDescription>
                            {{ formatDateTime(inspecting.createdAt) }}
                        </DialogDescription>
                    </DialogHeader>

                    <div class="space-y-4 text-sm">
                        <div>
                            <div
                                class="mb-1 flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-xs font-medium text-muted-foreground"
                                >
                                    Message
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="h-8 px-2.5 text-xs"
                                    @click="copyMessage(inspecting.message)"
                                >
                                    <FontAwesomeIcon
                                        :icon="copiedMessage ? faCheck : faCopy"
                                    />
                                    {{ copiedMessage ? 'Copied' : 'Copy' }}
                                </Button>
                            </div>
                            <pre
                                class="overflow-x-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap"
                                >{{ inspecting.message }}</pre>
                        </div>

                        <div v-if="inspecting.context">
                            <div
                                class="mb-1 flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-xs font-medium text-muted-foreground"
                                >
                                    Context
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="h-8 px-2.5 text-xs"
                                    @click="
                                        copyContext(
                                            formatContext(inspecting.context),
                                        )
                                    "
                                >
                                    <FontAwesomeIcon
                                        :icon="copiedContext ? faCheck : faCopy"
                                    />
                                    {{ copiedContext ? 'Copied' : 'Copy' }}
                                </Button>
                            </div>
                            <pre
                                class="overflow-x-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap"
                                >{{ formatContext(inspecting.context) }}</pre>
                        </div>

                        <div v-if="inspecting.exception">
                            <div
                                class="mb-1 flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-xs font-medium text-muted-foreground"
                                >
                                    Exception
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="h-8 px-2.5 text-xs"
                                    @click="copyException(inspecting.exception)"
                                >
                                    <FontAwesomeIcon
                                        :icon="
                                            copiedException ? faCheck : faCopy
                                        "
                                    />
                                    {{ copiedException ? 'Copied' : 'Copy' }}
                                </Button>
                            </div>
                            <pre
                                class="max-h-72 overflow-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap"
                                >{{ inspecting.exception }}</pre>
                        </div>
                    </div>
                </template>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isClearDialogOpen"
            title="Clear all events?"
            description="This deletes all recorded system events across all severity levels and cannot be undone."
            confirm-label="Clear All"
            variant="destructive"
            :loading="isClearing"
            @confirm="confirmClearEvents"
        />

        <TableOptionsModal
            v-model:open="isOptionsOpen"
            :page-size="pageSize"
            @save="applyPageSize"
        />
    </div>
</template>
