<script setup lang="ts">
import {
    faArrowDownShortWide,
    faArrowUpWideShort,
    faBoxOpen,
    faCircleCheck,
    faClipboardList,
    faFilm,
    faFilter,
    faForwardFast,
    faMagnifyingGlass,
    faPlay,
    faSort,
    faTags,
    faTv,
    faVideo,
    faVolumeHigh,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import NeedsWorkController from '@/actions/App/Http/Controllers/Library/NeedsWorkController';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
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
    dryRun: DryRunSummary;
    items: PaginatedItems;
}>();

const CATEGORY_ORDER: WorkCategoryKey[] = [
    'metadata',
    'remux',
    'audio',
    'video',
];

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

const searchInput = ref(props.search);
const selectedIds = ref<number[]>([]);
const isConvertingSelected = ref(false);
const isConvertingAll = ref(false);
const isConfirmAllOpen = ref(false);
const isDryRunOpen = ref(false);
const busyIds = ref<number[]>([]);

const { buildQuery } = useTablePageSize(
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

const activeFilterLabel = computed(() => {
    if (props.work !== 'all') {
        return (
            WORK_FILTERS.find((item) => item.value === props.work)?.label ??
            'Filter'
        );
    }

    if (props.type !== 'all') {
        return (
            TYPE_FILTERS.find((item) => item.value === props.type)?.label ??
            'Filter'
        );
    }

    return 'Filter';
});

function visitWith(overrides: Record<string, string | number | null>): void {
    router.get(
        wantedIndex.url({ query: buildQuery(overrides) }),
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function submitSearch(): void {
    visitWith({ search: searchInput.value.trim() || null, page: null });
}

function selectType(value: string): void {
    visitWith({ type: value === 'all' ? null : value, page: null });
}

function selectWork(value: string): void {
    visitWith({ work: value === 'all' ? null : value, page: null });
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

function convertSelected(): void {
    if (selectedIds.value.length === 0 || isConvertingSelected.value) {
        return;
    }

    isConvertingSelected.value = true;

    router.post(
        NeedsWorkController.convert.url(),
        { ids: selectedIds.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                selectedIds.value = [];
            },
            onFinish: () => {
                isConvertingSelected.value = false;
            },
        },
    );
}

function confirmConvertAll(): void {
    if (isConvertingAll.value) {
        return;
    }

    isConvertingAll.value = true;

    router.post(
        NeedsWorkController.convert.url(),
        { all: true },
        {
            preserveScroll: true,
            onFinish: () => {
                isConvertingAll.value = false;
                isConfirmAllOpen.value = false;
            },
        },
    );
}

function convertSingle(row: WantedRow): void {
    if (busyIds.value.includes(row.id)) {
        return;
    }

    busyIds.value = [...busyIds.value, row.id];

    router.post(
        NeedsWorkController.convert.url(),
        { ids: [row.id] },
        {
            preserveScroll: true,
            onFinish: () => {
                busyIds.value = busyIds.value.filter((id) => id !== row.id);
            },
        },
    );
}

function unmanageRow(row: WantedRow): void {
    if (busyIds.value.includes(row.id)) {
        return;
    }

    busyIds.value = [...busyIds.value, row.id];

    router.patch(
        NeedsWorkController.unmanage.url(row.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busyIds.value = busyIds.value.filter((id) => id !== row.id);
            },
        },
    );
}

function workBadgeClass(workType: WorkCategoryKey): string {
    switch (workType) {
        case 'metadata':
            return 'border-success/50 text-success';
        case 'remux':
            return 'border-info/50 text-info';
        case 'audio':
            return 'border-warning/60 text-warning';
        case 'video':
            return 'border-destructive/50 text-destructive';
    }
}

function workCardAccent(workType: WorkCategoryKey): string {
    switch (workType) {
        case 'metadata':
            return 'border-l-success';
        case 'remux':
            return 'border-l-info';
        case 'audio':
            return 'border-l-warning';
        case 'video':
            return 'border-l-destructive';
    }
}

function workIconColor(workType: WorkCategoryKey): string {
    switch (workType) {
        case 'metadata':
            return 'text-success';
        case 'remux':
            return 'text-info';
        case 'audio':
            return 'text-warning';
        case 'video':
            return 'text-destructive';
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

        <PageToolbar>
            <PageToolbarButton
                label="Convert Selected"
                :icon="faPlay"
                :is-spinning="isConvertingSelected"
                :is-disabled="selectedIds.length === 0"
                data-test="wanted-convert-selected"
                @click="convertSelected"
            />

            <PageToolbarButton
                label="Convert All"
                :icon="faForwardFast"
                :is-spinning="isConvertingAll"
                :is-disabled="dryRun.totalFiles === 0"
                data-test="wanted-convert-all"
                @click="isConfirmAllOpen = true"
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
                        placeholder="Filter titles…"
                        aria-label="Filter titles"
                        class="h-8 w-44 rounded border border-white/15 bg-black/20 pr-2.5 pl-7 text-xs text-toolbar-foreground placeholder:text-toolbar-foreground/60 focus:border-brand focus:outline-none sm:w-56"
                        data-test="wanted-search"
                    />
                </div>
            </form>

            <template #right>
                <PageToolbarButton
                    label="Dry-Run"
                    title="Preview what Cidarr would do across the entire library"
                    :icon="faClipboardList"
                    data-test="wanted-dry-run"
                    @click="isDryRunOpen = true"
                />

                <PageToolbarSeparator />

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            label="Sort"
                            :icon="faSort"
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
                        <DropdownMenuLabel>Change Type</DropdownMenuLabel>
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
        </PageToolbar>

        <PageContentBody>
            <div
                v-if="dryRun.totalFiles === 0"
                class="rounded-[4px] bg-card p-10 text-center shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                data-test="wanted-empty-all"
            >
                <FontAwesomeIcon
                    :icon="faCircleCheck"
                    class="mb-3 text-3xl text-success"
                />
                <h2 class="text-lg font-medium">Everything plays everywhere</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    All analysed files in your managed library already
                    direct-play without conversion.
                </p>
            </div>

            <template v-else>
                <div
                    class="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-5"
                    data-test="wanted-dry-run-strip"
                >
                    <button
                        v-for="key in CATEGORY_ORDER"
                        :key="key"
                        type="button"
                        class="flex cursor-pointer flex-col justify-between gap-2 rounded-[4px] border border-l-[3px] border-border/30 bg-card px-4 py-3 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.08)] transition-all hover:bg-accent/60"
                        :class="[
                            workCardAccent(key),
                            work === key
                                ? 'bg-accent/60 ring-1 ring-brand'
                                : '',
                            dryRun.categories[key].count === 0 && work !== key
                                ? 'opacity-55 hover:opacity-85'
                                : '',
                        ]"
                        @click="toggleCategoryFilter(key)"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span
                                class="text-[11px] font-medium tracking-wide text-muted-foreground uppercase"
                            >
                                {{ dryRun.categories[key].label }}
                            </span>
                            <FontAwesomeIcon
                                :icon="workIcon(key)"
                                class="text-xs"
                                :class="workIconColor(key)"
                            />
                        </div>
                        <div class="flex items-baseline justify-between gap-2">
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
                        class="flex cursor-pointer flex-col justify-between gap-2 rounded-[4px] border border-l-[3px] border-border/30 border-l-brand bg-card px-4 py-3 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.08)] transition-all hover:bg-accent/60"
                        @click="isDryRunOpen = true"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span
                                class="text-[11px] font-medium tracking-wide text-muted-foreground uppercase"
                            >
                                Total
                            </span>
                            <FontAwesomeIcon
                                :icon="faClipboardList"
                                class="text-xs text-brand"
                            />
                        </div>
                        <div class="flex items-baseline justify-between gap-2">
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
                    v-if="dryRun.estimatedSeconds === null"
                    class="mb-4 text-xs text-muted-foreground"
                >
                    Time estimates will appear automatically once you've
                    converted a few files on this machine.
                </p>

                <div
                    v-if="items.data.length === 0"
                    class="rounded-[4px] bg-card p-8 text-center text-sm text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    data-test="wanted-empty-filtered"
                >
                    No files match the current filter.
                </div>

                <div
                    v-else
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="w-10 px-3 py-2.5 text-center">
                                    <Checkbox
                                        :model-value="allVisibleSelected"
                                        :disabled="selectableIds.length === 0"
                                        aria-label="Select all"
                                        @update:model-value="
                                            (val) =>
                                                toggleSelectAll(val === true)
                                        "
                                    />
                                </th>
                                <th class="px-3 py-2.5 font-medium">Title</th>
                                <th class="w-40 px-3 py-2.5 font-medium">
                                    Change
                                </th>
                                <th class="px-3 py-2.5 font-medium">
                                    Why it needs work
                                </th>
                                <th class="w-24 px-3 py-2.5 font-medium">
                                    Size
                                </th>
                                <th class="w-24 px-3 py-2.5 font-medium">
                                    Est. Time
                                </th>
                                <th class="w-24 px-3 py-2.5 text-right" />
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in items.data"
                                :key="row.id"
                                class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                data-test="wanted-row"
                            >
                                <td class="px-3 py-2.5 text-center">
                                    <Checkbox
                                        :model-value="
                                            selectedIds.includes(row.id)
                                        "
                                        :disabled="
                                            row.activeConversionStatus !== null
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
                                <td class="px-3 py-2.5">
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
                                            <span v-else class="font-medium">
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
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <MediaStatusBadge
                                        v-if="row.activeConversionStatus"
                                        status="needs_work"
                                        :active-conversion-status="
                                            row.activeConversionStatus
                                        "
                                    />
                                    <Badge
                                        v-else
                                        variant="outline"
                                        :class="workBadgeClass(row.workType)"
                                    >
                                        {{ row.workLabel }}
                                    </Badge>
                                </td>
                                <td
                                    class="max-w-md px-3 py-2.5 text-xs text-muted-foreground"
                                >
                                    <div
                                        v-if="row.reasons.length > 0"
                                        class="space-y-0.5"
                                    >
                                        <div
                                            v-for="(
                                                reason, idx
                                            ) in row.reasons.slice(0, 2)"
                                            :key="idx"
                                            class="truncate"
                                            :title="reason"
                                        >
                                            {{ reason }}
                                        </div>
                                        <div
                                            v-if="row.reasons.length > 2"
                                            class="text-[11px] opacity-75"
                                        >
                                            +{{ row.reasons.length - 2 }} more
                                        </div>
                                    </div>
                                    <span v-else>—</span>
                                </td>
                                <td
                                    class="px-3 py-2.5 whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{ formatBytes(row.size) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{ formatEstimate(row.estimatedSeconds) }}
                                </td>
                                <td
                                    class="px-3 py-2.5 text-right whitespace-nowrap"
                                >
                                    <div
                                        class="inline-flex items-center gap-1.5"
                                    >
                                        <button
                                            type="button"
                                            class="inline-flex h-6 w-6 items-center justify-center rounded text-muted-foreground hover:text-primary disabled:opacity-35"
                                            :disabled="
                                                row.activeConversionStatus !==
                                                    null ||
                                                busyIds.includes(row.id)
                                            "
                                            title="Convert now"
                                            aria-label="Convert now"
                                            :data-test="`wanted-convert-${row.id}`"
                                            @click="convertSingle(row)"
                                        >
                                            <FontAwesomeIcon
                                                :icon="faPlay"
                                                class="text-xs"
                                            />
                                        </button>
                                        <ManagedToggleButton
                                            :managed="true"
                                            :loading="busyIds.includes(row.id)"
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

                <div
                    v-if="items.lastPage > 1"
                    class="mt-4 flex items-center justify-between text-xs text-muted-foreground"
                >
                    <span>
                        Showing {{ items.from ?? 0 }}–{{ items.to ?? 0 }} of
                        {{ items.total }}
                    </span>
                    <div class="flex gap-2">
                        <Button
                            v-if="items.prevPageUrl"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link :href="items.prevPageUrl">Previous</Link>
                        </Button>
                        <Button
                            v-if="items.nextPageUrl"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link :href="items.nextPageUrl">Next</Link>
                        </Button>
                    </div>
                </div>
            </template>
        </PageContentBody>

        <Dialog v-model:open="isDryRunOpen">
            <DialogContent class="sm:max-w-xl" data-test="dry-run-modal">
                <DialogHeader>
                    <DialogTitle>Library Dry-Run Report</DialogTitle>
                    <DialogDescription>
                        What Cidarr would do across your entire managed library,
                        without changing any files.
                    </DialogDescription>
                </DialogHeader>

                <div class="space-y-3">
                    <div
                        v-for="key in CATEGORY_ORDER"
                        :key="key"
                        class="flex items-start justify-between gap-4 rounded border border-border/60 p-3"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex items-center gap-2">
                                <Badge
                                    variant="outline"
                                    :class="workBadgeClass(key)"
                                >
                                    {{ dryRun.categories[key].label }}
                                </Badge>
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
                            Total ({{ dryRun.totalFiles }} files ·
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

        <Dialog v-model:open="isConfirmAllOpen">
            <DialogContent class="sm:max-w-md" data-test="confirm-convert-all">
                <DialogHeader>
                    <DialogTitle>Convert all files needing work?</DialogTitle>
                    <DialogDescription>
                        This will queue {{ dryRun.totalFiles }} managed
                        {{ dryRun.totalFiles === 1 ? 'file' : 'files' }}
                        ({{ formatBytes(dryRun.totalSize)
                        }}{{
                            dryRun.estimatedSeconds !== null
                                ? `, estimated ${formatEstimate(dryRun.estimatedSeconds)}`
                                : ''
                        }}) for conversion.
                    </DialogDescription>
                </DialogHeader>

                <ul class="space-y-1 text-sm text-muted-foreground">
                    <li
                        v-for="key in CATEGORY_ORDER"
                        v-show="dryRun.categories[key].count > 0"
                        :key="key"
                        class="flex justify-between tabular-nums"
                    >
                        <span>{{ dryRun.categories[key].label }}</span>
                        <span>
                            {{ dryRun.categories[key].count }}
                            <template
                                v-if="
                                    dryRun.categories[key].estimatedSeconds !==
                                    null
                                "
                            >
                                ·
                                {{
                                    formatEstimate(
                                        dryRun.categories[key].estimatedSeconds,
                                    )
                                }}
                            </template>
                        </span>
                    </li>
                </ul>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="isConfirmAllOpen = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        :disabled="isConvertingAll"
                        data-test="confirm-convert-all-submit"
                        @click="confirmConvertAll"
                    >
                        Queue {{ dryRun.totalFiles }}
                        {{ dryRun.totalFiles === 1 ? 'file' : 'files' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
