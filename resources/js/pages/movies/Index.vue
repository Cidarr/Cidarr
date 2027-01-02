<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowUpWideShort,
    faArrowsRotate,
    faCheckDouble,
    faChevronDown,
    faChevronUp,
    faEye,
    faFilm,
    faFilter,
    faMagnifyingGlass,
    faSliders,
    faSort,
    faSquareCheck,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, onMounted, ref, watch } from 'vue';
import MovieController from '@/actions/App/Http/Controllers/Library/MovieController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MassEditFooter, {
    type BulkAction,
    type ProfileOption,
} from '@/components/library/MassEditFooter.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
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
import {
    formatChannelLayout,
    formatCodec,
    formatResolution,
} from '@/lib/formatMedia';
import { index as moviesIndex, show as movieShow } from '@/routes/movies';
import { index as arrIndex } from '@/routes/settings/arr';
import { edit as mediaManagementEdit } from '@/routes/settings/media-management';

type MovieRow = {
    id: number;
    title: string;
    year: number | null;
    studio: string | null;
    posterUrl: string | null;
    managed: boolean;
    profileId: number | null;
    effectiveProfileName: string;
    profileSource: 'manual' | 'tag' | 'default';
    matchedTag: string | null;
    addedAt: string | null;
    connectionName: string | null;
    hasFile: boolean;
    quality: string | null;
    size: number | null;
    status: string;
    statusLabel: string;
    activeConversionStatus: string | null;
    failedCheckCount: number;
    failedReasons: string[];
    videoSummary: string | null;
    audioSummary: string | null;
    video?: {
        codec: string | null;
        width: number | null;
        height: number | null;
    } | null;
    audio?: {
        codec: string | null;
        channels: number | null;
        channelLayout: string | null;
    } | null;
};

type PaginatedMovies = {
    data: MovieRow[];
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
    prevPageUrl: string | null;
    nextPageUrl: string | null;
};

type LibrarySummary = {
    total: number;
    matchesProfile: number;
    needsWork: number;
    unmanaged: number;
    pending: number;
    managed: number;
    converting: number;
    issues: number;
    totalSize: number;
};

type ColumnKey =
    | 'year'
    | 'studio'
    | 'profile'
    | 'quality'
    | 'media'
    | 'size'
    | 'status'
    | 'added'
    | 'instance';

const ALL_COLUMNS: Array<{ key: ColumnKey; label: string }> = [
    { key: 'year', label: 'Year' },
    { key: 'studio', label: 'Studio' },
    { key: 'profile', label: 'Profile' },
    { key: 'quality', label: 'Quality' },
    { key: 'media', label: 'Video / Audio' },
    { key: 'size', label: 'Size' },
    { key: 'status', label: 'Status' },
    { key: 'added', label: 'Added' },
    { key: 'instance', label: 'Radarr' },
];

const DEFAULT_COLUMNS: ColumnKey[] = [
    'year',
    'studio',
    'quality',
    'media',
    'size',
    'status',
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
] as const;

const SORTS = [
    { value: 'title', label: 'Title' },
    { value: 'year', label: 'Year' },
    { value: 'size', label: 'Size' },
    { value: 'status', label: 'Status' },
    { value: 'added', label: 'Added' },
] as const;

const props = defineProps<{
    search: string;
    filter: string;
    sort: string;
    direction: 'asc' | 'desc';
    pageSize: number;
    hasRadarrConnection: boolean;
    multipleConnections: boolean;
    profiles: ProfileOption[];
    summary: LibrarySummary;
    movies: PaginatedMovies;
}>();

const VIEW_STORAGE_KEY = 'cidarr:movies:view';
const LEGACY_VIEW_STORAGE_KEY = 'cidarr.movies.view';
const COLUMNS_STORAGE_KEY = 'cidarr:movies:columns';
const LEGACY_COLUMNS_STORAGE_KEY = 'cidarr.movies.columns';

useNavigationHistory();

const page = usePage<{
    recycleBinEnabled?: boolean;
    librarySync?: { syncing: string[] } | null;
}>();
const recycleBinEnabled = computed(() => Boolean(page.props.recycleBinEnabled));
const isLibrarySyncing = computed(
    () => (page.props.librarySync?.syncing.length ?? 0) > 0,
);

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

