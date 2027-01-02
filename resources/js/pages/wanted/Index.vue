<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowRight,
    faArrowUpWideShort,
    faArrowsRotate,
    faBookmark,
    faBoxOpen,
    faChevronDown,
    faChevronUp,
    faCircleCheck,
    faClipboardList,
    faClock,
    faFilm,
    faFilter,
    faForwardFast,
    faMagnifyingGlass,
    faPlay,
    faPlug,
    faSliders,
    faSort,
    faSpinner,
    faTags,
    faTv,
    faVideo,
    faVolumeHigh,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import NeedsWorkController from '@/actions/App/Http/Controllers/Library/NeedsWorkController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
import WorkTypeBadge from '@/components/library/WorkTypeBadge.vue';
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
import { useTablePageSize } from '@/composables/useTablePageSize';
import { formatBytes } from '@/lib/formatBytes';
import { queue as activityQueue } from '@/routes/activity';
import { index as moviesIndex } from '@/routes/movies';
import { index as seriesIndex } from '@/routes/series';
import { index as arrIndex } from '@/routes/settings/arr';
import { edit as mediaManagementEdit } from '@/routes/settings/media-management';
import { index as wantedIndex } from '@/routes/wanted';

type WorkCategoryKey = 'metadata' | 'remux' | 'audio' | 'video';

type DryRunCategory = {
    label: string;
    description: string;
    count: number;
    size: number;
    estimatedSeconds: number | null;
};

type DryRunSummary = {
    totalFiles: number;
    totalSize: number;
    estimatedSeconds: number | null;
    categories: Record<WorkCategoryKey, DryRunCategory>;
};

type WantedRow = {
    id: number;
    mediaType: 'movie' | 'episode';
    title: string;
    subtitle: string | null;
    href: string | null;
    fileName: string;
    quality: string | null;
    size: number | null;
    connectionName: string | null;
    workType: WorkCategoryKey;
    workLabel: string;
    estimatedSeconds: number | null;
    reasons: string[];
    plannedSteps: string[];
    activeConversionStatus: string | null;
};

type PaginatedItems = {
    data: WantedRow[];
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
    prevPageUrl: string | null;
    nextPageUrl: string | null;
};

const props = defineProps<{
    search: string;
    type: string;
    work: string;
    sort: string;
    direction: 'asc' | 'desc';
    pageSize: number;
    hasArrConnections: boolean;
    analysedManagedCount: number;
    pendingCount: number;
    queuedCount: number;
    dryRun: DryRunSummary;
    filteredDryRun: DryRunSummary;
    items: PaginatedItems;
}>();

const CATEGORY_ORDER: WorkCategoryKey[] = [
    'metadata',
    'remux',
    'audio',
    'video',
];

const CATEGORY_CAPTIONS: Record<WorkCategoryKey, string> = {
    metadata: 'Fast layout/tag fix · no re-encode',
    remux: 'Fast container swap · no quality loss',
    audio: 'Audio only · video untouched',
    video: 'Full re-encode · slowest',
};

const TYPE_FILTERS = [
    { value: 'all', label: 'All media' },
    { value: 'movies', label: 'Movies' },
    { value: 'series', label: 'Series' },
];

const WORK_FILTERS: Array<{ value: string; label: string }> = [
    { value: 'all', label: 'All changes' },
    { value: 'metadata', label: 'Metadata only' },
    { value: 'remux', label: 'Remux only' },
    { value: 'audio', label: 'Audio only' },
    { value: 'video', label: 'Video re-encode' },
];

const SORTS = [
    { value: 'title', label: 'Title' },
    { value: 'work', label: 'Change type' },
    { value: 'duration', label: 'Est. time' },
    { value: 'size', label: 'Size' },
];

const page = usePage<{
    recycleBinEnabled?: boolean;
    librarySync?: { syncing: string[] } | null;
}>();
const recycleBinEnabled = computed(() => Boolean(page.props.recycleBinEnabled));
const isLibrarySyncing = computed(
    () => (page.props.librarySync?.syncing.length ?? 0) > 0,
);

const searchInput = ref(props.search);
const lastRequestedSearch = ref(props.search);
const selectedIds = ref<number[]>([]);
const isConvertingBulk = ref(false);
const confirmConvertMode = ref<'selected' | 'filtered' | 'all' | null>(null);
const isDryRunOpen = ref(false);
const isOptionsOpen = ref(false);
const convertingIds = ref<number[]>([]);
const unmanagingIds = ref<number[]>([]);

const isConfirmConvertOpen = computed({
    get: () => confirmConvertMode.value !== null,
    set: (open: boolean) => {
        if (!open && !isConvertingBulk.value) {
            confirmConvertMode.value = null;
        }
    },
});

const { applyPageSize, buildQuery } = useTablePageSize(
    'wanted',
    25,
    () => props.pageSize,
    (query) => wantedIndex.url({ query }),
    () => ({
        search: props.search || null,
        type: props.type !== 'all' ? props.type : null,
        work: props.work !== 'all' ? props.work : null,
        sort: props.sort !== 'title' ? props.sort : null,
        direction: props.direction !== 'asc' ? props.direction : null,
    }),
);

