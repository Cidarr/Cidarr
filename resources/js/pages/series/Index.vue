<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowUpWideShort,
    faArrowsRotate,
    faCheckDouble,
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
import { Head, Link, router } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, onMounted, ref, watch } from 'vue';
import SeriesController from '@/actions/App/Http/Controllers/Library/SeriesController';
import FormGroup from '@/components/FormGroup.vue';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MassEditFooter, {
    type BulkAction,
} from '@/components/library/MassEditFooter.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Input } from '@/components/ui/input';
import { useDateFormat } from '@/composables/useDateFormat';
import { useTablePageSize } from '@/composables/useTablePageSize';
import { formatBytes } from '@/lib/formatBytes';
import { index as seriesIndex, show as seriesShow } from '@/routes/series';
import { index as arrIndex } from '@/routes/settings/arr';

type SeriesRow = {
    id: number;
    title: string;
    year: number | null;
    network: string | null;
    seriesStatus: string | null;
    posterUrl: string | null;
    managed: boolean;
    addedAt: string | null;
    connectionName: string | null;
    seasonCount: number;
    episodeCount: number;
    fileCount: number;
    managedFileCount: number;
    directPlayCount: number;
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
    directPlay: number;
    needsWork: number;
    unmanaged: number;
    managed: number;
    totalFiles: number;
    totalSize: number;
};

const props = defineProps<{
    search: string;
    filter: string;
    sort: string;
    direction: 'asc' | 'desc';
    pageSize: number;
    hasSonarrConnection: boolean;
    multipleConnections: boolean;
    summary: SeriesSummary;
    series: PaginatedSeries;
}>();

const VIEW_STORAGE_KEY = 'cidarr:series:view';
const COLUMNS_STORAGE_KEY = 'cidarr:series:columns';

type ColumnKey =
    | 'year'
    | 'network'
    | 'seasons'
    | 'progress'
    | 'size'
    | 'added'
    | 'instance';

const ALL_COLUMNS: Array<{ key: ColumnKey; label: string }> = [
    { key: 'year', label: 'Year' },
    { key: 'network', label: 'Network' },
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
    { value: 'needs_work', label: 'Needs work' },
    { value: 'direct_play', label: 'Direct play' },
    { value: 'managed', label: 'Managed' },
    { value: 'unmanaged', label: 'Unmanaged' },
    { value: 'pending', label: 'Pending analysis' },
    { value: 'missing', label: 'Missing' },
    { value: 'error', label: 'Error' },
    { value: 'no_file', label: 'No files' },
];

const SORTS = [
    { value: 'title', label: 'Title' },
    { value: 'year', label: 'Year' },
    { value: 'size', label: 'Size' },
    { value: 'added', label: 'Added' },
];

const searchInput = ref(props.search);
const viewMode = ref<'table' | 'posters'>('table');
const visibleColumns = ref<ColumnKey[]>([...DEFAULT_COLUMNS]);
const isSyncing = ref(false);
const isOptionsOpen = ref(false);
const draftPageSize = ref(props.pageSize);
const draftColumns = ref<ColumnKey[]>([...DEFAULT_COLUMNS]);
const togglingIds = ref<number[]>([]);
const isSelectMode = ref(false);
const selectedIds = ref<number[]>([]);
const lastSelectedIndex = ref<number | null>(null);
const busyBulkAction = ref<BulkAction | null>(null);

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
        } else if (props.multipleConnections) {
            visibleColumns.value = [...DEFAULT_COLUMNS, 'instance'];
        }
    } catch {
        return;
    }
});

const activeFilterLabel = computed(
    () =>
        FILTERS.find((item) => item.value === props.filter)?.label ?? 'Filter',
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
    visitWith({ search: searchInput.value.trim() || null, page: null });
}

watch(
    () => props.search,
    (value) => {
        if (value !== searchInput.value.trim()) {
            searchInput.value = value;
        }
    },
);

