<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowUpWideShort,
    faArrowsRotate,
    faBan,
    faCheck,
    faCircleCheck,
    faCircleInfo,
    faCircleXmark,
    faClockRotateLeft,
    faCopy,
    faFilm,
    faFilter,
    faForwardStep,
    faMagnifyingGlass,
    faRotateLeft,
    faRotateRight,
    faSliders,
    faSort,
    faSpinner,
    faTv,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { useClipboard, watchDebounced } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import HistoryController from '@/actions/App/Http/Controllers/Activity/HistoryController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import WorkTypeBadge from '@/components/library/WorkTypeBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import PaginationBar from '@/components/PaginationBar.vue';
import TableOptionsModal from '@/components/TableOptionsModal.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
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
import { formatBytes } from '@/lib/formatBytes';
import { formatDurationClock } from '@/lib/formatMedia';
import { history as historyRoute } from '@/routes/activity';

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

type HistoryConversion = {
    id: number;
    fileName: string;
    directory: string;
    path: string;
    mediaUrl: string | null;
    outputPath: string | null;
    recycledPath: string | null;
    status: 'done' | 'skipped' | 'failed' | 'cancelled';
    statusLabel: string;
    workType: string | null;
    workTypeLabel: string | null;
    source: ConversionSource | null;
    duration: number | null;
    elapsedSeconds: number | null;
    sizeBefore: number | null;
    sizeAfter: number | null;
    steps: string[];
    checks: CompatibilityCheck[];
    command: string | null;
    ffmpegOutput: string | null;
    error: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    canRetry: boolean;
    canRestore: boolean;
};

type PaginatedConversions = {
    data: HistoryConversion[];
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
    prevPageUrl: string | null;
    nextPageUrl: string | null;
};

const props = defineProps<{
    statusFilter: string | null;
    search: string;
    sort: 'date' | 'title' | 'duration';
    direction: 'asc' | 'desc';
    pageSize: number;
    retryableCount: number;
    conversions: PaginatedConversions;
}>();

const filters = [
    { value: null, label: 'All' },
    { value: 'done', label: 'Done' },
    { value: 'skipped', label: 'Skipped' },
    { value: 'failed', label: 'Failed' },
    { value: 'cancelled', label: 'Cancelled' },
] as const;

const sorts = [
    { value: 'date', label: 'Date', defaultDirection: 'desc' },
    { value: 'title', label: 'Title', defaultDirection: 'asc' },
    { value: 'duration', label: 'Duration', defaultDirection: 'desc' },
] as const;

const searchInput = ref(props.search);
let lastSubmittedSearch = props.search;
const isRefreshing = ref(false);
const isOptionsOpen = ref(false);
const isRetryingFailed = ref(false);
const isRetryFailedDialogOpen = ref(false);
const retryingIds = ref<number[]>([]);
const restoringIds = ref<number[]>([]);
const inspecting = ref<HistoryConversion | null>(null);
const confirmRestoreTarget = ref<HistoryConversion | null>(null);

const { copy: copyCommand, copied: copiedCommand } = useClipboard({
    legacy: true,
});
const { copy: copyOutput, copied: copiedOutput } = useClipboard({
    legacy: true,
});

const isInspectingOpen = computed({
    get: () => inspecting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            inspecting.value = null;
        }
    },
});

const isRestoreDialogOpen = computed({
    get: () => confirmRestoreTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            confirmRestoreTarget.value = null;
        }
    },
});

const isRestoreDialogLoading = computed(
    () =>
        confirmRestoreTarget.value !== null &&
        restoringIds.value.includes(confirmRestoreTarget.value.id),
);

const inspectingFailedChecks = computed(
    () => inspecting.value?.checks.filter((check) => !check.passed) ?? [],
);

const inspectingPassedChecks = computed(
    () => inspecting.value?.checks.filter((check) => check.passed) ?? [],
);

const activeFilterLabel = computed(
    () =>
        filters.find((item) => item.value === props.statusFilter)?.label ??
        'Filter',
);