watch(
    () => props.items.data,
    (rows) => {
        const visibleIds = new Set(rows.map((row) => row.id));
        selectedIds.value = selectedIds.value.filter((id) =>
            visibleIds.has(id),
        );
    },
);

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
            wantedIndex.url({
                query: buildQuery({ search: trimmed || null, page: null }),
            }),
            {},
            { preserveScroll: true, preserveState: true, replace: true },
        );
    },
    { debounce: 250 },
);

const selectableIds = computed(() =>
    props.items.data
        .filter((row) => row.activeConversionStatus === null)
        .map((row) => row.id),
);

const allVisibleSelected = computed(
    () =>
        selectableIds.value.length > 0 &&
        selectableIds.value.every((id) => selectedIds.value.includes(id)),
);

const hasActiveFilters = computed(
    () => props.type !== 'all' || props.work !== 'all' || props.search !== '',
);

const isSortActive = computed(
    () => props.sort !== 'title' || props.direction !== 'asc',
);

const isFilterMenuActive = computed(
    () => props.type !== 'all' || props.work !== 'all',
);

const activeTypeLabel = computed(
    () => TYPE_FILTERS.find((item) => item.value === props.type)?.label ?? '',
);

const activeWorkLabel = computed(
    () => WORK_FILTERS.find((item) => item.value === props.work)?.label ?? '',
);

const activeFilterLabel = computed(() => {
    const activeCount =
        (props.type !== 'all' ? 1 : 0) + (props.work !== 'all' ? 1 : 0);

    if (activeCount > 1) {
        return `${activeCount} Filters`;
    }

    if (props.work !== 'all') {
        return activeWorkLabel.value || 'Filter';
    }

    if (props.type !== 'all') {
        return activeTypeLabel.value || 'Filter';
    }

    return 'Filter';
});

const selectedRows = computed(() => {
    const idSet = new Set(selectedIds.value);

    return props.items.data.filter(
        (row) => idSet.has(row.id) && row.activeConversionStatus === null,
    );
});

const selectedDryRun = computed<DryRunSummary>(() => {
    const categories: Record<WorkCategoryKey, DryRunCategory> = {
        metadata: {
            ...props.dryRun.categories.metadata,
            count: 0,
            size: 0,
            estimatedSeconds: null,
        },
        remux: {
            ...props.dryRun.categories.remux,
            count: 0,
            size: 0,
            estimatedSeconds: null,
        },
        audio: {
            ...props.dryRun.categories.audio,
            count: 0,
            size: 0,
            estimatedSeconds: null,
        },
        video: {
            ...props.dryRun.categories.video,
            count: 0,
            size: 0,
            estimatedSeconds: null,
        },
    };

    let totalSize = 0;
    let totalSeconds = 0;
    let hasAnyEstimate = false;

    for (const row of selectedRows.value) {
        const category = categories[row.workType];
        const size = row.size ?? 0;

        category.count += 1;
        category.size += size;
        totalSize += size;

        if (row.estimatedSeconds !== null) {
            category.estimatedSeconds =
                (category.estimatedSeconds ?? 0) + row.estimatedSeconds;
            totalSeconds += row.estimatedSeconds;
            hasAnyEstimate = true;
        }
    }

    return {
        totalFiles: selectedRows.value.length,
        totalSize,
        estimatedSeconds: hasAnyEstimate ? totalSeconds : null,
        categories,
    };
});

const confirmSummary = computed(() => {
    if (confirmConvertMode.value === 'selected') {
        return selectedDryRun.value;
    }

    if (confirmConvertMode.value === 'filtered') {
        return props.filteredDryRun;
    }

    return props.dryRun;
});

const confirmTitle = computed(() => {
    if (confirmConvertMode.value === 'selected') {
        return 'Convert selected files needing work?';
    }

    if (confirmConvertMode.value === 'filtered') {
        return 'Convert filtered files needing work?';
    }

    return 'Convert all files needing work?';
});

const confirmDescription = computed(() => {
    const scope =
        confirmConvertMode.value === 'selected'
            ? 'selected'
            : confirmConvertMode.value === 'filtered'
              ? 'matching'
              : 'managed';
    const noun = confirmSummary.value.totalFiles === 1 ? 'file' : 'files';
    const estimate =
        confirmSummary.value.estimatedSeconds !== null
            ? `, estimated ${formatEstimate(confirmSummary.value.estimatedSeconds)}`
            : '';

    return `This will queue ${confirmSummary.value.totalFiles} ${scope} ${noun} (${formatBytes(confirmSummary.value.totalSize)}${estimate}) for conversion.`;
});

const hasNoNeedsWorkAtAll = computed(
    () => props.dryRun.totalFiles === 0 && props.queuedCount === 0,
);

