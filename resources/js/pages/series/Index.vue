<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowUpWideShort,
    faArrowsRotate,
    faCheckDouble,
    faChevronDown,
    faChevronUp,
    faEye,
    faFilter,
    faMagnifyingGlass,
    faSliders,
    faSort,
    faSquareCheck,
    faTv,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, onMounted, ref, watch } from 'vue';
import SeriesController from '@/actions/App/Http/Controllers/Library/SeriesController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MassEditFooter, {
    type BulkAction,
    type ProfileOption,
} from '@/components/library/MassEditFooter.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import PaginationBar from '@/components/PaginationBar.vue';
import TableOptionsModal from '@/components/TableOptionsModal.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDateFormat } from '@/composables/useDateFormat';
import { useNavigationHistory } from '@/composables/useNavigationHistory';
import { useTablePageSize } from '@/composables/useTablePageSize';
import { formatBytes } from '@/lib/formatBytes';
import { index as seriesIndex, show as seriesShow } from '@/routes/series';
import { index as arrIndex } from '@/routes/settings/arr';
import { edit as mediaManagementEdit } from '@/routes/settings/media-management';

type SeriesRow = {
    id: number;
    title: string;
    year: number | null;
    network: string | null;
    seriesStatus: string | null;
    posterUrl: string | null;
    managed: boolean;
    profileId: number | null;
    effectiveProfileName: string;
    profileSource: 'manual' | 'tag' | 'default';
    matchedTag: string | null;
    addedAt: string | null;
    connectionName: string | null;
    seasonCount: number;
    episodeCount: number;
    fileCount: number;
    managedFileCount: number;
    matchesProfileCount: number;
    needsWorkCount: number;
    pendingCount: number;
    missingCount: number;
    errorCount: number;
    activeConversionCount: number;
    size: number;
};

type PaginatedSeries = {
    data: SeriesRow[];
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
    prevPageUrl: string | null;
    nextPageUrl: string | null;
};

type SeriesSummary = {
    total: number;
    matchesProfile: number;
    needsWork: number;
    unmanaged: number;
    managed: number;
    converting: number;
    issues: number;
    totalFiles: number;
    totalSize: number;
};

type ProgressSegments = {
    matchesProfile: number;
    converting: number;
    needsWork: number;
    issues: number;
    pending: number;
};

const props = defineProps<{
    search: string;
    filter: string;
    sort: string;
    direction: 'asc' | 'desc';
    pageSize: number;
    hasSonarrConnection: boolean;
    multipleConnections: boolean;
    profiles: ProfileOption[];
    summary: SeriesSummary;
    series: PaginatedSeries;
}>();

const VIEW_STORAGE_KEY = 'cidarr:series:view';
const COLUMNS_STORAGE_KEY = 'cidarr:series:columns';

useNavigationHistory();

const page = usePage<{
    recycleBinEnabled?: boolean;
    librarySync?: { syncing: string[] } | null;
}>();
const recycleBinEnabled = computed(() => Boolean(page.props.recycleBinEnabled));
const isLibrarySyncing = computed(
    () => (page.props.librarySync?.syncing.length ?? 0) > 0,
);

type ColumnKey =
    | 'year'
    | 'network'
    | 'profile'
    | 'seasons'
    | 'progress'
    | 'size'
    | 'added'
    | 'instance';

const ALL_COLUMNS: Array<{ key: ColumnKey; label: string }> = [
    { key: 'year', label: 'Year' },
    { key: 'network', label: 'Network' },
    { key: 'profile', label: 'Profile' },
    { key: 'seasons', label: 'Seasons' },
    { key: 'progress', label: 'Episodes' },
    { key: 'size', label: 'Size' },
    { key: 'added', label: 'Added' },
    { key: 'instance', label: 'Sonarr' },
];

const DEFAULT_COLUMNS: ColumnKey[] = [
    'year',
    'network',
    'seasons',
    'progress',
    'size',
];

const FILTERS = [
    { value: 'all', label: 'All' },
    { value: 'needs_work', label: 'Needs Work' },
    { value: 'matches_profile', label: 'Matches Profile' },
    { value: 'managed', label: 'Managed' },
    { value: 'unmanaged', label: 'Unmanaged' },
    { value: 'pending', label: 'Pending' },
    { value: 'missing', label: 'Missing' },
    { value: 'error', label: 'Error' },
    { value: 'no_file', label: 'No file' },
];

const SORTS = [
    { value: 'title', label: 'Title' },
    { value: 'year', label: 'Year' },
    { value: 'size', label: 'Size' },
    { value: 'added', label: 'Added' },
];

const hasMultipleProfiles = computed(() => props.profiles.length > 1);
const availableColumns = computed(() =>
    ALL_COLUMNS.filter(
        (column) => column.key !== 'profile' || hasMultipleProfiles.value,
    ),
);

function defaultVisibleColumns(): ColumnKey[] {
    const columns: ColumnKey[] = [...DEFAULT_COLUMNS];

    if (hasMultipleProfiles.value) {
        columns.splice(2, 0, 'profile');
    }

    if (props.multipleConnections) {
        columns.push('instance');
    }

    return columns;
}