const retryFailedDescription = computed(() => {
    const count = props.retryableCount;
    const matching = props.search !== '' ? ` matching “${props.search}”` : '';
    const files =
        count === 1
            ? `the 1 failed file${matching}`
            : `all ${count} failed files${matching}`;

    return `This adds ${files} to the queue again. Files that are no longer on disk are skipped.`;
});

const isCustomSort = computed(
    () => props.sort !== 'date' || props.direction !== 'desc',
);

const hasActiveFilter = computed(
    () => props.statusFilter !== null || props.search !== '',
);

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['conversions', 'retryableCount', 'queueCount'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

const { applyPageSize, buildQuery } = useTablePageSize(
    'history',
    25,
    () => props.pageSize,
    (query) => historyRoute.url({ query }),
    () => ({
        status: props.statusFilter,
        search: props.search || null,
        sort: props.sort !== 'date' ? props.sort : null,
        direction:
            props.sort === 'date' && props.direction === 'desc'
                ? null
                : props.direction,
    }),
);

function visitWith(
    overrides: Record<string, string | number | null>,
    replace = false,
): void {
    const query = buildQuery(overrides);

    router.get(
        historyRoute.url(Object.keys(query).length > 0 ? { query } : undefined),
        {},
        { preserveScroll: true, preserveState: true, replace },
    );
}

function setFilter(status: string | null): void {
    visitWith({ status, page: null });
}

function selectSort(value: 'date' | 'title' | 'duration'): void {
    const sortConfig = sorts.find((item) => item.value === value);
    const defaultDirection = sortConfig?.defaultDirection ?? 'desc';
    const nextDirection =
        props.sort === value
            ? props.direction === 'asc'
                ? 'desc'
                : 'asc'
            : defaultDirection;

    visitWith({
        sort: value === 'date' ? null : value,
        direction:
            value === 'date' && nextDirection === 'desc' ? null : nextDirection,
        page: null,
    });
}

function submitSearch(): void {
    const trimmed = searchInput.value.trim();
    lastSubmittedSearch = trimmed;
    visitWith({ search: trimmed || null, page: null });
}

function clearSearch(): void {
    searchInput.value = '';
    lastSubmittedSearch = '';
    visitWith({ search: null, page: null });
}

function clearFilters(): void {
    searchInput.value = '';
    lastSubmittedSearch = '';
    visitWith({ status: null, search: null, page: null });
}

function goToPage(page: number): void {
    visitWith({ page: page <= 1 ? null : page });
}

watch(
    () => props.search,
    (value) => {
        lastSubmittedSearch = value;

        if (value !== searchInput.value.trim()) {
            searchInput.value = value;
        }
    },
);

watchDebounced(
    searchInput,
    (value) => {
        const trimmed = value.trim();

        if (trimmed === props.search || trimmed === lastSubmittedSearch) {
            return;
        }

        lastSubmittedSearch = trimmed;
        visitWith({ search: trimmed || null, page: null }, true);
    },
    { debounce: 250 },
);

function retry(conversion: HistoryConversion): void {
    if (retryingIds.value.includes(conversion.id)) {
        return;
    }

    retryingIds.value = [...retryingIds.value, conversion.id];

    router.post(
        HistoryController.retry.url(conversion.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                inspecting.value = null;
            },
            onFinish: () => {
                retryingIds.value = retryingIds.value.filter(
                    (id) => id !== conversion.id,
                );
            },
        },
    );
}

function confirmRetryFailed(): void {
    if (isRetryingFailed.value) {
        return;
    }

    isRetryingFailed.value = true;

    router.post(
        HistoryController.retryFailed.url(),
        { status: props.statusFilter, search: props.search },
        {
            preserveScroll: true,
            onSuccess: () => {
                isRetryFailedDialogOpen.value = false;
            },
            onFinish: () => {
                isRetryingFailed.value = false;
            },
        },
    );
}

function requestRestore(conversion: HistoryConversion): void {
    if (restoringIds.value.includes(conversion.id)) {
        return;
    }

    confirmRestoreTarget.value = conversion;
}