const viewMode = ref<'table' | 'posters'>('table');
const visibleColumns = ref<ColumnKey[]>(defaultVisibleColumns());
const searchInput = ref(props.search);
const lastRequestedSearch = ref(props.search);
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
    'movies',
    25,
    () => props.pageSize,
    (query) => moviesIndex.url({ query }),
    () => ({
        search: props.search || null,
        filter: props.filter !== 'all' ? props.filter : null,
        sort: props.sort !== 'title' ? props.sort : null,
        direction: props.direction !== 'asc' ? props.direction : null,
    }),
);

onMounted(() => {
    try {
        const savedView =
            window.localStorage.getItem(VIEW_STORAGE_KEY) ??
            window.localStorage.getItem(LEGACY_VIEW_STORAGE_KEY);

        if (savedView === 'table' || savedView === 'posters') {
            viewMode.value = savedView;
        }

        const savedColumns =
            window.localStorage.getItem(COLUMNS_STORAGE_KEY) ??
            window.localStorage.getItem(LEGACY_COLUMNS_STORAGE_KEY);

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

const selectedMovies = computed(() => {
    const idSet = new Set(selectedIds.value);

    return props.movies.data.filter((movie) => idSet.has(movie.id));
});

const selectedQueueableCount = computed(
    () =>
        selectedMovies.value.filter(
            (movie) =>
                movie.managed &&
                movie.status === 'needs_work' &&
                movie.activeConversionStatus === null,
        ).length,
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
        moviesIndex.url({ query: buildQuery(overrides) }),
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
            moviesIndex.url({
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
        MovieController.sync.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isSyncing.value = false;
            },
        },
    );
}

function toggleManaged(movie: MovieRow): void {
    if (togglingIds.value.includes(movie.id)) {
        return;
    }

    togglingIds.value = [...togglingIds.value, movie.id];

    router.patch(
        MovieController.toggleManaged.url(movie.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                togglingIds.value = togglingIds.value.filter(
                    (id) => id !== movie.id,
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

function formatMediaSummary(movie: MovieRow): string {
    const parts: string[] = [];

    if (movie.video) {
        const videoParts = [
            movie.video.codec ? formatCodec(movie.video.codec) : null,
            formatResolution(movie.video.width, movie.video.height),
        ].filter(Boolean);

        if (videoParts.length > 0) {
            parts.push(videoParts.join(' '));
        }
    } else if (movie.videoSummary) {
        parts.push(movie.videoSummary);
    }

    if (movie.audio) {
        const audioParts = [
            movie.audio.codec ? formatCodec(movie.audio.codec) : null,
            movie.audio.channelLayout || movie.audio.channels
                ? formatChannelLayout(
                      movie.audio.channelLayout,
                      movie.audio.channels,
                  )
                : null,
        ].filter((part) => part && part !== '—');

        if (audioParts.length > 0) {
            parts.push(audioParts.join(' '));
        }
    } else if (movie.audioSummary) {
        parts.push(movie.audioSummary);
    }

    return parts.length > 0 ? parts.join(' · ') : '—';
}

function posterBarClass(movie: MovieRow): string {
    if (movie.activeConversionStatus) {
        return 'bg-info';
    }

    if (!movie.managed) {
        return 'bg-muted-foreground/40';
    }

    if (movie.status === 'matches_profile') {
        return 'bg-success';
    }

    if (movie.status === 'needs_work') {
        return 'bg-warning';
    }

    if (movie.status === 'pending') {
        return 'bg-info/60';
    }

    if (movie.status === 'missing' || movie.status === 'error') {
        return 'bg-destructive';
    }

    return 'bg-muted-foreground/40';
}

watch(
    () => props.movies.data,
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
        props.movies.data.length > 0 &&
        props.movies.data.every((movie) =>
            selectedIds.value.includes(movie.id),
        ),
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
        : props.movies.data.map((movie) => movie.id);
    lastSelectedIndex.value = null;
}

function toggleSelectionAt(index: number, shiftKey = false): void {
    const row = props.movies.data[index];

    if (!row) {
        return;
    }

    const currentlySelected = selectedIds.value.includes(row.id);

    if (shiftKey && lastSelectedIndex.value !== null) {
        const start = Math.min(lastSelectedIndex.value, index);
        const end = Math.max(lastSelectedIndex.value, index);
        const rangeIds = props.movies.data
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
        MovieController.bulk.url(),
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
        MovieController.bulk.url(),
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
        <Head title="Movies" />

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
                        !hasRadarrConnection ||
                        (isLibrarySyncing && summary.total === 0)
                    "
                    data-test="sync-movies"
                    @click="triggerSync"
                />

                <PageToolbarSeparator />
            </div>

            <PageToolbarButton
                :label="isSelectMode ? 'Done' : 'Select Movies'"
                :icon="isSelectMode ? faXmark : faSquareCheck"
                :is-active="isSelectMode"
                :aria-pressed="isSelectMode"
                :is-disabled="movies.data.length === 0 && !isSelectMode"
                data-test="movies-select-mode"
                @click="toggleSelectMode"
            />

            <PageToolbarButton
                v-if="isSelectMode"
                :label="allVisibleSelected ? 'Unselect All' : 'Select All'"
                :icon="faCheckDouble"
                :aria-pressed="allVisibleSelected"
                data-test="movies-select-all"
                @click="toggleSelectAll"
            />

            <template #right>
                <div class="hidden items-stretch lg:flex">
                    <PageToolbarButton
                        label="Options"
                        :icon="faSliders"
                        data-test="movies-options"
                        @click="isOptionsOpen = true"
                    />

                    <PageToolbarSeparator />

                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <PageToolbarButton
                                label="View"
                                :icon="faEye"
                                data-test="movies-view-menu"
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
                            data-test="movies-sort-menu"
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
                            data-test="movies-filter-menu"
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
                v-if="!hasRadarrConnection && summary.total === 0"
                :icon="faFilm"
                title="No Radarr connected yet"
                description="Connect Radarr in Settings to sync your movies, inspect which files already match their profile, and convert the ones that need work."
                data-test="movies-no-radarr"
            >
                <template #actions>
                    <Button as-child>
                        <Link :href="arrIndex.url('radarr')">
                            Connect Radarr
                        </Link>
                    </Button>
                </template>
            </EmptyState>

            <template v-else>
                <div
                    v-if="summary.total > 0 || hasActiveFilters"
                    class="mb-4 flex flex-wrap items-center justify-between gap-3"
                    data-test="movies-subbar"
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
                                placeholder="Filter movies…"
                                aria-label="Filter movies"
                                class="h-8 w-full rounded-[4px] border border-input bg-card pr-8 pl-8 text-xs text-foreground placeholder:text-muted-foreground focus:border-ring focus:outline-none focus-visible:ring-2 focus-visible:ring-ring/30"
                                data-test="movies-search"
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
                    v-if="movies.data.length === 0"
                    :icon="
                        hasActiveFilters
                            ? faFilter
                            : isLibrarySyncing
                              ? faArrowsRotate
                              : faFilm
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
                            ? 'No movies match the current filter'
                            : isLibrarySyncing
                              ? 'Syncing your library…'
                              : 'No movies synced yet'
                    "
                    :description="
                        hasActiveFilters
                            ? 'Try clearing or adjusting your search or filter criteria.'
                            : isLibrarySyncing
                              ? 'Cidarr is fetching your movies from Radarr and inspecting playback compatibility. They will appear here automatically.'
                              : 'Sync your Radarr library to inspect movies and see which files need conversion.'
                    "
                    data-test="movies-empty"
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
                            v-else-if="hasRadarrConnection"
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
                        data-test="movies-table"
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
                                            aria-label="Select all movies"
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
                                        v-if="hasColumn('studio')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Studio
                                    </th>
                                    <th
                                        v-if="hasColumn('profile')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Profile
                                    </th>
                                    <th
                                        v-if="hasColumn('quality')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Quality
                                    </th>
                                    <th
                                        v-if="hasColumn('media')"
                                        class="px-3 py-2.5 font-medium"
                                    >
                                        Video / Audio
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
                                        v-if="hasColumn('status')"
                                        class="w-40 px-3 py-2.5 font-medium"
                                        :aria-sort="ariaSort('status')"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            @click="selectSort('status')"
                                        >
                                            Status
                                            <FontAwesomeIcon
                                                :icon="sortIcon('status')"
                                                class="text-[10px]"
                                                :class="
                                                    sort === 'status'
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
                                        Radarr
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(movie, index) in movies.data"
                                    :key="movie.id"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    :class="[
                                        isSelectMode &&
                                        selectedIds.includes(movie.id)
                                            ? 'bg-accent/40'
                                            : '',
                                        !movie.managed ? 'opacity-65' : '',
                                    ]"
                                    data-test="movie-row"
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
                                                selectedIds.includes(movie.id)
                                            "
                                            :aria-label="`Select ${movie.title}`"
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
                                            :managed="movie.managed"
                                            :loading="
                                                togglingIds.includes(movie.id)
                                            "
                                            entity-label="movie"
                                            @toggle="toggleManaged(movie)"
                                        />
                                    </td>
                                    <td class="px-3 py-2 font-medium">
                                        <Link
                                            :href="movieShow.url(movie.id)"
                                            class="text-link hover:text-link-hover hover:underline"
                                        >
                                            {{ movie.title }}
                                        </Link>
                                    </td>
                                    <td
                                        v-if="hasColumn('year')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ movie.year ?? '—' }}
                                    </td>
                                    <td
                                        v-if="hasColumn('studio')"
                                        class="px-3 py-2 text-muted-foreground"
                                    >
                                        {{ movie.studio ?? '—' }}
                                    </td>
                                    <td
                                        v-if="hasColumn('profile')"
                                        class="px-3 py-2 whitespace-nowrap"
                                    >
                                        <Badge
                                            variant="outline"
                                            :title="
                                                movie.profileSource === 'tag' &&
                                                movie.matchedTag
                                                    ? `Matched via Radarr tag #${movie.matchedTag}`
                                                    : movie.profileSource ===
                                                        'manual'
                                                      ? 'Manually assigned in Cidarr'
                                                      : 'Default profile'
                                            "
                                            :class="
                                                movie.profileSource ===
                                                'default'
                                                    ? 'text-muted-foreground'
                                                    : 'border-primary/40 text-foreground'
                                            "
                                        >
                                            {{ movie.effectiveProfileName }}
                                        </Badge>
                                    </td>
                                    <td
                                        v-if="hasColumn('quality')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ movie.quality ?? '—' }}
                                    </td>
                                    <td
                                        v-if="hasColumn('media')"
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ formatMediaSummary(movie) }}
                                    </td>
                                    <td
                                        v-if="hasColumn('size')"
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ formatBytes(movie.size) }}
                                    </td>
                                    <td
                                        v-if="hasColumn('status')"
                                        class="px-3 py-2 whitespace-nowrap"
                                    >
                                        <Badge
                                            v-if="
                                                !movie.managed &&
                                                !movie.activeConversionStatus
                                            "
                                            variant="outline"
                                            class="border-border text-muted-foreground"
                                        >
                                            Unmanaged
                                        </Badge>
                                        <MediaStatusBadge
                                            v-else
                                            :status="movie.status"
                                            :active-conversion-status="
                                                movie.activeConversionStatus
                                            "
                                            :failed-check-count="
                                                movie.failedCheckCount
                                            "
                                            :href="movieShow.url(movie.id)"
                                            :tooltip="
                                                movie.failedReasons.length > 0
                                                    ? movie.failedReasons.join(
                                                          '\n',
                                                      )
                                                    : undefined
                                            "
                                        />
                                    </td>
                                    <td
                                        v-if="hasColumn('added')"
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                        :title="formatDateTime(movie.addedAt)"
                                    >
                                        {{ formatDateCell(movie.addedAt) }}
                                    </td>
                                    <td
                                        v-if="hasColumn('instance')"
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ movie.connectionName ?? '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-else
                        class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 xl:grid-cols-7"
                        data-test="movies-posters"
                    >
                        <div
                            v-for="(movie, index) in movies.data"
                            :key="movie.id"
                            class="group relative flex flex-col overflow-hidden rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                            :class="[
                                isSelectMode ? 'cursor-pointer' : '',
                                isSelectMode && selectedIds.includes(movie.id)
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
                                        v-if="movie.posterUrl"
                                        :src="movie.posterUrl"
                                        :alt="movie.title"
                                        loading="lazy"
                                        class="h-full w-full object-cover"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/40"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faFilm"
                                            class="text-4xl"
                                        />
                                    </div>
                                </div>

                                <div
                                    class="absolute top-1.5 left-1.5 z-10 rounded bg-black/65"
                                >
                                    <ManagedToggleButton
                                        :managed="movie.managed"
                                        :loading="
                                            togglingIds.includes(movie.id)
                                        "
                                        entity-label="movie"
                                        :on-dark="true"
                                        @toggle="toggleManaged(movie)"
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
                                            selectedIds.includes(movie.id)
                                        "
                                        :aria-label="`Select ${movie.title}`"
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
                                class="h-1.5 w-full"
                                :class="posterBarClass(movie)"
                                :title="
                                    movie.managed
                                        ? movie.statusLabel
                                        : 'Unmanaged'
                                "
                            />

                            <div class="flex flex-col gap-0.5 p-2 text-center">
                                <span
                                    v-if="isSelectMode"
                                    class="truncate text-xs font-medium text-foreground"
                                    :title="movie.title"
                                >
                                    {{ movie.title }}
                                </span>
                                <Link
                                    v-else
                                    :href="movieShow.url(movie.id)"
                                    class="truncate text-xs font-medium text-foreground after:absolute after:inset-0 after:rounded-[4px] hover:text-link focus-visible:underline focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                    :title="movie.title"
                                >
                                    {{ movie.title }}
                                </Link>
                                <span
                                    class="text-[11px] text-muted-foreground tabular-nums"
                                >
                                    {{ movie.year ?? '—' }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <PaginationBar
                        class="mt-4"
                        :current-page="movies.currentPage"
                        :last-page="movies.lastPage"
                        :total="movies.total"
                        :from="movies.from"
                        :to="movies.to"
                        item-label="movies"
                        @page="
                            (page) =>
                                visitWith({ page: page <= 1 ? null : page })
                        "
                    />

                    <div
                        class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-[4px] bg-card px-4 py-3 text-xs text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                        data-test="movies-footer"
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
                            <span>Movies: {{ summary.total }}</span>
                            <span
                                title="Managed is Cidarr-only and never changes whether a movie is monitored in Radarr."
                            >
                                Managed: {{ summary.managed }}
                                <span class="text-muted-foreground/75"
                                    >(Cidarr-only)</span
                                >
                            </span>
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
            singular-label="movie"
            plural-label="movies"
            :busy-action="busyBulkAction"
            :profiles="profiles"
            @action="handleBulkAction"
            @assign-profile="assignBulkProfile"
            @clear="clearSelection"
            @done="toggleSelectMode"
        />

        <ConfirmDialog
            v-model:open="isConfirmBulkConvertOpen"
            title="Convert selected movies needing work?"
            :description="
                selectedQueueableCount > 0
                    ? `This will queue ${selectedQueueableCount} managed ${selectedQueueableCount === 1 ? 'movie' : 'movies'} that need work from your ${selectedIds.length} selected ${selectedIds.length === 1 ? 'movie' : 'movies'}.`
                    : `None of the ${selectedIds.length} selected ${selectedIds.length === 1 ? 'movie is' : 'movies are'} managed and needing work.`
            "
            :confirm-label="
                selectedQueueableCount > 0
                    ? `Queue ${selectedQueueableCount} ${selectedQueueableCount === 1 ? 'movie' : 'movies'}`
                    : 'Queue'
            "
            :confirm-disabled="selectedQueueableCount === 0"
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
            page-size-help-text="Number of movies to show on each page."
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