const searchInput = ref(props.search);
const lastRequestedSearch = ref(props.search);
const viewMode = ref<'table' | 'posters'>('table');
const visibleColumns = ref<ColumnKey[]>(defaultVisibleColumns());
const isSyncing = ref(false);
const isOptionsOpen = ref(false);
const isConfirmBulkConvertOpen = ref(false);
const togglingIds = ref<number[]>([]);
const isSelectMode = ref(false);
const selectedIds = ref<number[]>([]);
const lastSelectedIndex = ref<number | null>(null);
const busyBulkAction = ref<BulkAction | null>(null);
let lastCheckboxShiftKey = false;

const { formatDateCell, formatDateTime } = useDateFormat();

const { applyPageSize, buildQuery } = useTablePageSize(
    'series',
    25,
    () => props.pageSize,
    (query) => seriesIndex.url({ query }),
    () => ({
        search: props.search || null,
        filter: props.filter !== 'all' ? props.filter : null,
        sort: props.sort !== 'title' ? props.sort : null,
        direction: props.direction !== 'asc' ? props.direction : null,
    }),
);

onMounted(() => {
    try {
        const savedView = window.localStorage.getItem(VIEW_STORAGE_KEY);

        if (savedView === 'table' || savedView === 'posters') {
            viewMode.value = savedView;
        }

        const savedColumns = window.localStorage.getItem(COLUMNS_STORAGE_KEY);

        if (savedColumns) {
            const parsed = JSON.parse(savedColumns);

            if (Array.isArray(parsed)) {
                visibleColumns.value = parsed.filter((key): key is ColumnKey =>
                    ALL_COLUMNS.some((col) => col.key === key),
                );
            }
        }
    } catch {
        return;
    }
});

const activeFilterLabel = computed(
    () =>
        FILTERS.find((item) => item.value === props.filter)?.label ?? 'Filter',
);

const hasActiveFilters = computed(
    () => props.filter !== 'all' || props.search !== '',
);

const isSortActive = computed(
    () => props.sort !== 'title' || props.direction !== 'asc',
);

const selectedSeriesRows = computed(() => {
    const idSet = new Set(selectedIds.value);

    return props.series.data.filter((item) => idSet.has(item.id));
});

const selectedQueueableFileCount = computed(() =>
    selectedSeriesRows.value.reduce((sum, item) => {
        if (!item.managed) {
            return sum;
        }

        return (
            sum + Math.max(0, item.needsWorkCount - item.activeConversionCount)
        );
    }, 0),
);

function setView(mode: 'table' | 'posters'): void {
    viewMode.value = mode;

    try {
        window.localStorage.setItem(VIEW_STORAGE_KEY, mode);
    } catch {
        return;
    }
}

function visitWith(overrides: Record<string, string | number | null>): void {
    router.get(
        seriesIndex.url({ query: buildQuery(overrides) }),
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function submitSearch(): void {
    const trimmed = searchInput.value.trim();
    lastRequestedSearch.value = trimmed;
    visitWith({ search: trimmed || null, page: null });
}

function clearSearch(): void {
    lastRequestedSearch.value = '';
    searchInput.value = '';
    visitWith({ search: null, page: null });
}

function clearFilters(): void {
    lastRequestedSearch.value = '';
    searchInput.value = '';
    visitWith({ filter: null, search: null, page: null });
}

watch(
    () => props.search,
    (value) => {
        lastRequestedSearch.value = value;

        if (value !== searchInput.value.trim()) {
            searchInput.value = value;
        }
    },
);

watchDebounced(
    searchInput,
    (value) => {
        const trimmed = value.trim();

        if (trimmed === props.search || trimmed === lastRequestedSearch.value) {
            return;
        }

        lastRequestedSearch.value = trimmed;

        router.get(
            seriesIndex.url({
                query: buildQuery({ search: trimmed || null, page: null }),
            }),
            {},
            { preserveScroll: true, preserveState: true, replace: true },
        );
    },
    { debounce: 250 },
);

function selectFilter(value: string): void {
    visitWith({ filter: value === 'all' ? null : value, page: null });
}

function selectSort(value: string): void {
    const nextDirection =
        props.sort === value && props.direction === 'asc' ? 'desc' : 'asc';

    visitWith({
        sort: value === 'title' ? null : value,
        direction: nextDirection === 'asc' ? null : nextDirection,
        page: null,
    });
}

function sortIcon(column: string) {
    if (props.sort !== column) {
        return faSort;
    }

    return props.direction === 'desc' ? faChevronDown : faChevronUp;
}

function ariaSort(column: string): 'ascending' | 'descending' | 'none' {
    if (props.sort !== column) {
        return 'none';
    }

    return props.direction === 'desc' ? 'descending' : 'ascending';
}

function triggerSync(): void {
    if (isSyncing.value) {
        return;
    }

    isSyncing.value = true;

    router.post(
        SeriesController.sync.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isSyncing.value = false;
            },
        },
    );
}

function toggleManaged(item: SeriesRow): void {
    if (togglingIds.value.includes(item.id)) {
        return;
    }

    togglingIds.value = [...togglingIds.value, item.id];

    router.patch(
        SeriesController.toggleManaged.url(item.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                togglingIds.value = togglingIds.value.filter(
                    (id) => id !== item.id,
                );
            },
        },
    );
}