watchDebounced(
    searchInput,
    (value) => {
        const trimmed = value.trim();

        if (trimmed === props.search) {
            return;
        }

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

function openOptions(): void {
    draftPageSize.value = props.pageSize;
    draftColumns.value = [...visibleColumns.value];
    isOptionsOpen.value = true;
}

function toggleDraftColumn(key: ColumnKey, checked: boolean): void {
    if (checked) {
        if (!draftColumns.value.includes(key)) {
            draftColumns.value = [...draftColumns.value, key];
        }
    } else {
        draftColumns.value = draftColumns.value.filter((item) => item !== key);
    }
}

function saveOptions(): void {
    visibleColumns.value = [...draftColumns.value];

    try {
        window.localStorage.setItem(
            COLUMNS_STORAGE_KEY,
            JSON.stringify(visibleColumns.value),
        );
    } catch {
        // ignore storage failures
    }

    isOptionsOpen.value = false;

    if (draftPageSize.value !== props.pageSize) {
        applyPageSize(draftPageSize.value);
    }
}

function hasColumn(key: ColumnKey): boolean {
    return visibleColumns.value.includes(key);
}

function trackedFiles(item: SeriesRow): number {
    return item.managedFileCount;
}

function progressPercent(item: SeriesRow): number {
    const tracked = trackedFiles(item);

    if (tracked === 0) {
        return 0;
    }

    return Math.round((item.directPlayCount / tracked) * 100);
}

function progressBarClass(item: SeriesRow): string {
    if (item.activeConversionCount > 0) {
        return 'bg-info';
    }

    if (!item.managed) {
        return 'bg-muted-foreground/40';
    }

    if (item.missingCount > 0 || item.errorCount > 0) {
        return 'bg-destructive';
    }

    if (item.needsWorkCount > 0) {
        return 'bg-warning';
    }

    if (item.directPlayCount > 0 && item.pendingCount === 0) {
        return 'bg-success';
    }

    return 'bg-muted-foreground/40';
}

function progressTitle(item: SeriesRow): string {
    if (!item.managed) {
        return `Unmanaged · ${item.fileCount} files`;
    }

    if (item.fileCount === 0) {
        return 'No files on disk';
    }

    const parts = [
        `${item.directPlayCount} / ${trackedFiles(item)} direct play`,
    ];

    if (item.needsWorkCount > 0) {
        parts.push(`${item.needsWorkCount} need work`);
    }

    if (item.activeConversionCount > 0) {
        parts.push(`${item.activeConversionCount} converting`);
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

function runBulkAction(action: BulkAction): void {
    if (selectedIds.value.length === 0 || busyBulkAction.value !== null) {
        return;
    }

    busyBulkAction.value = action;

    router.post(
        SeriesController.bulk.url(),
        { ids: selectedIds.value, action },
        {
            preserveScroll: true,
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

        <PageToolbar>
            <PageToolbarButton
                label="Sync"
                :icon="faArrowsRotate"
                :is-spinning="isSyncing"
                :is-disabled="!hasSonarrConnection"
                data-test="sync-series"
                @click="triggerSync"
            />

            <PageToolbarSeparator />

            <PageToolbarButton
                :label="isSelectMode ? 'Done' : 'Select Series'"
                :icon="isSelectMode ? faXmark : faSquareCheck"
                :is-disabled="series.data.length === 0 && !isSelectMode"
                data-test="series-select-mode"
                @click="toggleSelectMode"
            />

            <PageToolbarButton
                v-if="isSelectMode"
                :label="allVisibleSelected ? 'Unselect All' : 'Select All'"
                :icon="faCheckDouble"
                data-test="series-select-all"
                @click="toggleSelectAll"
            />

            <PageToolbarSeparator />

            <form class="flex items-center px-2" @submit.prevent="submitSearch">
                <div class="relative">
                    <FontAwesomeIcon
                        :icon="faMagnifyingGlass"
                        class="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-xs text-toolbar-foreground/60"
                    />
                    <input
                        v-model="searchInput"
                        type="search"
                        placeholder="Filter series…"
                        aria-label="Filter series"
                        class="h-8 w-44 rounded border border-white/15 bg-black/20 pr-2.5 pl-7 text-xs text-toolbar-foreground placeholder:text-toolbar-foreground/60 focus:border-brand focus:outline-none sm:w-56"
                        data-test="series-search"
                    />
                </div>
            </form>

            <template #right>
                <PageToolbarButton
                    label="Options"
                    :icon="faSliders"
                    data-test="series-options"
                    @click="openOptions"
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

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            label="Sort"
                            :icon="faSort"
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
        </PageToolbar>

        <PageContentBody>
            <div
                v-if="!hasSonarrConnection && summary.total === 0"
                class="rounded-[4px] bg-card p-8 text-center shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                data-test="series-no-connection"
            >
                <FontAwesomeIcon
                    :icon="faTv"
                    class="mb-3 text-3xl text-muted-foreground"
                />
                <h2 class="text-lg font-medium">No Sonarr connected</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Connect a Sonarr instance to sync your TV library and see
                    which episodes already direct-play.
                </p>
                <div class="mt-4">
                    <Button as-child>
                        <Link :href="arrIndex('sonarr')">Connect Sonarr</Link>
                    </Button>
                </div>
            </div>

            <div
                v-else-if="series.data.length === 0"
                class="rounded-[4px] bg-card p-8 text-center text-sm text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                data-test="series-empty"
            >
                <template v-if="summary.total === 0">
                    No series synced yet. Click <strong>Sync</strong> to import
                    your Sonarr library.
                </template>
                <template v-else>
                    No series match the current filter.
                </template>
            </div>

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
                                        @update:model-value="toggleSelectAll"
                                    />
                                </th>
                                <th class="w-10 px-3 py-2.5" />
                                <th class="px-3 py-2.5 font-medium">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 hover:text-foreground"
                                        @click="selectSort('title')"
                                    >
                                        Title
                                        <FontAwesomeIcon
                                            :icon="faSort"
                                            class="text-[10px] opacity-60"
                                        />
                                    </button>
                                </th>
                                <th
                                    v-if="hasColumn('year')"
                                    class="w-20 px-3 py-2.5 font-medium"
                                >
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 hover:text-foreground"
                                        @click="selectSort('year')"
                                    >
                                        Year
                                    </button>
                                </th>
                                <th
                                    v-if="hasColumn('network')"
                                    class="px-3 py-2.5 font-medium"
                                >
                                    Network
                                </th>
                                <th
                                    v-if="hasColumn('seasons')"
                                    class="w-24 px-3 py-2.5 font-medium"
                                >
                                    Seasons
                                </th>
                                <th
                                    v-if="hasColumn('progress')"
                                    class="w-44 px-3 py-2.5 font-medium"
                                >
                                    Direct Play
                                </th>
                                <th
                                    v-if="hasColumn('size')"
                                    class="w-28 px-3 py-2.5 font-medium"
                                >
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 hover:text-foreground"
                                        @click="selectSort('size')"
                                    >
                                        Size
                                    </button>
                                </th>
                                <th
                                    v-if="hasColumn('added')"
                                    class="w-36 px-3 py-2.5 font-medium"
                                >
                                    Added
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
                                            toggleSelectionAt(index, e.shiftKey)
                                    "
                                >
                                    <Checkbox
                                        :model-value="
                                            selectedIds.includes(item.id)
                                        "
                                        :aria-label="`Select ${item.title}`"
                                        @click.stop="
                                            (e: MouseEvent) =>
                                                toggleSelectionAt(
                                                    index,
                                                    e.shiftKey,
                                                )
                                        "
                                    />
                                </td>
                                <td class="px-3 py-2 text-center">
                                    <ManagedToggleButton
                                        :managed="item.managed"
                                        :loading="togglingIds.includes(item.id)"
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
                                    <div class="flex items-center gap-2">
                                        <div
                                            class="h-2.5 w-24 overflow-hidden rounded-full bg-muted"
                                        >
                                            <div
                                                class="h-full transition-all"
                                                :class="progressBarClass(item)"
                                                :style="{
                                                    width: `${item.fileCount > 0 ? Math.max(progressPercent(item), item.needsWorkCount > 0 ? 100 : 0) : 0}%`,
                                                }"
                                            />
                                        </div>
                                        <span
                                            class="text-xs text-muted-foreground tabular-nums"
                                        >
                                            {{ item.directPlayCount }} /
                                            {{ trackedFiles(item) }}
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
                        class="group flex flex-col overflow-hidden rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                        :class="
                            isSelectMode && selectedIds.includes(item.id)
                                ? 'ring-2 ring-brand'
                                : ''
                        "
                        @click="
                            (e: MouseEvent) =>
                                isSelectMode &&
                                toggleSelectionAt(index, e.shiftKey)
                        "
                    >
                        <div class="relative aspect-[2/3] bg-muted">
                            <component
                                :is="isSelectMode ? 'div' : Link"
                                :href="
                                    isSelectMode
                                        ? undefined
                                        : seriesShow.url(item.id)
                                "
                                class="block h-full w-full"
                                :class="isSelectMode ? 'cursor-pointer' : ''"
                            >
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
                            </component>

                            <div
                                class="absolute top-1.5 left-1.5 rounded bg-black/65 p-0.5"
                            >
                                <ManagedToggleButton
                                    :managed="item.managed"
                                    :loading="togglingIds.includes(item.id)"
                                    @toggle="toggleManaged(item)"
                                />
                            </div>

                            <div
                                v-if="isSelectMode"
                                class="absolute top-1.5 right-1.5 rounded bg-black/65 p-1"
                                @click.stop="
                                    (e: MouseEvent) =>
                                        toggleSelectionAt(index, e.shiftKey)
                                "
                            >
                                <Checkbox
                                    :model-value="selectedIds.includes(item.id)"
                                    :aria-label="`Select ${item.title}`"
                                />
                            </div>
                        </div>

                        <div
                            class="h-1.5 w-full bg-muted"
                            :title="progressTitle(item)"
                        >
                            <div
                                class="h-full"
                                :class="progressBarClass(item)"
                                :style="{
                                    width: `${item.fileCount > 0 ? Math.max(progressPercent(item), item.needsWorkCount > 0 ? 100 : 0) : 100}%`,
                                }"
                            />
                        </div>

                        <div class="flex flex-col gap-0.5 p-2 text-center">
                            <Link
                                :href="seriesShow.url(item.id)"
                                class="truncate text-xs font-medium text-foreground hover:text-link"
                                :title="item.title"
                            >
                                {{ item.title }}
                            </Link>
                            <span
                                class="text-[11px] text-muted-foreground tabular-nums"
                            >
                                {{ item.directPlayCount }} /
                                {{ trackedFiles(item) }} direct play
                            </span>
                        </div>
                    </div>
                </div>

                <div
                    v-if="series.lastPage > 1"
                    class="mt-4 flex items-center justify-between text-xs text-muted-foreground"
                >
                    <span>
                        Showing {{ series.from ?? 0 }}–{{ series.to ?? 0 }} of
                        {{ series.total }}
                    </span>
                    <div class="flex gap-2">
                        <Button
                            v-if="series.prevPageUrl"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link :href="series.prevPageUrl">Previous</Link>
                        </Button>
                        <Button
                            v-if="series.nextPageUrl"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link :href="series.nextPageUrl">Next</Link>
                        </Button>
                    </div>
                </div>

                <div
                    class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-[4px] bg-card px-4 py-3 text-xs text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    data-test="series-footer"
                >
                    <div class="flex flex-wrap items-center gap-4">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-success" />
                            Direct play ({{ summary.directPlay }})
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-warning" />
                            Needs work ({{ summary.needsWork }})
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span
                                class="h-2.5 w-2.5 rounded-full bg-muted-foreground/40"
                            />
                            Unmanaged ({{ summary.unmanaged }})
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-4 tabular-nums">
                        <span>Series: {{ summary.total }}</span>
                        <span>Files: {{ summary.totalFiles }}</span>
                        <span>
                            Total Size: {{ formatBytes(summary.totalSize) }}
                        </span>
                    </div>
                </div>
            </template>
        </PageContentBody>

        <MassEditFooter
            v-if="isSelectMode"
            :selected-count="selectedIds.length"
            singular-label="series"
            plural-label="series"
            :busy-action="busyBulkAction"
            @action="runBulkAction"
        />

        <Dialog v-model:open="isOptionsOpen">
            <DialogContent class="sm:max-w-md" data-test="series-options-modal">
                <DialogHeader>
                    <DialogTitle>Table Options</DialogTitle>
                    <DialogDescription class="sr-only">
                        Choose visible columns and page size for Series.
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-5" @submit.prevent="saveOptions">
                    <FormGroup
                        label="Page Size"
                        for="series_page_size"
                        help-text="Number of series to show on each page."
                    >
                        <Input
                            id="series_page_size"
                            v-model.number="draftPageSize"
                            type="number"
                            :min="5"
                            :max="250"
                            class="w-32"
                        />
                    </FormGroup>

                    <div class="space-y-2">
                        <div class="text-sm font-medium">Columns</div>
                        <div class="grid grid-cols-2 gap-2">
                            <label
                                v-for="col in ALL_COLUMNS"
                                :key="col.key"
                                class="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    :model-value="
                                        draftColumns.includes(col.key)
                                    "
                                    @update:model-value="
                                        (val) =>
                                            toggleDraftColumn(
                                                col.key,
                                                val === true,
                                            )
                                    "
                                />
                                <span>{{ col.label }}</span>
                            </label>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="isOptionsOpen = false"
                        >
                            Close
                        </Button>
                        <Button type="submit">Save</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