function visitWith(overrides: Record<string, string | number | null>): void {
    router.get(
        wantedIndex.url({ query: buildQuery(overrides) }),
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

function selectType(value: string): void {
    visitWith({ type: value === 'all' ? null : value, page: null });
}

function selectWork(value: string): void {
    visitWith({ work: value === 'all' ? null : value, page: null });
}

function clearAllFilters(): void {
    lastRequestedSearch.value = '';
    searchInput.value = '';
    visitWith({ type: null, work: null, search: null, page: null });
}

function toggleCategoryFilter(key: WorkCategoryKey): void {
    selectWork(props.work === key ? 'all' : key);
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

function toggleSelectAll(checked: boolean): void {
    selectedIds.value = checked ? [...selectableIds.value] : [];
}

function toggleSelectRow(id: number, checked: boolean): void {
    if (checked) {
        if (!selectedIds.value.includes(id)) {
            selectedIds.value = [...selectedIds.value, id];
        }
    } else {
        selectedIds.value = selectedIds.value.filter((item) => item !== id);
    }
}

function openConvertConfirm(mode: 'selected' | 'filtered' | 'all'): void {
    if (mode === 'selected' && selectedIds.value.length === 0) {
        return;
    }

    confirmConvertMode.value = mode;
}

function submitConfirmConvert(): void {
    if (isConvertingBulk.value || confirmConvertMode.value === null) {
        return;
    }

    const mode = confirmConvertMode.value;
    const payload =
        mode === 'selected'
            ? { ids: selectedIds.value }
            : mode === 'filtered'
              ? {
                    filtered: true,
                    type: props.type,
                    work: props.work,
                    search: props.search,
                }
              : { all: true };

    isConvertingBulk.value = true;

    router.post(NeedsWorkController.convert.url(), payload, {
        preserveScroll: true,
        onSuccess: () => {
            if (mode === 'selected') {
                selectedIds.value = [];
            }

            confirmConvertMode.value = null;
        },
        onFinish: () => {
            isConvertingBulk.value = false;
        },
    });
}

function convertSingle(row: WantedRow): void {
    if (
        convertingIds.value.includes(row.id) ||
        unmanagingIds.value.includes(row.id)
    ) {
        return;
    }

    convertingIds.value = [...convertingIds.value, row.id];

    router.post(
        NeedsWorkController.convert.url(),
        { ids: [row.id] },
        {
            preserveScroll: true,
            onFinish: () => {
                convertingIds.value = convertingIds.value.filter(
                    (id) => id !== row.id,
                );
            },
        },
    );
}

function unmanageRow(row: WantedRow): void {
    if (
        unmanagingIds.value.includes(row.id) ||
        convertingIds.value.includes(row.id)
    ) {
        return;
    }

    unmanagingIds.value = [...unmanagingIds.value, row.id];

    router.patch(
        NeedsWorkController.unmanage.url(row.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                unmanagingIds.value = unmanagingIds.value.filter(
                    (id) => id !== row.id,
                );
            },
        },
    );
}

function saveOptions(nextPageSize: number): void {
    if (nextPageSize !== props.pageSize) {
        applyPageSize(nextPageSize);
    }
}

function workIconColor(workType: WorkCategoryKey): string {
    switch (workType) {
        case 'metadata':
            return 'text-emerald-600 dark:text-emerald-400/85';
        case 'remux':
            return 'text-sky-600 dark:text-sky-400/85';
        case 'audio':
            return 'text-amber-600 dark:text-amber-400/85';
        case 'video':
            return 'text-rose-600 dark:text-rose-300/85';
    }
}

function workIcon(workType: WorkCategoryKey) {
    switch (workType) {
        case 'metadata':
            return faTags;
        case 'remux':
            return faBoxOpen;
        case 'audio':
            return faVolumeHigh;
        case 'video':
            return faVideo;
    }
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

function formatEstimate(seconds: number | null): string {
    if (seconds === null || seconds <= 0) {
        return '—';
    }

    if (seconds < 60) {
        return `~${seconds}s`;
    }

    const totalMinutes = Math.round(seconds / 60);

    if (totalMinutes < 60) {
        return `~${totalMinutes}m`;
    }

    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;

    if (hours < 24) {
        return minutes > 0 ? `~${hours}h ${minutes}m` : `~${hours}h`;
    }

    const days = Math.floor(hours / 24);
    const remainingHours = hours % 24;

    return remainingHours > 0 ? `~${days}d ${remainingHours}h` : `~${days}d`;
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Needs Work" />

        <PageToolbar overflow-breakpoint="lg">
            <PageToolbarButton
                label="Convert Selected"
                :icon="faPlay"
                :is-spinning="
                    isConvertingBulk && confirmConvertMode === 'selected'
                "
                :is-disabled="selectedIds.length === 0"
                data-test="wanted-convert-selected"
                @click="openConvertConfirm('selected')"
            />

            <div class="hidden items-stretch sm:flex">
                <PageToolbarButton
                    v-if="hasActiveFilters"
                    :label="`Convert Filtered (${filteredDryRun.totalFiles})`"
                    :icon="faForwardFast"
                    :is-spinning="
                        isConvertingBulk && confirmConvertMode === 'filtered'
                    "
                    :is-disabled="filteredDryRun.totalFiles === 0"
                    data-test="wanted-convert-filtered"
                    @click="openConvertConfirm('filtered')"
                />

                <PageToolbarButton
                    :label="
                        hasActiveFilters
                            ? `Convert All (${dryRun.totalFiles})`
                            : 'Convert All'
                    "
                    :icon="faForwardFast"
                    :is-spinning="
                        isConvertingBulk && confirmConvertMode === 'all'
                    "
                    :is-disabled="dryRun.totalFiles === 0"
                    data-test="wanted-convert-all"
                    @click="openConvertConfirm('all')"
                />
            </div>

            <template #right>
                <div class="hidden items-stretch lg:flex">
                    <PageToolbarButton
                        label="Options"
                        :icon="faSliders"
                        data-test="wanted-options"
                        @click="isOptionsOpen = true"
                    />

                    <PageToolbarButton
                        label="Dry-Run"
                        title="Preview what Cidarr would do across the entire library"
                        :icon="faClipboardList"
                        data-test="wanted-dry-run"
                        @click="isDryRunOpen = true"
                    />

                    <PageToolbarSeparator />
                </div>

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            label="Sort"
                            :icon="faSort"
                            :is-active="isSortActive"
                            data-test="wanted-sort-menu"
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
                            :label="activeFilterLabel"
                            :icon="faFilter"
                            :is-active="isFilterMenuActive"
                            data-test="wanted-filter-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="w-48">
                        <DropdownMenuLabel>Media Type</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="item in TYPE_FILTERS"
                            :key="item.value"
                            @click="selectType(item.value)"
                        >
                            <span
                                :class="
                                    type === item.value
                                        ? 'font-semibold text-primary'
                                        : ''
                                "
                            >
                                {{ item.label }}
                            </span>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel>Change type</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="item in WORK_FILTERS"
                            :key="item.value"
                            @click="selectWork(item.value)"
                        >
                            <span
                                :class="
                                    work === item.value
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
                <DropdownMenuItem
                    v-if="hasActiveFilters"
                    class="sm:hidden"
                    :disabled="filteredDryRun.totalFiles === 0"
                    @click="openConvertConfirm('filtered')"
                >
                    <FontAwesomeIcon
                        :icon="faForwardFast"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    Convert Filtered ({{ filteredDryRun.totalFiles }})
                </DropdownMenuItem>
                <DropdownMenuItem
                    class="sm:hidden"
                    :disabled="dryRun.totalFiles === 0"
                    @click="openConvertConfirm('all')"
                >
                    <FontAwesomeIcon
                        :icon="faForwardFast"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    {{
                        hasActiveFilters
                            ? `Convert All (${dryRun.totalFiles})`
                            : 'Convert All'
                    }}
                </DropdownMenuItem>
                <DropdownMenuSeparator class="sm:hidden" />
                <DropdownMenuItem @click="isOptionsOpen = true">
                    <FontAwesomeIcon
                        :icon="faSliders"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    Options
                </DropdownMenuItem>
                <DropdownMenuItem @click="isDryRunOpen = true">
                    <FontAwesomeIcon
                        :icon="faClipboardList"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    Dry-Run Report
                </DropdownMenuItem>
            </template>
        </PageToolbar>

        <PageContentBody>
            <div v-if="hasNoNeedsWorkAtAll" data-test="wanted-empty-all">
                <EmptyState
                    v-if="!hasArrConnections"
                    :icon="faPlug"
                    title="No Radarr or Sonarr connected yet"
                    description="Connect Radarr or Sonarr in Settings to sync your library and see which files need conversion."
                    data-test="wanted-empty-no-arr"
                >
                    <template #actions>
                        <Button as-child>
                            <Link :href="arrIndex.url('radarr')">
                                Connect Radarr
                            </Link>
                        </Button>
                        <Button as-child variant="outline">
                            <Link :href="arrIndex.url('sonarr')">
                                Connect Sonarr
                            </Link>
                        </Button>
                    </template>
                </EmptyState>

                <EmptyState
                    v-else-if="isLibrarySyncing && analysedManagedCount === 0"
                    :icon="faArrowsRotate"
                    variant="info"
                    class="[&>div:first-child_svg]:animate-spin"
                    title="Syncing your library…"
                    description="Cidarr is syncing your connected libraries and checking playback compatibility. Anything that needs work will appear here automatically."
                    data-test="wanted-empty-syncing"
                />

                <EmptyState
                    v-else-if="pendingCount > 0 && analysedManagedCount === 0"
                    :icon="faClock"
                    variant="info"
                    title="Analysing your library…"
                    :description="`Cidarr is inspecting ${pendingCount} managed ${pendingCount === 1 ? 'file' : 'files'}. Anything that needs work will appear here as analysis finishes.`"
                    data-test="wanted-empty-analysing"
                />

                <EmptyState
                    v-else-if="analysedManagedCount === 0"
                    :icon="faBookmark"
                    title="No managed files analysed yet"
                    description="Sync your library or mark movies and series as Managed so Cidarr can check them for playback compatibility."
                    data-test="wanted-empty-unmanaged"
                >
                    <template #actions>
                        <Button as-child variant="outline">
                            <Link :href="moviesIndex.url()">Browse Movies</Link>
                        </Button>
                        <Button as-child variant="outline">
                            <Link :href="seriesIndex.url()">Browse Series</Link>
                        </Button>
                    </template>
                </EmptyState>

                <EmptyState
                    v-else
                    :icon="faCircleCheck"
                    variant="success"
                    title="Everything matches its profile"
                    :description="
                        pendingCount > 0
                            ? `All ${analysedManagedCount} analysed ${analysedManagedCount === 1 ? 'file' : 'files'} in your managed library already match their playback profile (${pendingCount} more still being analysed).`
                            : `All ${analysedManagedCount} analysed ${analysedManagedCount === 1 ? 'file' : 'files'} in your managed library already match their playback profile — nothing needs conversion.`
                    "
                    data-test="wanted-empty-matches-profile"
                />
            </div>

            <template v-else>
                <div
                    v-if="queuedCount > 0"
                    class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-[4px] border border-info/40 bg-info/10 px-4 py-2.5 text-xs"
                    data-test="wanted-queued-banner"
                >
                    <div class="flex items-center gap-2 text-foreground">
                        <FontAwesomeIcon
                            :icon="faSpinner"
                            spin
                            class="text-info"
                        />
                        <span>
                            <template v-if="dryRun.totalFiles === 0">
                                {{ queuedCount }}
                                {{
                                    queuedCount === 1 ? 'file is' : 'files are'
                                }}
                                currently in the queue. Nothing else needs work
                                right now.
                            </template>
                            <template v-else>
                                {{ queuedCount }}
                                {{
                                    queuedCount === 1 ? 'file is' : 'files are'
                                }}
                                already in the queue.
                            </template>
                        </span>
                    </div>
                    <Link
                        :href="activityQueue.url()"
                        class="inline-flex items-center gap-1 font-medium text-link hover:text-link-hover hover:underline"
                    >
                        View Queue
                        <FontAwesomeIcon
                            :icon="faArrowRight"
                            class="text-[10px]"
                        />
                    </Link>
                </div>

                <div
                    v-if="dryRun.totalFiles > 0"
                    class="mb-5 grid grid-cols-2 gap-3 xl:grid-cols-5"
                    data-test="wanted-dry-run-strip"
                >
                    <button
                        v-for="key in CATEGORY_ORDER"
                        :key="key"
                        type="button"
                        :aria-pressed="work === key"
                        class="flex cursor-pointer flex-col justify-between gap-2 rounded-[4px] border border-border/40 bg-card px-3 py-2.5 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.08)] transition-all hover:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:px-4 sm:py-3"
                        :class="[
                            work === key
                                ? 'bg-accent/60 ring-1 ring-emerald-700 dark:ring-brand'
                                : '',
                            dryRun.categories[key].count === 0 && work !== key
                                ? 'opacity-55 hover:opacity-85'
                                : '',
                        ]"
                        @click="toggleCategoryFilter(key)"
                    >
                        <div class="space-y-0.5">
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-[11px] font-medium tracking-wide text-muted-foreground uppercase"
                                >
                                    {{ dryRun.categories[key].label }}
                                </span>
                                <FontAwesomeIcon
                                    :icon="workIcon(key)"
                                    class="shrink-0 text-xs"
                                    :class="workIconColor(key)"
                                />
                            </div>
                            <p
                                class="text-[11px] leading-snug text-muted-foreground/85"
                            >
                                {{ CATEGORY_CAPTIONS[key] }}
                            </p>
                        </div>
                        <div
                            class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-2 xl:flex-col xl:items-start xl:gap-1 2xl:flex-row 2xl:items-baseline 2xl:justify-between 2xl:gap-2"
                        >
                            <span
                                class="text-2xl leading-none font-semibold text-foreground tabular-nums"
                            >
                                {{ dryRun.categories[key].count }}
                            </span>
                            <span
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                <template
                                    v-if="dryRun.categories[key].count > 0"
                                >
                                    <template
                                        v-if="
                                            dryRun.categories[key]
                                                .estimatedSeconds !== null
                                        "
                                    >
                                        {{
                                            formatEstimate(
                                                dryRun.categories[key]
                                                    .estimatedSeconds,
                                            )
                                        }}
                                        ·
                                    </template>
                                    {{
                                        formatBytes(dryRun.categories[key].size)
                                    }}
                                </template>
                                <template v-else>None</template>
                            </span>
                        </div>
                    </button>

                    <button
                        type="button"
                        class="col-span-2 flex cursor-pointer flex-col justify-between gap-2 rounded-[4px] border border-border/40 bg-card px-3 py-2.5 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.08)] transition-all hover:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:px-4 sm:py-3 xl:col-span-1"
                        data-test="wanted-dry-run-total"
                        @click="isDryRunOpen = true"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span
                                class="text-[11px] font-medium tracking-wide text-muted-foreground uppercase"
                            >
                                Ready to Queue
                            </span>
                            <span
                                class="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700 dark:text-brand"
                            >
                                View report
                                <FontAwesomeIcon
                                    :icon="faArrowRight"
                                    class="text-[9px]"
                                />
                            </span>
                        </div>
                        <div
                            class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-2 xl:flex-col xl:items-start xl:gap-1 2xl:flex-row 2xl:items-baseline 2xl:justify-between 2xl:gap-2"
                        >
                            <span
                                class="text-2xl leading-none font-semibold text-foreground tabular-nums"
                            >
                                {{ dryRun.totalFiles }}
                            </span>
                            <span
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                <template
                                    v-if="dryRun.estimatedSeconds !== null"
                                >
                                    {{
                                        formatEstimate(dryRun.estimatedSeconds)
                                    }}
                                    ·
                                </template>
                                {{ formatBytes(dryRun.totalSize) }}
                            </span>
                        </div>
                    </button>
                </div>

                <p
                    v-if="
                        dryRun.totalFiles > 0 &&
                        dryRun.estimatedSeconds === null
                    "
                    class="mb-4 text-xs text-muted-foreground"
                >
                    Time estimates will appear automatically once you've
                    converted a few files on this machine.
                </p>

                <div
                    class="mb-4 flex flex-wrap items-center justify-between gap-3"
                    data-test="wanted-subbar"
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
                                placeholder="Filter titles…"
                                aria-label="Filter titles"
                                class="h-8 w-full rounded-[4px] border border-input bg-card pr-8 pl-8 text-xs text-foreground placeholder:text-muted-foreground focus:border-ring focus:outline-none focus-visible:ring-2 focus-visible:ring-ring/30"
                                data-test="wanted-search"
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
                        v-if="isFilterMenuActive"
                        class="flex flex-wrap items-center gap-1.5"
                        data-test="wanted-filter-chips"
                    >
                        <Badge
                            v-if="type !== 'all'"
                            variant="secondary"
                            class="h-8 gap-1 py-0 pr-0 pl-2.5 text-xs font-normal"
                        >
                            <span>Media: {{ activeTypeLabel }}</span>
                            <button
                                type="button"
                                class="inline-flex size-8 items-center justify-center rounded-r-full hover:bg-foreground/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Clear media filter"
                                @click="selectType('all')"
                            >
                                <FontAwesomeIcon
                                    :icon="faXmark"
                                    class="text-[10px]"
                                />
                            </button>
                        </Badge>
                        <Badge
                            v-if="work !== 'all'"
                            variant="secondary"
                            class="h-8 gap-1 py-0 pr-0 pl-2.5 text-xs font-normal"
                        >
                            <span>Change type: {{ activeWorkLabel }}</span>
                            <button
                                type="button"
                                class="inline-flex size-8 items-center justify-center rounded-r-full hover:bg-foreground/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Clear change type filter"
                                @click="selectWork('all')"
                            >
                                <FontAwesomeIcon
                                    :icon="faXmark"
                                    class="text-[10px]"
                                />
                            </button>
                        </Badge>
                        <button
                            v-if="
                                (type !== 'all' ? 1 : 0) +
                                    (work !== 'all' ? 1 : 0) +
                                    (search !== '' ? 1 : 0) >
                                1
                            "
                            type="button"
                            class="inline-flex h-8 items-center rounded px-2 text-xs text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            data-test="wanted-clear-filters"
                            @click="clearAllFilters"
                        >
                            Clear all
                        </button>
                    </div>
                </div>

                <EmptyState
                    v-if="items.data.length === 0"
                    :icon="faFilter"
                    title="No files match the current filter"
                    description="Try clearing or adjusting your active filters to see more files."
                    data-test="wanted-empty-filtered"
                >
                    <template #actions>
                        <Button
                            type="button"
                            variant="outline"
                            @click="clearAllFilters"
                        >
                            Clear filters
                        </Button>
                    </template>
                </EmptyState>

                <template v-else>
                    <div
                        class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <table class="w-full min-w-[760px] text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="w-10 px-3 py-2.5 text-center">
                                        <Checkbox
                                            :model-value="allVisibleSelected"
                                            :disabled="
                                                selectableIds.length === 0
                                            "
                                            aria-label="Select all"
                                            @update:model-value="
                                                (val) =>
                                                    toggleSelectAll(
                                                        val === true,
                                                    )
                                            "
                                        />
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
                                        class="w-40 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('work')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('work')"
                                        >
                                            Change type
                                            <FontAwesomeIcon
                                                :icon="sortIcon('work')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'work'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        class="min-w-[200px] px-3 py-2.5 font-medium"
                                    >
                                        Why it needs work
                                    </th>
                                    <th
                                        class="w-24 px-3 py-2.5 font-medium"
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
                                        class="w-24 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('duration')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('duration')"
                                        >
                                            Est. Time
                                            <FontAwesomeIcon
                                                :icon="sortIcon('duration')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'duration'
                                                        ? 'text-primary'
                                                        : 'opacity-40'
                                                "
                                            />
                                        </button>
                                    </th>
                                    <th
                                        class="w-24 px-3 py-2.5 text-right font-medium"
                                    >
                                        <span class="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in items.data"
                                    :key="row.id"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    data-test="wanted-row"
                                >
                                    <td
                                        class="px-3 py-2.5 text-center align-top"
                                    >
                                        <Checkbox
                                            :model-value="
                                                selectedIds.includes(row.id)
                                            "
                                            :disabled="
                                                row.activeConversionStatus !==
                                                null
                                            "
                                            :aria-label="`Select ${row.title}`"
                                            @update:model-value="
                                                (val) =>
                                                    toggleSelectRow(
                                                        row.id,
                                                        val === true,
                                                    )
                                            "
                                        />
                                    </td>
                                    <td class="px-3 py-2.5 align-top">
                                        <div class="flex items-start gap-2">
                                            <FontAwesomeIcon
                                                :icon="
                                                    row.mediaType === 'movie'
                                                        ? faFilm
                                                        : faTv
                                                "
                                                class="mt-1 shrink-0 text-xs text-muted-foreground"
                                            />
                                            <div class="min-w-0">
                                                <Link
                                                    v-if="row.href"
                                                    :href="row.href"
                                                    class="font-medium text-link hover:text-link-hover hover:underline"
                                                >
                                                    {{ row.title }}
                                                </Link>
                                                <span
                                                    v-else
                                                    class="font-medium"
                                                >
                                                    {{ row.title }}
                                                </span>
                                                <div
                                                    v-if="row.subtitle"
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    {{ row.subtitle }}
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td
                                        class="px-3 py-2.5 align-top whitespace-nowrap"
                                    >
                                        <MediaStatusBadge
                                            v-if="row.activeConversionStatus"
                                            status="needs_work"
                                            :active-conversion-status="
                                                row.activeConversionStatus
                                            "
                                            :href="activityQueue.url()"
                                        />
                                        <WorkTypeBadge
                                            v-else
                                            :work-type="row.workType"
                                            :label="row.workLabel"
                                        />
                                    </td>
                                    <td
                                        class="max-w-md px-3 py-2.5 align-top text-xs text-muted-foreground"
                                    >
                                        <div
                                            v-if="row.reasons.length > 0"
                                            class="space-y-1"
                                        >
                                            <div
                                                v-for="(
                                                    reason, idx
                                                ) in row.reasons.slice(0, 2)"
                                                :key="idx"
                                                class="line-clamp-2"
                                                :title="reason"
                                            >
                                                {{ reason }}
                                            </div>
                                            <div
                                                v-if="row.reasons.length > 2"
                                                class="text-[11px] opacity-75"
                                            >
                                                +{{ row.reasons.length - 2 }}
                                                more
                                            </div>
                                        </div>
                                        <span v-else>—</span>
                                    </td>
                                    <td
                                        class="px-3 py-2.5 align-top whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ formatBytes(row.size) }}
                                    </td>
                                    <td
                                        class="px-3 py-2.5 align-top text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{
                                            formatEstimate(row.estimatedSeconds)
                                        }}
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-right align-top whitespace-nowrap"
                                    >
                                        <div
                                            class="inline-flex items-center gap-2"
                                        >
                                            <button
                                                type="button"
                                                class="inline-flex size-8 items-center justify-center rounded text-muted-foreground transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none enabled:hover:bg-accent enabled:hover:text-primary disabled:cursor-not-allowed disabled:opacity-35"
                                                :disabled="
                                                    row.activeConversionStatus !==
                                                        null ||
                                                    convertingIds.includes(
                                                        row.id,
                                                    ) ||
                                                    unmanagingIds.includes(
                                                        row.id,
                                                    )
                                                "
                                                :title="
                                                    row.activeConversionStatus !==
                                                    null
                                                        ? 'Already in the conversion queue'
                                                        : 'Convert now'
                                                "
                                                aria-label="Convert now"
                                                :data-test="`wanted-convert-${row.id}`"
                                                @click="convertSingle(row)"
                                            >
                                                <FontAwesomeIcon
                                                    :icon="
                                                        convertingIds.includes(
                                                            row.id,
                                                        )
                                                            ? faSpinner
                                                            : faPlay
                                                    "
                                                    :spin="
                                                        convertingIds.includes(
                                                            row.id,
                                                        )
                                                    "
                                                    class="text-xs"
                                                />
                                            </button>
                                            <ManagedToggleButton
                                                :managed="true"
                                                :loading="
                                                    unmanagingIds.includes(
                                                        row.id,
                                                    )
                                                "
                                                :disabled="
                                                    convertingIds.includes(
                                                        row.id,
                                                    )
                                                "
                                                tooltip="Unmanage — leave this item alone and remove it from Needs Work."
                                                :data-test="`wanted-unmanage-${row.id}`"
                                                @toggle="unmanageRow(row)"
                                            />
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <PaginationBar
                        class="mt-4"
                        :current-page="items.currentPage"
                        :last-page="items.lastPage"
                        :total="items.total"
                        :from="items.from"
                        :to="items.to"
                        item-label="files"
                        @page="
                            (page) =>
                                visitWith({ page: page <= 1 ? null : page })
                        "
                    />
                </template>
            </template>
        </PageContentBody>

        <TableOptionsModal
            v-model:open="isOptionsOpen"
            :page-size="pageSize"
            page-size-help-text="Number of files to show on each page."
            @save="(size) => saveOptions(size)"
        />

        <Dialog v-model:open="isDryRunOpen">
            <DialogContent class="sm:max-w-xl" data-test="dry-run-modal">
                <DialogHeader>
                    <DialogTitle>Library Dry-Run Report</DialogTitle>
                    <DialogDescription>
                        What Cidarr would do across your remaining managed files
                        that need work, without changing any files.
                    </DialogDescription>
                </DialogHeader>

                <div class="space-y-3">
                    <div
                        v-for="key in CATEGORY_ORDER"
                        :key="key"
                        class="flex items-start justify-between gap-4 rounded border border-border/60 p-3"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <WorkTypeBadge
                                    :work-type="key"
                                    :label="dryRun.categories[key].label"
                                />
                                <span class="text-sm font-medium tabular-nums">
                                    {{ dryRun.categories[key].count }}
                                    {{
                                        dryRun.categories[key].count === 1
                                            ? 'file'
                                            : 'files'
                                    }}
                                </span>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                {{ dryRun.categories[key].description }}
                            </p>
                        </div>
                        <div
                            class="shrink-0 text-right text-xs text-muted-foreground tabular-nums"
                        >
                            <div class="font-medium text-foreground">
                                {{
                                    formatEstimate(
                                        dryRun.categories[key].estimatedSeconds,
                                    )
                                }}
                            </div>
                            <div>
                                {{ formatBytes(dryRun.categories[key].size) }}
                            </div>
                        </div>
                    </div>

                    <div
                        class="flex items-center justify-between rounded bg-muted/50 px-3 py-2.5 text-sm"
                    >
                        <span class="font-medium">
                            Total ({{ dryRun.totalFiles }}
                            {{ dryRun.totalFiles === 1 ? 'file' : 'files' }} ·
                            {{ formatBytes(dryRun.totalSize) }})
                        </span>
                        <span class="font-semibold tabular-nums">
                            {{ formatEstimate(dryRun.estimatedSeconds) }}
                        </span>
                    </div>

                    <p
                        v-if="dryRun.estimatedSeconds !== null"
                        class="text-xs text-muted-foreground"
                    >
                        Time estimates are based on this server's past
                        conversion speed.
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        Time estimates will be calculated automatically once
                        you've converted a few files on this machine.
                    </p>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="isDryRunOpen = false"
                    >
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isConfirmConvertOpen"
            :title="confirmTitle"
            :description="confirmDescription"
            :confirm-label="`Queue ${confirmSummary.totalFiles} ${confirmSummary.totalFiles === 1 ? 'file' : 'files'}`"
            :confirm-disabled="confirmSummary.totalFiles === 0"
            :loading="isConvertingBulk"
            @confirm="submitConfirmConvert"
        >
            <div class="space-y-3" data-test="confirm-convert-all">
                <ul class="space-y-1 text-sm text-muted-foreground">
                    <li
                        v-for="key in CATEGORY_ORDER"
                        v-show="confirmSummary.categories[key].count > 0"
                        :key="key"
                        class="flex justify-between tabular-nums"
                    >
                        <span>{{ confirmSummary.categories[key].label }}</span>
                        <span>
                            {{ confirmSummary.categories[key].count }}
                            <template
                                v-if="
                                    confirmSummary.categories[key]
                                        .estimatedSeconds !== null
                                "
                            >
                                ·
                                {{
                                    formatEstimate(
                                        confirmSummary.categories[key]
                                            .estimatedSeconds,
                                    )
                                }}
                            </template>
                        </span>
                    </li>
                </ul>

                <p
                    class="text-xs text-muted-foreground"
                    data-test="convert-recycle-note"
                >
                    <template v-if="recycleBinEnabled">
                        Originals will be moved to
                        <code class="font-mono">.cidarr-recycle</code>
                        (restorable in Activity → History).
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
            </div>
        </ConfirmDialog>
    </div>
</template>