function saveOptions(nextPageSize: number, nextColumns: string[]): void {
    visibleColumns.value = nextColumns.filter((key): key is ColumnKey =>
        ALL_COLUMNS.some((col) => col.key === key),
    );

    try {
        window.localStorage.setItem(
            COLUMNS_STORAGE_KEY,
            JSON.stringify(visibleColumns.value),
        );
    } catch {
        void 0;
    }

    if (nextPageSize !== props.pageSize) {
        applyPageSize(nextPageSize);
    }
}

function hasColumn(key: ColumnKey): boolean {
    if (key === 'profile' && !hasMultipleProfiles.value) {
        return false;
    }

    return visibleColumns.value.includes(key);
}

function progressSegments(item: SeriesRow): ProgressSegments {
    const total = item.managedFileCount;

    if (!item.managed || total <= 0) {
        return {
            matchesProfile: 0,
            converting: 0,
            needsWork: 0,
            issues: 0,
            pending: 0,
        };
    }

    const matchesProfileCount = Math.min(item.matchesProfileCount, total);
    const convertingCount = Math.min(
        item.activeConversionCount,
        Math.max(0, total - matchesProfileCount),
    );
    const needsWorkCount = Math.min(
        Math.max(0, item.needsWorkCount - convertingCount),
        Math.max(0, total - matchesProfileCount - convertingCount),
    );
    const issuesCount = Math.min(
        item.missingCount + item.errorCount,
        Math.max(
            0,
            total - matchesProfileCount - convertingCount - needsWorkCount,
        ),
    );
    const pendingCount = Math.min(
        item.pendingCount,
        Math.max(
            0,
            total -
                matchesProfileCount -
                convertingCount -
                needsWorkCount -
                issuesCount,
        ),
    );

    return {
        matchesProfile: (matchesProfileCount / total) * 100,
        converting: (convertingCount / total) * 100,
        needsWork: (needsWorkCount / total) * 100,
        issues: (issuesCount / total) * 100,
        pending: (pendingCount / total) * 100,
    };
}

function progressTitle(item: SeriesRow): string {
    if (!item.managed) {
        return `Unmanaged · ${item.fileCount} ${item.fileCount === 1 ? 'file' : 'files'}`;
    }

    if (item.fileCount === 0) {
        return 'No files on disk';
    }

    if (item.managedFileCount === 0) {
        return `No managed files (${item.fileCount} unmanaged)`;
    }

    const parts = [
        `${item.matchesProfileCount} / ${item.managedFileCount} Match Profile`,
    ];

    if (item.activeConversionCount > 0) {
        parts.push(`${item.activeConversionCount} Converting`);
    }

    const remainingNeedsWork = Math.max(
        0,
        item.needsWorkCount - item.activeConversionCount,
    );

    if (remainingNeedsWork > 0) {
        parts.push(`${remainingNeedsWork} Needs Work`);
    }

    if (item.pendingCount > 0) {
        parts.push(`${item.pendingCount} Pending`);
    }

    const issueCount = item.missingCount + item.errorCount;

    if (issueCount > 0) {
        parts.push(`${issueCount} Missing/Error`);
    }

    return parts.join(' · ');
}

watch(
    () => props.series.data,
    (rows) => {
        const visibleIds = new Set(rows.map((row) => row.id));
        selectedIds.value = selectedIds.value.filter((id) =>
            visibleIds.has(id),
        );
        lastSelectedIndex.value = null;
    },
);

const allVisibleSelected = computed(
    () =>
        props.series.data.length > 0 &&
        props.series.data.every((item) => selectedIds.value.includes(item.id)),
);

function toggleSelectMode(): void {
    isSelectMode.value = !isSelectMode.value;

    if (!isSelectMode.value) {
        selectedIds.value = [];
        lastSelectedIndex.value = null;
    }
}

function clearSelection(): void {
    selectedIds.value = [];
    lastSelectedIndex.value = null;
}

function toggleSelectAll(): void {
    selectedIds.value = allVisibleSelected.value
        ? []
        : props.series.data.map((item) => item.id);
    lastSelectedIndex.value = null;
}

function toggleSelectionAt(index: number, shiftKey = false): void {
    const row = props.series.data[index];

    if (!row) {
        return;
    }

    const currentlySelected = selectedIds.value.includes(row.id);

    if (shiftKey && lastSelectedIndex.value !== null) {
        const start = Math.min(lastSelectedIndex.value, index);
        const end = Math.max(lastSelectedIndex.value, index);
        const rangeIds = props.series.data
            .slice(start, end + 1)
            .map((item) => item.id);

        if (currentlySelected) {
            const removeSet = new Set(rangeIds);
            selectedIds.value = selectedIds.value.filter(
                (id) => !removeSet.has(id),
            );
        } else {
            selectedIds.value = Array.from(
                new Set([...selectedIds.value, ...rangeIds]),
            );
        }
    } else if (currentlySelected) {
        selectedIds.value = selectedIds.value.filter((id) => id !== row.id);
    } else {
        selectedIds.value = [...selectedIds.value, row.id];
    }

    lastSelectedIndex.value = index;
}

function handleRowCheckboxUpdate(index: number): void {
    const shiftKey = lastCheckboxShiftKey;
    lastCheckboxShiftKey = false;
    toggleSelectionAt(index, shiftKey);
}