function confirmRestore(): void {
    const conversion = confirmRestoreTarget.value;

    if (!conversion || restoringIds.value.includes(conversion.id)) {
        return;
    }

    restoringIds.value = [...restoringIds.value, conversion.id];

    router.post(
        HistoryController.restore.url(conversion.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                inspecting.value = null;
                confirmRestoreTarget.value = null;
            },
            onFinish: () => {
                restoringIds.value = restoringIds.value.filter(
                    (id) => id !== conversion.id,
                );
            },
        },
    );
}

function formatSizeChange(
    sizeBefore: number | null,
    sizeAfter: number | null,
): string | null {
    if (sizeBefore === null || sizeAfter === null) {
        return null;
    }

    const base = `${formatBytes(sizeBefore)} → ${formatBytes(sizeAfter)}`;

    if (sizeBefore <= 0) {
        return base;
    }

    const deltaPercent = Math.round(
        ((sizeAfter - sizeBefore) / sizeBefore) * 100,
    );

    if (deltaPercent === 0) {
        return `${base} (0%)`;
    }

    const sign = deltaPercent > 0 ? '+' : '−';

    return `${base} (${sign}${Math.abs(deltaPercent)}%)`;
}

const { formatDateCell, formatDateTime } = useDateFormat();
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="History" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                @click="refresh"
            />
            <PageToolbarButton
                label="Options"
                :icon="faSliders"
                data-test="history-options"
                @click="isOptionsOpen = true"
            />
            <PageToolbarButton
                label="Retry Failed"
                :icon="faRotateRight"
                :is-spinning="isRetryingFailed"
                :is-disabled="retryableCount === 0"
                data-test="history-retry-failed"
                @click="isRetryFailedDialogOpen = true"
            />

            <template #right>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            label="Sort"
                            :icon="faSort"
                            :is-active="isCustomSort"
                            data-test="history-sort-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>Sort by</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="item in sorts"
                            :key="item.value"
                            :data-test="`history-sort-${item.value}`"
                            @click="selectSort(item.value)"
                        >
                            <span class="flex-1">{{ item.label }}</span>
                            <FontAwesomeIcon
                                v-if="sort === item.value"
                                :icon="
                                    direction === 'desc'
                                        ? faArrowDownShortWide
                                        : faArrowUpWideShort
                                "
                                class="ml-2 text-xs text-primary"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                <PageToolbarSeparator />

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            :label="statusFilter ? activeFilterLabel : 'Filter'"
                            :icon="faFilter"
                            :is-active="statusFilter !== null"
                            data-test="history-filter-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>Filter by status</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="filter in filters"
                            :key="filter.label"
                            :data-test="`history-filter-${filter.value ?? 'all'}`"
                            @click="setFilter(filter.value)"
                        >
                            <span
                                :class="
                                    statusFilter === filter.value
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
            <div
                class="mb-4 flex flex-wrap items-center justify-between gap-2"
                data-test="history-subbar"
            >
                <div class="flex flex-1 flex-wrap items-center gap-2">
                    <form
                        class="relative w-full sm:w-72"
                        @submit.prevent="submitSearch"
                    >
                        <FontAwesomeIcon
                            :icon="faMagnifyingGlass"
                            class="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-xs text-muted-foreground"
                        />
                        <input
                            v-model="searchInput"
                            type="text"
                            inputmode="search"
                            placeholder="Search history…"
                            aria-label="Search conversion history"
                            class="h-8 w-full rounded-[4px] border border-input bg-card pr-8 pl-8 text-xs text-foreground placeholder:text-muted-foreground focus:border-ring focus:outline-none focus-visible:ring-2 focus-visible:ring-ring/30"
                            data-test="history-search"
                        />
                        <button
                            v-if="searchInput"
                            type="button"
                            class="absolute top-1/2 right-0 inline-flex size-8 -translate-y-1/2 items-center justify-center rounded-[4px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            aria-label="Clear search"
                            @click="clearSearch"
                        >
                            <FontAwesomeIcon :icon="faXmark" class="text-xs" />
                        </button>
                    </form>

                    <div
                        v-if="statusFilter !== null"
                        class="flex flex-wrap items-center gap-1.5"
                        data-test="history-filter-chips"
                    >
                        <Badge
                            variant="secondary"
                            class="h-8 gap-1 py-0 pr-0 pl-2.5 text-xs font-normal"
                        >
                            <span>Status: {{ activeFilterLabel }}</span>
                            <button
                                type="button"
                                class="inline-flex size-8 items-center justify-center rounded-full hover:bg-foreground/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Clear status filter"
                                @click="setFilter(null)"
                            >
                                <FontAwesomeIcon
                                    :icon="faXmark"
                                    class="text-[10px]"
                                />
                            </button>
                        </Badge>
                        <button
                            v-if="search !== ''"
                            type="button"
                            class="inline-flex h-8 items-center rounded px-1.5 text-xs text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            data-test="history-clear-filters"
                            @click="clearFilters"
                        >
                            Clear all
                        </button>
                    </div>
                </div>

                <span
                    v-if="conversions.total > 0"
                    class="text-xs text-muted-foreground tabular-nums"
                >
                    {{ conversions.from }}–{{ conversions.to }} of
                    {{ conversions.total }}
                </span>
            </div>

            <EmptyState
                v-if="conversions.data.length === 0"
                :icon="faClockRotateLeft"
                :title="
                    hasActiveFilter
                        ? statusFilter && search
                            ? `No ${statusFilter} conversions matching “${search}”`
                            : search
                              ? `No conversions matching “${search}”`
                              : `No ${statusFilter} conversions`
                        : 'No conversion history yet'
                "
                :description="
                    hasActiveFilter
                        ? 'Try adjusting or clearing the active filter.'
                        : 'Completed, skipped, failed, and cancelled conversions will appear here.'
                "
                data-test="history-empty"
            >
                <template v-if="hasActiveFilter" #actions>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        data-test="history-show-all"
                        @click="clearFilters"
                    >
                        Show all
                    </Button>
                </template>
            </EmptyState>

            <div v-else class="space-y-4">
                <div
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full min-w-[780px] text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="px-3 py-2.5 font-medium">Status</th>
                                <th class="px-3 py-2.5 font-medium">Source</th>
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
                                    Time
                                </th>
                                <th
                                    class="px-3 py-2.5 font-medium whitespace-nowrap"
                                >
                                    Finished
                                </th>
                                <th class="w-28 px-3 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="conversion in conversions.data"
                                :key="conversion.id"
                                tabindex="0"
                                class="cursor-pointer border-b border-border/40 last:border-b-0 hover:bg-accent/50 focus-visible:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                                :data-test="`history-row-${conversion.id}`"
                                @click="inspecting = conversion"
                                @keydown.enter.self="inspecting = conversion"
                                @keydown.space.prevent.self="
                                    inspecting = conversion
                                "
                            >
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <Badge
                                        v-if="conversion.status === 'done'"
                                        variant="outline"
                                        class="border-success/50 text-success"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleCheck"
                                        />
                                        Done
                                    </Badge>
                                    <Badge
                                        v-else-if="
                                            conversion.status === 'skipped'
                                        "
                                        variant="secondary"
                                        :title="conversion.statusLabel"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faForwardStep"
                                        />
                                        Skipped
                                    </Badge>
                                    <Badge
                                        v-else-if="
                                            conversion.status === 'failed'
                                        "
                                        variant="outline"
                                        class="border-destructive/60 text-destructive"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleXmark"
                                        />
                                        Failed
                                    </Badge>
                                    <Badge v-else variant="secondary">
                                        <FontAwesomeIcon :icon="faBan" />
                                        Cancelled
                                    </Badge>
                                </td>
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
                                <td class="max-w-0 min-w-[220px] px-3 py-2.5">
                                    <div
                                        class="truncate"
                                        :title="conversion.fileName"
                                    >
                                        <Link
                                            v-if="conversion.mediaUrl"
                                            :href="conversion.mediaUrl"
                                            class="text-link hover:text-link-hover hover:underline"
                                            @click.stop
                                        >
                                            {{ conversion.fileName }}
                                        </Link>
                                        <template v-else>
                                            {{ conversion.fileName }}
                                        </template>
                                    </div>
                                    <div
                                        v-if="conversion.error"
                                        class="truncate text-xs text-destructive"
                                        :title="conversion.error"
                                    >
                                        {{ conversion.error }}
                                    </div>
                                    <div
                                        v-else-if="
                                            conversion.status === 'skipped'
                                        "
                                        class="truncate text-xs text-muted-foreground"
                                        :title="conversion.path"
                                    >
                                        Already matches its profile — no
                                        conversion needed
                                    </div>
                                    <div
                                        v-else
                                        class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground"
                                    >
                                        <span
                                            class="truncate"
                                            :title="
                                                conversion.outputPath ??
                                                conversion.path
                                            "
                                        >
                                            {{ conversion.directory }}
                                        </span>
                                        <span
                                            v-if="
                                                formatSizeChange(
                                                    conversion.sizeBefore,
                                                    conversion.sizeAfter,
                                                )
                                            "
                                            class="shrink-0 tabular-nums"
                                            data-test="history-size-change"
                                        >
                                            ·
                                            {{
                                                formatSizeChange(
                                                    conversion.sizeBefore,
                                                    conversion.sizeAfter,
                                                )
                                            }}
                                        </span>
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
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{
                                        formatDurationClock(
                                            conversion.elapsedSeconds,
                                        )
                                    }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                    :title="
                                        formatDateTime(conversion.finishedAt)
                                    "
                                >
                                    {{ formatDateCell(conversion.finishedAt) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-right whitespace-nowrap"
                                    @click.stop
                                >
                                    <div class="inline-flex items-center gap-1">
                                        <button
                                            v-if="conversion.canRestore"
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                            :disabled="
                                                restoringIds.includes(
                                                    conversion.id,
                                                )
                                            "
                                            :aria-label="`Restore original ${conversion.fileName}`"
                                            title="Restore original"
                                            :data-test="`restore-conversion-${conversion.id}`"
                                            @click="requestRestore(conversion)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    restoringIds.includes(
                                                        conversion.id,
                                                    )
                                                        ? faSpinner
                                                        : faRotateLeft
                                                "
                                                :spin="
                                                    restoringIds.includes(
                                                        conversion.id,
                                                    )
                                                "
                                            />
                                        </button>
                                        <button
                                            v-if="conversion.canRetry"
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                            :disabled="
                                                retryingIds.includes(
                                                    conversion.id,
                                                )
                                            "
                                            :aria-label="`Retry ${conversion.fileName}`"
                                            title="Retry conversion"
                                            :data-test="`retry-conversion-${conversion.id}`"
                                            @click="retry(conversion)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="
                                                    retryingIds.includes(
                                                        conversion.id,
                                                    )
                                                        ? faSpinner
                                                        : faRotateRight
                                                "
                                                :spin="
                                                    retryingIds.includes(
                                                        conversion.id,
                                                    )
                                                "
                                            />
                                        </button>
                                        <button
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            :aria-label="`Inspect ${conversion.fileName}`"
                                            title="Details"
                                            :data-test="`inspect-history-${conversion.id}`"
                                            @click="inspecting = conversion"
                                        >
                                            <FontAwesomeIcon
                                                :icon="faCircleInfo"
                                            />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <PaginationBar
                    :current-page="conversions.currentPage"
                    :last-page="conversions.lastPage"
                    :total="conversions.total"
                    :from="conversions.from"
                    :to="conversions.to"
                    item-label="conversions"
                    @page="goToPage"
                />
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
                        <Alert v-if="inspecting.error" variant="destructive">
                            <AlertDescription>{{
                                inspecting.error
                            }}</AlertDescription>
                        </Alert>

                        <div
                            class="grid grid-cols-2 gap-3 rounded-[4px] bg-muted/50 p-3 sm:grid-cols-4"
                        >
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Status
                                </div>
                                <div class="font-medium">
                                    {{ inspecting.statusLabel }}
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
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Conversion time
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{
                                        formatDurationClock(
                                            inspecting.elapsedSeconds,
                                        )
                                    }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs text-muted-foreground">
                                    Finished
                                </div>
                                <div
                                    class="font-medium"
                                    :title="
                                        formatDateTime(inspecting.finishedAt)
                                    "
                                >
                                    {{ formatDateCell(inspecting.finishedAt) }}
                                </div>
                            </div>
                            <div
                                v-if="
                                    formatSizeChange(
                                        inspecting.sizeBefore,
                                        inspecting.sizeAfter,
                                    )
                                "
                                class="col-span-2"
                            >
                                <div class="text-xs text-muted-foreground">
                                    File size
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{
                                        formatSizeChange(
                                            inspecting.sizeBefore,
                                            inspecting.sizeAfter,
                                        )
                                    }}
                                </div>
                            </div>
                            <div v-else-if="inspecting.sizeAfter !== null">
                                <div class="text-xs text-muted-foreground">
                                    Output size
                                </div>
                                <div class="font-medium tabular-nums">
                                    {{ formatBytes(inspecting.sizeAfter) }}
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="
                                inspecting.outputPath &&
                                inspecting.outputPath !== inspecting.path
                            "
                            class="text-xs"
                        >
                            <div class="text-muted-foreground">Output file</div>
                            <div class="font-mono break-all">
                                {{ inspecting.outputPath }}
                            </div>
                        </div>

                        <div v-if="inspecting.recycledPath" class="text-xs">
                            <div class="text-muted-foreground">
                                Original backup
                            </div>
                            <div class="font-mono break-all">
                                {{ inspecting.recycledPath }}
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

                        <details
                            v-if="inspecting.ffmpegOutput"
                            :open="inspecting.status === 'failed'"
                            class="text-xs"
                            data-test="ffmpeg-output"
                        >
                            <summary
                                class="cursor-pointer font-medium text-muted-foreground hover:text-foreground"
                            >
                                ffmpeg output
                            </summary>
                            <div class="mt-2 space-y-1.5">
                                <div class="flex justify-end">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        class="h-8 px-2.5 text-xs"
                                        @click="
                                            copyOutput(inspecting.ffmpegOutput)
                                        "
                                    >
                                        <FontAwesomeIcon
                                            :icon="
                                                copiedOutput ? faCheck : faCopy
                                            "
                                        />
                                        {{ copiedOutput ? 'Copied' : 'Copy' }}
                                    </Button>
                                </div>
                                <pre
                                    class="max-h-64 overflow-auto rounded-[4px] bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap"
                                    >{{ inspecting.ffmpegOutput }}</pre>
                            </div>
                        </details>
                    </div>

                    <DialogFooter
                        v-if="inspecting.canRetry || inspecting.canRestore"
                    >
                        <Button
                            v-if="inspecting.canRestore"
                            type="button"
                            variant="outline"
                            :disabled="restoringIds.includes(inspecting.id)"
                            data-test="restore-original-button"
                            @click="requestRestore(inspecting)"
                        >
                            <FontAwesomeIcon
                                :icon="
                                    restoringIds.includes(inspecting.id)
                                        ? faSpinner
                                        : faRotateLeft
                                "
                                :spin="restoringIds.includes(inspecting.id)"
                            />
                            Restore Original
                        </Button>
                        <Button
                            v-if="inspecting.canRetry"
                            type="button"
                            variant="outline"
                            :disabled="retryingIds.includes(inspecting.id)"
                            @click="retry(inspecting)"
                        >
                            <FontAwesomeIcon
                                :icon="
                                    retryingIds.includes(inspecting.id)
                                        ? faSpinner
                                        : faRotateRight
                                "
                                :spin="retryingIds.includes(inspecting.id)"
                            />
                            Retry conversion
                        </Button>
                    </DialogFooter>
                </template>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isRestoreDialogOpen"
            title="Restore original file?"
            :description="
                confirmRestoreTarget
                    ? `Restore the original ${confirmRestoreTarget.fileName}? This replaces the converted file with the backup from the recycle bin.`
                    : ''
            "
            confirm-label="Restore Original"
            variant="destructive"
            :loading="isRestoreDialogLoading"
            @confirm="confirmRestore"
        />

        <ConfirmDialog
            v-model:open="isRetryFailedDialogOpen"
            title="Retry failed files?"
            :description="retryFailedDescription"
            confirm-label="Retry Failed"
            :loading="isRetryingFailed"
            @confirm="confirmRetryFailed"
        />

        <TableOptionsModal
            v-model:open="isOptionsOpen"
            :page-size="pageSize"
            @save="applyPageSize"
        />
    </div>
</template>