function handleBulkAction(action: Exclude<BulkAction, 'profile'>): void {
    if (selectedIds.value.length === 0 || busyBulkAction.value !== null) {
        return;
    }

    if (action === 'convert') {
        isConfirmBulkConvertOpen.value = true;

        return;
    }

    executeBulkAction(action);
}

function assignBulkProfile(profileId: number | null): void {
    if (selectedIds.value.length === 0 || busyBulkAction.value !== null) {
        return;
    }

    busyBulkAction.value = 'profile';

    router.post(
        SeriesController.bulk.url(),
        { ids: selectedIds.value, action: 'profile', profile_id: profileId },
        {
            preserveScroll: true,
            onFinish: () => {
                busyBulkAction.value = null;
            },
        },
    );
}

function executeBulkAction(action: Exclude<BulkAction, 'profile'>): void {
    if (selectedIds.value.length === 0 || busyBulkAction.value !== null) {
        return;
    }

    busyBulkAction.value = action;

    router.post(
        SeriesController.bulk.url(),
        { ids: selectedIds.value, action },
        {
            preserveScroll: true,
            onSuccess: () => {
                isConfirmBulkConvertOpen.value = false;
            },
            onFinish: () => {
                busyBulkAction.value = null;
            },
        },
    );
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Series" />

        <PageToolbar overflow-breakpoint="lg">
            <div
                :class="
                    isSelectMode
                        ? 'hidden items-stretch sm:flex'
                        : 'flex items-stretch'
                "
            >
                <PageToolbarButton
                    label="Sync"
                    :icon="faArrowsRotate"
                    :is-spinning="
                        isSyncing || (isLibrarySyncing && summary.total === 0)
                    "
                    :is-disabled="
                        !hasSonarrConnection ||
                        (isLibrarySyncing && summary.total === 0)
                    "
                    data-test="sync-series"
                    @click="triggerSync"
                />

                <PageToolbarSeparator />
            </div>

            <PageToolbarButton
                :label="isSelectMode ? 'Done' : 'Select Series'"
                :icon="isSelectMode ? faXmark : faSquareCheck"
                :is-active="isSelectMode"
                :aria-pressed="isSelectMode"
                :is-disabled="series.data.length === 0 && !isSelectMode"
                data-test="series-select-mode"
                @click="toggleSelectMode"
            />

            <PageToolbarButton
                v-if="isSelectMode"
                :label="allVisibleSelected ? 'Unselect All' : 'Select All'"
                :icon="faCheckDouble"
                :aria-pressed="allVisibleSelected"
                data-test="series-select-all"
                @click="toggleSelectAll"
            />

            <template #right>
                <div class="hidden items-stretch lg:flex">
                    <PageToolbarButton
                        label="Options"
                        :icon="faSliders"
                        data-test="series-options"
                        @click="isOptionsOpen = true"
                    />

                    <PageToolbarSeparator />

                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <PageToolbarButton
                                label="View"
                                :icon="faEye"
                                data-test="series-view-menu"
                            />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuLabel>View</DropdownMenuLabel>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem @click="setView('table')">
                                <span
                                    :class="
                                        viewMode === 'table'
                                            ? 'font-semibold text-primary'
                                            : ''
                                    "
                                >
                                    Table
                                </span>
                            </DropdownMenuItem>
                            <DropdownMenuItem @click="setView('posters')">
                                <span
                                    :class="
                                        viewMode === 'posters'
                                            ? 'font-semibold text-primary'
                                            : ''
                                    "
                                >
                                    Posters
                                </span>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            label="Sort"
                            :icon="faSort"
                            :is-active="isSortActive"
                            data-test="series-sort-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>Sort by</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="item in SORTS"
                            :key="item.value"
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

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            :label="
                                filter === 'all' ? 'Filter' : activeFilterLabel
                            "
                            :icon="faFilter"
                            :is-active="filter !== 'all'"
                            data-test="series-filter-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>Filter</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="item in FILTERS"
                            :key="item.value"
                            @click="selectFilter(item.value)"
                        >
                            <span
                                :class="
                                    filter === item.value
                                        ? 'font-semibold text-primary'
                                        : ''
                                "
                            >
                                {{ item.label }}
                            </span>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>

            <template #overflow>
                <DropdownMenuItem @click="isOptionsOpen = true">
                    <FontAwesomeIcon
                        :icon="faSliders"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    Options
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuLabel>View</DropdownMenuLabel>
                <DropdownMenuItem @click="setView('table')">
                    <span
                        :class="
                            viewMode === 'table'
                                ? 'font-semibold text-primary'
                                : ''
                        "
                    >
                        Table
                    </span>
                </DropdownMenuItem>
                <DropdownMenuItem @click="setView('posters')">
                    <span
                        :class="
                            viewMode === 'posters'
                                ? 'font-semibold text-primary'
                                : ''
                        "
                    >
                        Posters
                    </span>
                </DropdownMenuItem>
            </template>
        </PageToolbar>

        <PageContentBody>
            <EmptyState
                v-if="!hasSonarrConnection && summary.total === 0"
                :icon="faTv"
                title="No Sonarr connected yet"
                description="Connect a Sonarr instance in Settings to sync your TV library, inspect which episodes already match their profile, and convert the ones that need work."
                data-test="series-no-connection"
            >
                <template #actions>
                    <Button as-child>
                        <Link :href="arrIndex.url('sonarr')">
                            Connect Sonarr
                        </Link>
                    </Button>
                </template>
            </EmptyState>

            <template v-else>
                <div
                    v-if="summary.total > 0 || hasActiveFilters"
                    class="mb-4 flex flex-wrap items-center justify-between gap-3"
                    data-test="series-subbar"
                >
                    <form class="w-full sm:w-72" @submit.prevent="submitSearch">
                        <div class="relative">
                            <FontAwesomeIcon
                                :icon="faMagnifyingGlass"
                                class="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-xs text-muted-foreground"
                            />
                            <input
                                v-model="searchInput"
                                type="search"
                                placeholder="Filter series…"
                                aria-label="Filter series"
                                class="h-8 w-full rounded-[4px] border border-input bg-card pr-8 pl-8 text-xs text-foreground placeholder:text-muted-foreground focus:border-ring focus:outline-none focus-visible:ring-2 focus-visible:ring-ring/30"
                                data-test="series-search"
                            />
                            <button
                                v-if="searchInput"
                                type="button"
                                class="absolute top-1/2 right-0 inline-flex size-8 -translate-y-1/2 items-center justify-center rounded-[4px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Clear search"
                                @click="clearSearch"
                            >
                                <FontAwesomeIcon
                                    :icon="faXmark"
                                    class="text-xs"
                                />
                            </button>
                        </div>
                    </form>

                    <div
                        v-if="filter !== 'all'"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <Badge
                            variant="secondary"
                            class="h-8 gap-1 py-0 pr-0 pl-2.5 text-xs font-normal"
                        >
                            <span>Filter: {{ activeFilterLabel }}</span>
                            <button
                                type="button"
                                class="inline-flex size-8 items-center justify-center rounded-r-full hover:bg-foreground/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Clear filter"
                                @click="selectFilter('all')"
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
                            class="inline-flex h-8 items-center rounded px-2 text-xs text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            @click="clearFilters"
                        >
                            Clear all
                        </button>
                    </div>
                </div>

                <EmptyState
                    v-if="series.data.length === 0"
                    :icon="
                        hasActiveFilters
                            ? faFilter
                            : isLibrarySyncing
                              ? faArrowsRotate
                              : faTv
                    "
                    :variant="
                        !hasActiveFilters && isLibrarySyncing
                            ? 'info'
                            : 'default'
                    "
                    :class="
                        !hasActiveFilters && isLibrarySyncing
                            ? '[&>div:first-child_svg]:animate-spin'
                            : undefined
                    "
                    :title="
                        hasActiveFilters
                            ? 'No series match the current filter'
                            : isLibrarySyncing
                              ? 'Syncing your library…'
                              : 'No series synced yet'
                    "
                    :description="
                        hasActiveFilters
                            ? 'Try clearing or adjusting your search or filter criteria.'
                            : isLibrarySyncing
                              ? 'Cidarr is fetching your series from Sonarr and inspecting playback compatibility. They will appear here automatically.'
                              : 'Sync your Sonarr library to inspect series and see which episodes need conversion.'
                    "
                    data-test="series-empty"
                >
                    <template #actions>
                        <Button
                            v-if="hasActiveFilters"
                            type="button"
                            variant="outline"
                            @click="clearFilters"
                        >
                            Clear filters
                        </Button>
                        <Button
                            v-else-if="hasSonarrConnection"
                            type="button"
                            :disabled="isSyncing || isLibrarySyncing"
                            @click="triggerSync"
                        >
                            <FontAwesomeIcon
                                :icon="faArrowsRotate"
                                :spin="isSyncing || isLibrarySyncing"
                                class="mr-1.5 text-xs"
                            />
                            {{ isLibrarySyncing ? 'Syncing…' : 'Sync now' }}
                        </Button>
                    </template>
                </EmptyState>

                <template v-else>
                    <div
                        v-if="viewMode === 'table'"
                        class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th
                                        v-if="isSelectMode"
                                        class="w-10 px-3 py-2.5 text-center"
                                    >
                                        <Checkbox
                                            :model-value="allVisibleSelected"
                                            aria-label="Select all series"
                                            @update:model-value="
                                                toggleSelectAll
                                            "
                                        />
                                    </th>
                                    <th class="w-10 px-3 py-2.5 font-medium">
                                        <span class="sr-only">Managed</span>
                                    </th>
                                    <th
                                        class="min-w-[180px] px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('title')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('title')"
                                        >
                                            Title
                                            <FontAwesomeIcon
                                                :icon="sortIcon('title')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'title'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        v-if="hasColumn('year')"
                                        class="w-20 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('year')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('year')"
                                        >
                                            Year
                                            <FontAwesomeIcon
                                                :icon="sortIcon('year')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'year'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        v-if="hasColumn('network')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Network
                                    </th>
                                    <th
                                        v-if="hasColumn('profile')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Profile
                                    </th>
                                    <th
                                        v-if="hasColumn('seasons')"
                                        class="w-24 px-3 py-2.5 font-medium"
                                    >
                                        Seasons
                                    </th>
                                    <th
                                        v-if="hasColumn('progress')"
                                        class="w-48 px-3 py-2.5 font-medium"
                                    >
                                        Episodes
                                    </th>
                                    <th
                                        v-if="hasColumn('size')"
                                        class="w-28 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('size')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('size')"
                                        >
                                            Size
                                            <FontAwesomeIcon
                                                :icon="sortIcon('size')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'size'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        v-if="hasColumn('added')"
                                        class="w-36 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('added')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('added')"
                                        >
                                            Added
                                            <FontAwesomeIcon
                                                :icon="sortIcon('added')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'added'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        v-if="hasColumn('instance')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Sonarr
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(item, index) in series.data"
                                    :key="item.id"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    :class="
                                        isSelectMode &&
                                        selectedIds.includes(item.id)
                                            ? 'bg-accent/40'
                                            : ''
                                    "
                                    data-test="series-row"
                                >
                                    <td
                                        v-if="isSelectMode"
                                        class="px-3 py-2 text-center"
                                        @click="
                                            (e: MouseEvent) =>
                                                toggleSelectionAt(
                                                    index,
                                                    e.shiftKey,
                                                )
                                        "
                                    >
                                        <Checkbox
                                            :model-value="
                                                selectedIds.includes(item.id)
                                            "
                                            :aria-label="`Select ${item.title}`"
                                            @click.stop="
                                                (e: MouseEvent) => {
                                                    lastCheckboxShiftKey =
                                                        e.shiftKey;
                                                }
                                            "
                                            @update:model-value="
                                                handleRowCheckboxUpdate(index)
                                            "
                                        />
                                    </td>
                                    <td class="px-2 py-1.5 text-center">
                                        <ManagedToggleButton
                                            :managed="item.managed"
                                            :loading="
                                                togglingIds.includes(item.id)
                                            "
                                            entity-label="series"
                                            @toggle="toggleManaged(item)"
                                        />
                                    </td>
                                    <td class="px-3 py-2 font-medium">
                                        <Link
                                            :href="seriesShow.url(item.id)"
                                            class="text-link hover:text-link-hover hover:underline"
                                        >
                                            {{ item.title }}
                                        </Link>
                                    </td>
                                    <td
                                        v-if="hasColumn('year')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ item.year ?? '—' }}
                                    </td>
                                    <td
                                        v-if="hasColumn('network')"
                                        class="px-3 py-2 text-muted-foreground"
                                    >
                                        {{ item.network ?? '—' }}
                                    </td>
                                    <td
                                        v-if="hasColumn('profile')"
                                        class="px-3 py-2 whitespace-nowrap"
                                    >
                                        <Badge
                                            variant="outline"
                                            :title="
                                                item.profileSource === 'tag' &&
                                                item.matchedTag
                                                    ? `Matched via Sonarr tag #${item.matchedTag}`
                                                    : item.profileSource ===
                                                        'manual'
                                                      ? 'Manually assigned in Cidarr'
                                                      : 'Default profile'
                                            "
                                            :class="
                                                item.profileSource === 'default'
                                                    ? 'text-muted-foreground'
                                                    : 'border-primary/40 text-foreground'
                                            "
                                        >
                                            {{ item.effectiveProfileName }}
                                        </Badge>
                                    </td>
                                    <td
                                        v-if="hasColumn('seasons')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ item.seasonCount }}
                                    </td>
                                    <td
                                        v-if="hasColumn('progress')"
                                        class="px-3 py-2 whitespace-nowrap"
                                        :title="progressTitle(item)"
                                    >
                                        <Badge
                                            v-if="!item.managed"
                                            variant="outline"
                                            class="border-border text-muted-foreground"
                                        >
                                            Unmanaged
                                        </Badge>
                                        <span
                                            v-else-if="
                                                item.managedFileCount === 0
                                            "
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{
                                                item.fileCount > 0
                                                    ? 'No managed files'
                                                    : 'No files'
                                            }}
                                        </span>
                                        <div
                                            v-else
                                            class="flex items-center gap-2"
                                        >
                                            <div
                                                class="flex h-2.5 w-24 overflow-hidden rounded-full bg-muted"
                                            >
                                                <div
                                                    v-if="
                                                        progressSegments(item)
                                                            .matchesProfile > 0
                                                    "
                                                    class="h-full bg-success transition-all"
                                                    :style="{
                                                        width: `${progressSegments(item).matchesProfile}%`,
                                                    }"
                                                />
                                                <div
                                                    v-if="
                                                        progressSegments(item)
                                                            .converting > 0
                                                    "
                                                    class="h-full bg-info transition-all"
                                                    :style="{
                                                        width: `${progressSegments(item).converting}%`,
                                                    }"
                                                />
                                                <div
                                                    v-if="
                                                        progressSegments(item)
                                                            .needsWork > 0
                                                    "
                                                    class="h-full bg-warning transition-all"
                                                    :style="{
                                                        width: `${progressSegments(item).needsWork}%`,
                                                    }"
                                                />
                                                <div
                                                    v-if="
                                                        progressSegments(item)
                                                            .issues > 0
                                                    "
                                                    class="h-full bg-destructive transition-all"
                                                    :style="{
                                                        width: `${progressSegments(item).issues}%`,
                                                    }"
                                                />
                                                <div
                                                    v-if="
                                                        progressSegments(item)
                                                            .pending > 0
                                                    "
                                                    class="h-full bg-info/60 transition-all"
                                                    :style="{
                                                        width: `${progressSegments(item).pending}%`,
                                                    }"
                                                />
                                            </div>
                                            <span
                                                class="text-xs text-muted-foreground tabular-nums"
                                            >
                                                {{ item.matchesProfileCount }} /
                                                {{ item.managedFileCount }}
                                            </span>
                                        </div>
                                    </td>
                                    <td
                                        v-if="hasColumn('size')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{
                                            item.size > 0
                                                ? formatBytes(item.size)
                                                : '—'
                                        }}
                                    </td>
                                    <td
                                        v-if="hasColumn('added')"
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                        :title="formatDateTime(item.addedAt)"
                                    >
                                        {{ formatDateCell(item.addedAt) }}
                                    </td>
                                    <td
                                        v-if="hasColumn('instance')"
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ item.connectionName ?? '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-else
                        class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 xl:grid-cols-7"
                        data-test="series-posters"
                    >
                        <div
                            v-for="(item, index) in series.data"
                            :key="item.id"
                            class="group relative flex flex-col overflow-hidden rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                            :class="[
                                isSelectMode ? 'cursor-pointer' : '',
                                isSelectMode && selectedIds.includes(item.id)
                                    ? 'ring-2 ring-emerald-700 dark:ring-brand'
                                    : '',
                            ]"
                            @click="
                                (e: MouseEvent) =>
                                    isSelectMode &&
                                    toggleSelectionAt(index, e.shiftKey)
                            "
                        >
                            <div class="relative aspect-[2/3] bg-muted">
                                <div class="h-full w-full">
                                    <img
                                        v-if="item.posterUrl"
                                        :src="item.posterUrl"
                                        :alt="item.title"
                                        loading="lazy"
                                        class="h-full w-full object-cover"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/40"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faTv"
                                            class="text-4xl"
                                        />
                                    </div>
                                </div>

                                <div
                                    class="absolute top-1.5 left-1.5 z-10 rounded bg-black/65"
                                >
                                    <ManagedToggleButton
                                        :managed="item.managed"
                                        :loading="togglingIds.includes(item.id)"
                                        entity-label="series"
                                        :on-dark="true"
                                        @toggle="toggleManaged(item)"
                                    />
                                </div>

                                <div
                                    v-if="isSelectMode"
                                    class="absolute top-1.5 right-1.5 z-10 flex size-8 items-center justify-center rounded bg-black/65"
                                    @click.stop="
                                        (e: MouseEvent) =>
                                            toggleSelectionAt(index, e.shiftKey)
                                    "
                                >
                                    <Checkbox
                                        :model-value="
                                            selectedIds.includes(item.id)
                                        "
                                        :aria-label="`Select ${item.title}`"
                                        @click.stop="
                                            (e: MouseEvent) => {
                                                lastCheckboxShiftKey =
                                                    e.shiftKey;
                                            }
                                        "
                                        @update:model-value="
                                            handleRowCheckboxUpdate(index)
                                        "
                                    />
                                </div>
                            </div>

                            <div
                                class="flex h-1.5 w-full overflow-hidden bg-muted"
                                :title="progressTitle(item)"
                            >
                                <div
                                    v-if="
                                        !item.managed ||
                                        item.managedFileCount === 0
                                    "
                                    class="h-full w-full bg-muted-foreground/40"
                                />
                                <template v-else>
                                    <div
                                        v-if="
                                            progressSegments(item)
                                                .matchesProfile > 0
                                        "
                                        class="h-full bg-success"
                                        :style="{
                                            width: `${progressSegments(item).matchesProfile}%`,
                                        }"
                                    />
                                    <div
                                        v-if="
                                            progressSegments(item).converting >
                                            0
                                        "
                                        class="h-full bg-info"
                                        :style="{
                                            width: `${progressSegments(item).converting}%`,
                                        }"
                                    />
                                    <div
                                        v-if="
                                            progressSegments(item).needsWork > 0
                                        "
                                        class="h-full bg-warning"
                                        :style="{
                                            width: `${progressSegments(item).needsWork}%`,
                                        }"
                                    />
                                    <div
                                        v-if="progressSegments(item).issues > 0"
                                        class="h-full bg-destructive"
                                        :style="{
                                            width: `${progressSegments(item).issues}%`,
                                        }"
                                    />
                                    <div
                                        v-if="
                                            progressSegments(item).pending > 0
                                        "
                                        class="h-full bg-info/60"
                                        :style="{
                                            width: `${progressSegments(item).pending}%`,
                                        }"
                                    />
                                </template>
                            </div>

                            <div class="flex flex-col gap-0.5 p-2 text-center">
                                <span
                                    v-if="isSelectMode"
                                    class="truncate text-xs font-medium text-foreground"
                                    :title="item.title"
                                >
                                    {{ item.title }}
                                </span>
                                <Link
                                    v-else
                                    :href="seriesShow.url(item.id)"
                                    class="truncate text-xs font-medium text-foreground after:absolute after:inset-0 after:rounded-[4px] hover:text-link focus-visible:underline focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    :title="item.title"
                                >
                                    {{ item.title }}
                                </Link>
                                <span
                                    class="text-[11px] text-muted-foreground tabular-nums"
                                >
                                    <template v-if="!item.managed">
                                        Unmanaged
                                    </template>
                                    <template
                                        v-else-if="item.managedFileCount === 0"
                                    >
                                        {{
                                            item.fileCount > 0
                                                ? 'No managed files'
                                                : 'No files'
                                        }}
                                    </template>
                                    <template v-else>
                                        {{ item.matchesProfileCount }} /
                                        {{ item.managedFileCount }} match
                                        profile
                                    </template>
                                </span>
                            </div>
                        </div>
                    </div>

                    <PaginationBar
                        class="mt-4"
                        :current-page="series.currentPage"
                        :last-page="series.lastPage"
                        :total="series.total"
                        :from="series.from"
                        :to="series.to"
                        item-label="series"
                        @page="
                            (page) =>
                                visitWith({ page: page <= 1 ? null : page })
                        "
                    />

                    <div
                        class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-[4px] bg-card px-4 py-3 text-xs text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                        data-test="series-footer"
                    >
                        <div class="flex flex-wrap items-center gap-4">
                            <span class="inline-flex items-center gap-1.5">
                                <span
                                    class="h-2.5 w-2.5 rounded-full bg-success"
                                />
                                Matches Profile ({{ summary.matchesProfile }})
                            </span>
                            <span class="inline-flex items-center gap-1.5">
                                <span
                                    class="h-2.5 w-2.5 rounded-full bg-warning"
                                />
                                Needs Work ({{ summary.needsWork }})
                            </span>
                            <span
                                v-if="summary.converting > 0"
                                class="inline-flex items-center gap-1.5"
                            >
                                <span
                                    class="h-2.5 w-2.5 rounded-full bg-info"
                                />
                                Converting ({{ summary.converting }})
                            </span>
                            <span
                                v-if="summary.issues > 0"
                                class="inline-flex items-center gap-1.5"
                            >
                                <span
                                    class="h-2.5 w-2.5 rounded-full bg-destructive"
                                />
                                Missing / Error ({{ summary.issues }})
                            </span>
                            <span class="inline-flex items-center gap-1.5">
                                <span
                                    class="h-2.5 w-2.5 rounded-full bg-muted-foreground/40"
                                />
                                Unmanaged ({{ summary.unmanaged }})
                            </span>
                        </div>

                        <div
                            class="flex flex-wrap items-center gap-4 tabular-nums"
                        >
                            <span>Series: {{ summary.total }}</span>
                            <span
                                title="Managed is Cidarr-only and never changes whether a series is monitored in Sonarr."
                            >
                                Managed: {{ summary.managed }}
                                <span class="text-muted-foreground/75"
                                    >(Cidarr-only)</span
                                >
                            </span>
                            <span>Files: {{ summary.totalFiles }}</span>
                            <span>
                                Total Size: {{ formatBytes(summary.totalSize) }}
                            </span>
                        </div>
                    </div>
                </template>
            </template>
        </PageContentBody>

        <MassEditFooter
            v-if="isSelectMode"
            :selected-count="selectedIds.length"
            singular-label="series"
            plural-label="series"
            :busy-action="busyBulkAction"
            :profiles="profiles"
            @action="handleBulkAction"
            @assign-profile="assignBulkProfile"
            @clear="clearSelection"
            @done="toggleSelectMode"
        />

        <ConfirmDialog
            v-model:open="isConfirmBulkConvertOpen"
            title="Convert managed episodes needing work?"
            :description="
                selectedQueueableFileCount > 0
                    ? `This will queue ${selectedQueueableFileCount} managed episode ${selectedQueueableFileCount === 1 ? 'file' : 'files'} across ${selectedIds.length} selected series.`
                    : `No managed episodes in the ${selectedIds.length} selected series need work.`
            "
            :confirm-label="
                selectedQueueableFileCount > 0
                    ? `Queue ${selectedQueueableFileCount} ${selectedQueueableFileCount === 1 ? 'file' : 'files'}`
                    : 'Queue'
            "
            :confirm-disabled="selectedQueueableFileCount === 0"
            :loading="busyBulkAction === 'convert'"
            @confirm="executeBulkAction('convert')"
        >
            <p
                class="text-xs text-muted-foreground"
                data-test="convert-recycle-note"
            >
                <template v-if="recycleBinEnabled">
                    Originals will be moved to
                    <code class="font-mono">.cidarr-recycle</code> (restorable
                    in Activity → History).
                </template>
                <template v-else>
                    Originals will be replaced in place after verification.
                    Enable Recycle Bin in
                    <Link
                        :href="mediaManagementEdit.url()"
                        class="text-link hover:text-link-hover hover:underline"
                    >
                        Media Management
                    </Link>
                    to keep backups.
                </template>
            </p>
        </ConfirmDialog>

        <TableOptionsModal
            v-model:open="isOptionsOpen"
            :page-size="pageSize"
            page-size-help-text="Number of series to show on each page."
            :columns="availableColumns"
            :selected-columns="visibleColumns"
            :columns-hint="
                viewMode === 'posters'
                    ? 'Column visibility applies to Table view.'
                    : undefined
            "
            @save="saveOptions"
        />
    </div>
</template>
