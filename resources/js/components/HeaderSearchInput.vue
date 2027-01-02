<script setup lang="ts">
import {
    faCircleCheck,
    faCircleExclamation,
    faClock,
    faFilm,
    faMagnifyingGlass,
    faSpinner,
    faTriangleExclamation,
    faTv,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { router } from '@inertiajs/vue3';
import { onClickOutside, useEventListener, useMediaQuery } from '@vueuse/core';
import { computed, nextTick, onUnmounted, ref, useId, watch } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { search as librarySearch } from '@/routes/library';

type MovieSearchItem = {
    id: number;
    title: string;
    year: number | null;
    posterUrl: string | null;
    managed: boolean;
    status: string;
    url: string;
};

type SeriesSearchItem = {
    id: number;
    title: string;
    year: number | null;
    posterUrl: string | null;
    managed: boolean;
    status: string;
    needsWorkCount: number;
    url: string;
};

type SearchResponse = {
    movies: MovieSearchItem[];
    series: SeriesSearchItem[];
};

type SearchResultEntry =
    | {
          type: 'movie';
          key: string;
          flatIndex: number;
          item: MovieSearchItem;
      }
    | {
          type: 'series';
          key: string;
          flatIndex: number;
          item: SeriesSearchItem;
      };

const DEBOUNCE_MS = 180;

const containerRef = ref<HTMLElement | null>(null);
const desktopInputRef = ref<HTMLInputElement | null>(null);
const mobileInputRef = ref<HTMLInputElement | null>(null);

const query = ref('');
const results = ref<SearchResponse>({ movies: [], series: [] });
const isLoading = ref(false);
const hasSearched = ref(false);
const errorMessage = ref<string | null>(null);
const activeIndex = ref(-1);
const isDesktopFocused = ref(false);
const isDesktopOpen = ref(false);
const isMobileOpen = ref(false);
const brokenPosters = ref(new Set<string>());

const isDesktop = useMediaQuery('(min-width: 768px)');
const baseId = useId();
const desktopListboxId = `${baseId}-desktop-listbox`;
const mobileListboxId = `${baseId}-mobile-listbox`;

let debounceTimer: ReturnType<typeof setTimeout> | null = null;
let abortController: AbortController | null = null;
let requestSeq = 0;

const trimmedQuery = computed(() => query.value.trim());

const movieEntries = computed<Extract<SearchResultEntry, { type: 'movie' }>[]>(
    () =>
        results.value.movies.map((item, index) => ({
            type: 'movie',
            key: `movie-${item.id}`,
            flatIndex: index,
            item,
        })),
);

const seriesEntries = computed<
    Extract<SearchResultEntry, { type: 'series' }>[]
>(() => {
    const offset = results.value.movies.length;

    return results.value.series.map((item, index) => ({
        type: 'series',
        key: `series-${item.id}`,
        flatIndex: offset + index,
        item,
    }));
});

const flatEntries = computed<SearchResultEntry[]>(() => [
    ...movieEntries.value,
    ...seriesEntries.value,
]);

const isDesktopDropdownOpen = computed(
    () => isDesktopOpen.value && trimmedQuery.value.length > 0,
);

const activeDesktopOptionId = computed(() =>
    isDesktopDropdownOpen.value && activeIndex.value >= 0
        ? optionId('desktop', activeIndex.value)
        : undefined,
);

const activeMobileOptionId = computed(() =>
    isMobileOpen.value && activeIndex.value >= 0
        ? optionId('mobile', activeIndex.value)
        : undefined,
);

function optionId(scope: 'desktop' | 'mobile', index: number): string {
    return `${baseId}-${scope}-option-${index}`;
}

function markPosterBroken(key: string): void {
    const next = new Set(brokenPosters.value);
    next.add(key);
    brokenPosters.value = next;
}

function movieStatusMeta(movie: MovieSearchItem): {
    label: string;
    className: string;
    icon: typeof faCircleCheck | null;
} {
    if (!movie.managed) {
        return {
            label: 'Unmanaged',
            className: 'text-muted-foreground',
            icon: null,
        };
    }

    switch (movie.status) {
        case 'matches_profile':
            return {
                label: 'Matches Profile',
                className: 'text-success',
                icon: faCircleCheck,
            };
        case 'needs_work':
            return {
                label: 'Needs Work',
                className: 'text-warning',
                icon: faTriangleExclamation,
            };
        case 'pending':
            return {
                label: 'Pending',
                className: 'text-info',
                icon: faClock,
            };
        case 'missing':
            return {
                label: 'Missing',
                className: 'text-destructive',
                icon: faCircleExclamation,
            };
        case 'error':
            return {
                label: 'Error',
                className: 'text-destructive',
                icon: faCircleExclamation,
            };
        default:
            return {
                label: 'No file',
                className: 'text-muted-foreground',
                icon: null,
            };
    }
}

function seriesStatusMeta(series: SeriesSearchItem): {
    label: string;
    className: string;
    icon: typeof faCircleCheck | null;
} {
    if (!series.managed) {
        return {
            label: 'Unmanaged',
            className: 'text-muted-foreground',
            icon: null,
        };
    }

    if (series.needsWorkCount > 0) {
        return {
            label: `${series.needsWorkCount} needs work`,
            className: 'text-warning',
            icon: faTriangleExclamation,
        };
    }

    switch (series.status) {
        case 'matches_profile':
            return {
                label: 'Matches Profile',
                className: 'text-success',
                icon: faCircleCheck,
            };
        case 'needs_work':
            return {
                label: 'Needs Work',
                className: 'text-warning',
                icon: faTriangleExclamation,
            };
        case 'pending':
            return {
                label: 'Pending',
                className: 'text-info',
                icon: faClock,
            };
        case 'missing':
            return {
                label: 'Missing',
                className: 'text-destructive',
                icon: faCircleExclamation,
            };
        case 'error':
            return {
                label: 'Error',
                className: 'text-destructive',
                icon: faCircleExclamation,
            };
        default:
            return {
                label: 'No files',
                className: 'text-muted-foreground',
                icon: null,
            };
    }
}

function cancelPendingRequest(): void {
    if (debounceTimer !== null) {
        clearTimeout(debounceTimer);
        debounceTimer = null;
    }

    if (abortController !== null) {
        abortController.abort();
        abortController = null;
    }
}

async function performSearch(term: string, seq: number): Promise<void> {
    if (abortController !== null) {
        abortController.abort();
    }

    const controller = new AbortController();
    abortController = controller;

    try {
        const response = await fetch(
            librarySearch.url({ query: { q: term } }),
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: controller.signal,
            },
        );

        if (seq !== requestSeq) {
            return;
        }

        const contentType = response.headers.get('content-type') ?? '';

        if (
            response.status === 401 ||
            response.status === 419 ||
            response.redirected ||
            (response.ok && !contentType.includes('application/json'))
        ) {
            errorMessage.value =
                'Your session may have expired. Reload the page to search.';
            results.value = { movies: [], series: [] };
            activeIndex.value = -1;
            hasSearched.value = true;
            return;
        }

        if (!response.ok) {
            errorMessage.value = 'Could not load search results.';
            results.value = { movies: [], series: [] };
            activeIndex.value = -1;
            hasSearched.value = true;
            return;
        }

        const data = (await response.json()) as Partial<SearchResponse>;

        if (seq !== requestSeq) {
            return;
        }

        const movies = Array.isArray(data.movies) ? data.movies : [];
        const series = Array.isArray(data.series) ? data.series : [];

        results.value = { movies, series };
        errorMessage.value = null;
        hasSearched.value = true;
        activeIndex.value = movies.length + series.length > 0 ? 0 : -1;
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }

        if (seq !== requestSeq) {
            return;
        }

        errorMessage.value = 'Could not load search results.';
        results.value = { movies: [], series: [] };
        activeIndex.value = -1;
        hasSearched.value = true;
    } finally {
        if (seq === requestSeq) {
            isLoading.value = false;
            abortController = null;
        }
    }
}

function resetSearch(): void {
    cancelPendingRequest();
    requestSeq++;
    query.value = '';
    results.value = { movies: [], series: [] };
    isLoading.value = false;
    hasSearched.value = false;
    errorMessage.value = null;
    activeIndex.value = -1;
    isDesktopOpen.value = false;
}

function clearInput(scope: 'desktop' | 'mobile'): void {
    cancelPendingRequest();
    requestSeq++;
    query.value = '';
    results.value = { movies: [], series: [] };
    isLoading.value = false;
    hasSearched.value = false;
    errorMessage.value = null;
    activeIndex.value = -1;
    isDesktopOpen.value = false;

    nextTick(() => {
        if (scope === 'desktop') {
            desktopInputRef.value?.focus();
        } else {
            mobileInputRef.value?.focus();
        }
    });
}

function visitResult(url: string): void {
    isDesktopOpen.value = false;
    isMobileOpen.value = false;
    desktopInputRef.value?.blur();
    resetSearch();
    router.visit(url);
}

function scrollActiveOptionIntoView(scope: 'desktop' | 'mobile'): void {
    if (activeIndex.value < 0) {
        return;
    }

    nextTick(() => {
        document
            .getElementById(optionId(scope, activeIndex.value))
            ?.scrollIntoView({ block: 'nearest' });
    });
}

function handleInputKeydown(
    event: KeyboardEvent,
    scope: 'desktop' | 'mobile',
): void {
    if (event.key === 'ArrowDown') {
        if (flatEntries.value.length === 0) {
            return;
        }

        event.preventDefault();

        if (scope === 'desktop') {
            isDesktopOpen.value = true;
        }

        activeIndex.value = (activeIndex.value + 1) % flatEntries.value.length;
        scrollActiveOptionIntoView(scope);
        return;
    }

    if (event.key === 'ArrowUp') {
        if (flatEntries.value.length === 0) {
            return;
        }

        event.preventDefault();

        if (scope === 'desktop') {
            isDesktopOpen.value = true;
        }

        activeIndex.value =
            activeIndex.value <= 0
                ? flatEntries.value.length - 1
                : activeIndex.value - 1;
        scrollActiveOptionIntoView(scope);
        return;
    }

    if (event.key === 'Enter') {
        if (isLoading.value || flatEntries.value.length === 0) {
            return;
        }

        event.preventDefault();
        const targetIndex = activeIndex.value >= 0 ? activeIndex.value : 0;
        const selected = flatEntries.value[targetIndex];

        if (selected) {
            visitResult(selected.item.url);
        }

        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();

        if (scope === 'desktop') {
            isDesktopOpen.value = false;
            desktopInputRef.value?.blur();
        } else {
            isMobileOpen.value = false;
        }
    }
}

function handleDesktopFocus(): void {
    isDesktopFocused.value = true;

    if (trimmedQuery.value.length > 0) {
        isDesktopOpen.value = true;
    }
}

function handleDesktopBlur(): void {
    isDesktopFocused.value = false;
}

function handleContainerFocusout(event: FocusEvent): void {
    const nextTarget = event.relatedTarget;

    if (
        nextTarget instanceof Node &&
        containerRef.value?.contains(nextTarget)
    ) {
        return;
    }

    isDesktopOpen.value = false;
}

function focusMobileInput(): void {
    nextTick(() => {
        mobileInputRef.value?.focus();
        mobileInputRef.value?.select();
    });
}

function openSearch(): void {
    if (isDesktop.value) {
        nextTick(() => {
            desktopInputRef.value?.focus();
            desktopInputRef.value?.select();

            if (trimmedQuery.value.length > 0) {
                isDesktopOpen.value = true;
            }
        });

        return;
    }

    isMobileOpen.value = true;
}

function isEditableTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    if (target.isContentEditable) {
        return true;
    }

    if (
        target.tagName === 'INPUT' ||
        target.tagName === 'TEXTAREA' ||
        target.tagName === 'SELECT'
    ) {
        return true;
    }

    return target.closest('[contenteditable="true"]') !== null;
}

function isInsideDialog(target: EventTarget | null): boolean {
    if (
        target instanceof HTMLElement &&
        target.closest('[role="dialog"], [role="alertdialog"]') !== null
    ) {
        return true;
    }

    return (
        document.querySelector(
            '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]',
        ) !== null
    );
}

watch(query, (value) => {
    const trimmed = value.trim();
    cancelPendingRequest();
    requestSeq++;

    if (trimmed.length === 0) {
        results.value = { movies: [], series: [] };
        isLoading.value = false;
        hasSearched.value = false;
        errorMessage.value = null;
        activeIndex.value = -1;
        isDesktopOpen.value = false;
        return;
    }

    if (isDesktop.value) {
        isDesktopOpen.value = true;
    }

    isLoading.value = true;
    activeIndex.value = -1;
    errorMessage.value = null;
    const currentSeq = requestSeq;

    debounceTimer = setTimeout(() => {
        debounceTimer = null;
        void performSearch(trimmed, currentSeq);
    }, DEBOUNCE_MS);
});

watch(isDesktop, (desktop) => {
    if (desktop) {
        isMobileOpen.value = false;
    } else {
        isDesktopOpen.value = false;
    }
});

watch(isMobileOpen, (open) => {
    if (open) {
        focusMobileInput();
    }
});

onClickOutside(containerRef, () => {
    isDesktopOpen.value = false;
});

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
    const isCmdOrCtrlK =
        (event.metaKey || event.ctrlKey) &&
        !event.altKey &&
        event.key.toLowerCase() === 'k';

    if (isCmdOrCtrlK && !isInsideDialog(event.target)) {
        event.preventDefault();
        openSearch();
        return;
    }

    const isSlash =
        event.key === '/' && !event.metaKey && !event.ctrlKey && !event.altKey;

    if (
        isSlash &&
        !isEditableTarget(event.target) &&
        !isInsideDialog(event.target)
    ) {
        event.preventDefault();
        openSearch();
    }
});

const stopNavigateListener = router.on('navigate', () => {
    isMobileOpen.value = false;
    resetSearch();
});

onUnmounted(() => {
    cancelPendingRequest();
    stopNavigateListener();
});
</script>

<template>
    <div
        ref="containerRef"
        class="relative flex items-center"
        @focusout="handleContainerFocusout"
    >
        <div class="relative hidden md:block md:w-64 lg:w-80">
            <div
                class="flex h-9 items-center gap-2 rounded-[4px] border border-white/15 bg-white/10 px-2.5 text-header-foreground transition-colors focus-within:border-brand/80 focus-within:bg-white/15 focus-within:ring-1 focus-within:ring-brand/60 hover:bg-white/15"
            >
                <FontAwesomeIcon
                    :icon="faMagnifyingGlass"
                    class="shrink-0 text-xs text-header-foreground/70"
                    aria-hidden="true"
                />

                <input
                    ref="desktopInputRef"
                    v-model="query"
                    type="text"
                    role="combobox"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="Search movies & series…"
                    aria-label="Search movies and series"
                    aria-autocomplete="list"
                    :aria-expanded="isDesktopDropdownOpen"
                    :aria-controls="desktopListboxId"
                    :aria-activedescendant="activeDesktopOptionId"
                    data-test="header-search-input"
                    class="min-w-0 flex-1 bg-transparent text-sm text-header-foreground placeholder:text-header-foreground/65 focus:outline-none"
                    @focus="handleDesktopFocus"
                    @blur="handleDesktopBlur"
                    @keydown="handleInputKeydown($event, 'desktop')"
                />

                <FontAwesomeIcon
                    v-if="isLoading"
                    :icon="faSpinner"
                    spin
                    class="shrink-0 text-xs text-header-foreground/75"
                    aria-hidden="true"
                />

                <button
                    v-if="query.length > 0"
                    type="button"
                    class="inline-flex size-7 shrink-0 items-center justify-center rounded-xs text-header-foreground/75 transition-colors hover:bg-white/15 hover:text-header-foreground focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none"
                    aria-label="Clear search"
                    data-test="header-search-clear"
                    @mousedown.prevent
                    @click="clearInput('desktop')"
                >
                    <FontAwesomeIcon :icon="faXmark" class="text-xs" />
                </button>

                <kbd
                    v-else-if="!isDesktopFocused"
                    aria-hidden="true"
                    class="shrink-0 rounded border border-white/20 bg-white/10 px-1.5 py-0.5 font-mono text-[11px] leading-none text-header-foreground/75"
                >
                    /
                </kbd>
            </div>

            <div
                v-if="isDesktopDropdownOpen"
                :id="desktopListboxId"
                role="listbox"
                aria-label="Search results"
                data-test="header-search-results"
                class="absolute top-[calc(100%+6px)] left-0 z-50 w-80 overflow-hidden rounded-md border border-border bg-popover text-popover-foreground shadow-lg lg:w-96"
                @mousedown.prevent
            >
                <div class="max-h-[70vh] overflow-y-auto py-1">
                    <div
                        v-if="isLoading && flatEntries.length === 0"
                        role="status"
                        aria-live="polite"
                        class="flex items-center justify-center gap-2 px-4 py-6 text-sm text-muted-foreground"
                    >
                        <FontAwesomeIcon :icon="faSpinner" spin />
                        <span>Searching…</span>
                    </div>

                    <div
                        v-else-if="errorMessage"
                        role="alert"
                        class="flex items-center gap-2 px-4 py-4 text-sm text-destructive"
                    >
                        <FontAwesomeIcon
                            :icon="faCircleExclamation"
                            class="shrink-0"
                        />
                        <span>{{ errorMessage }}</span>
                    </div>

                    <div
                        v-else-if="hasSearched && flatEntries.length === 0"
                        role="status"
                        aria-live="polite"
                        class="flex flex-col items-center justify-center gap-1.5 px-4 py-6 text-center text-sm text-muted-foreground"
                        data-test="header-search-empty"
                    >
                        <FontAwesomeIcon
                            :icon="faMagnifyingGlass"
                            class="text-base opacity-50"
                        />
                        <span>No matching movies or series</span>
                    </div>

                    <template v-else>
                        <div v-if="movieEntries.length > 0" role="group">
                            <div
                                class="flex items-center gap-1.5 px-3 py-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                <FontAwesomeIcon
                                    :icon="faFilm"
                                    class="text-[10px]"
                                />
                                <span>Movies</span>
                            </div>

                            <button
                                v-for="entry in movieEntries"
                                :id="optionId('desktop', entry.flatIndex)"
                                :key="entry.key"
                                type="button"
                                role="option"
                                tabindex="-1"
                                :aria-selected="activeIndex === entry.flatIndex"
                                class="flex w-full items-center gap-2.5 px-3 py-1.5 text-left transition-colors"
                                :class="
                                    activeIndex === entry.flatIndex
                                        ? 'bg-primary/10 text-foreground dark:bg-accent dark:text-accent-foreground'
                                        : 'hover:bg-primary/5 dark:hover:bg-accent/60'
                                "
                                @mouseenter="activeIndex = entry.flatIndex"
                                @click="visitResult(entry.item.url)"
                            >
                                <div
                                    class="h-10 w-7 shrink-0 overflow-hidden rounded-xs bg-muted"
                                >
                                    <img
                                        v-if="
                                            entry.item.posterUrl &&
                                            !brokenPosters.has(entry.key)
                                        "
                                        :src="entry.item.posterUrl"
                                        :alt="entry.item.title"
                                        class="h-full w-full object-cover"
                                        @error="markPosterBroken(entry.key)"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/50"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faFilm"
                                            class="text-xs"
                                        />
                                    </div>
                                </div>

                                <div class="min-w-0 flex-1">
                                    <div
                                        class="truncate text-sm font-medium text-popover-foreground"
                                    >
                                        {{ entry.item.title }}
                                    </div>
                                    <div
                                        class="flex items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        <span v-if="entry.item.year">
                                            {{ entry.item.year }}
                                        </span>
                                        <span
                                            v-if="entry.item.year"
                                            aria-hidden="true"
                                        >
                                            ·
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 font-medium"
                                            :class="
                                                movieStatusMeta(entry.item)
                                                    .className
                                            "
                                        >
                                            <FontAwesomeIcon
                                                v-if="
                                                    movieStatusMeta(entry.item)
                                                        .icon
                                                "
                                                :icon="
                                                    movieStatusMeta(entry.item)
                                                        .icon!
                                                "
                                                class="text-[10px]"
                                            />
                                            {{
                                                movieStatusMeta(entry.item)
                                                    .label
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </button>
                        </div>

                        <div
                            v-if="seriesEntries.length > 0"
                            role="group"
                            :class="
                                movieEntries.length > 0
                                    ? 'mt-1 border-t border-border pt-1'
                                    : ''
                            "
                        >
                            <div
                                class="flex items-center gap-1.5 px-3 py-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                <FontAwesomeIcon
                                    :icon="faTv"
                                    class="text-[10px]"
                                />
                                <span>Series</span>
                            </div>

                            <button
                                v-for="entry in seriesEntries"
                                :id="optionId('desktop', entry.flatIndex)"
                                :key="entry.key"
                                type="button"
                                role="option"
                                tabindex="-1"
                                :aria-selected="activeIndex === entry.flatIndex"
                                class="flex w-full items-center gap-2.5 px-3 py-1.5 text-left transition-colors"
                                :class="
                                    activeIndex === entry.flatIndex
                                        ? 'bg-primary/10 text-foreground dark:bg-accent dark:text-accent-foreground'
                                        : 'hover:bg-primary/5 dark:hover:bg-accent/60'
                                "
                                @mouseenter="activeIndex = entry.flatIndex"
                                @click="visitResult(entry.item.url)"
                            >
                                <div
                                    class="h-10 w-7 shrink-0 overflow-hidden rounded-xs bg-muted"
                                >
                                    <img
                                        v-if="
                                            entry.item.posterUrl &&
                                            !brokenPosters.has(entry.key)
                                        "
                                        :src="entry.item.posterUrl"
                                        :alt="entry.item.title"
                                        class="h-full w-full object-cover"
                                        @error="markPosterBroken(entry.key)"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/50"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faTv"
                                            class="text-xs"
                                        />
                                    </div>
                                </div>

                                <div class="min-w-0 flex-1">
                                    <div
                                        class="truncate text-sm font-medium text-popover-foreground"
                                    >
                                        {{ entry.item.title }}
                                    </div>
                                    <div
                                        class="flex items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        <span v-if="entry.item.year">
                                            {{ entry.item.year }}
                                        </span>
                                        <span
                                            v-if="entry.item.year"
                                            aria-hidden="true"
                                        >
                                            ·
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 font-medium"
                                            :class="
                                                seriesStatusMeta(entry.item)
                                                    .className
                                            "
                                        >
                                            <FontAwesomeIcon
                                                v-if="
                                                    seriesStatusMeta(entry.item)
                                                        .icon
                                                "
                                                :icon="
                                                    seriesStatusMeta(entry.item)
                                                        .icon!
                                                "
                                                class="text-[10px]"
                                            />
                                            {{
                                                seriesStatusMeta(entry.item)
                                                    .label
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </button>
                        </div>
                    </template>
                </div>

                <div
                    v-if="flatEntries.length > 0"
                    class="flex items-center justify-between border-t border-border bg-muted/40 px-3 py-1.5 text-[11px] text-muted-foreground"
                >
                    <span>↑↓ navigate · Enter open</span>
                    <span>Esc close</span>
                </div>
            </div>
        </div>

        <button
            type="button"
            class="flex h-15 w-11 items-center justify-center hover:text-brand focus-visible:text-brand focus-visible:ring-2 focus-visible:ring-brand focus-visible:outline-none focus-visible:ring-inset md:hidden"
            title="Search library"
            aria-label="Search library"
            data-test="mobile-search-trigger"
            @click="isMobileOpen = true"
        >
            <FontAwesomeIcon :icon="faMagnifyingGlass" />
        </button>

        <Dialog v-model:open="isMobileOpen">
            <DialogContent
                class="top-4 max-h-[calc(100dvh-2rem)] translate-y-0 gap-3 p-4 sm:top-12 sm:max-h-[calc(100dvh-4rem)] sm:max-w-md"
                @open-auto-focus.prevent="focusMobileInput"
            >
                <DialogHeader class="space-y-0 pr-8 text-left">
                    <DialogTitle class="text-base">Search Library</DialogTitle>
                    <DialogDescription class="sr-only">
                        Jump to any movie or series in your library.
                    </DialogDescription>
                </DialogHeader>

                <div
                    class="flex h-10 items-center gap-2 rounded-[4px] border border-input bg-input-background px-3 focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/30"
                >
                    <FontAwesomeIcon
                        :icon="faMagnifyingGlass"
                        class="shrink-0 text-xs text-muted-foreground"
                        aria-hidden="true"
                    />

                    <input
                        ref="mobileInputRef"
                        v-model="query"
                        type="text"
                        role="combobox"
                        autocomplete="off"
                        spellcheck="false"
                        placeholder="Search movies & series…"
                        aria-label="Search movies and series"
                        aria-autocomplete="list"
                        :aria-expanded="trimmedQuery.length > 0"
                        :aria-controls="mobileListboxId"
                        :aria-activedescendant="activeMobileOptionId"
                        data-test="mobile-search-input"
                        class="min-w-0 flex-1 bg-transparent text-sm text-foreground placeholder:text-muted-foreground focus:outline-none"
                        @keydown="handleInputKeydown($event, 'mobile')"
                    />

                    <FontAwesomeIcon
                        v-if="isLoading"
                        :icon="faSpinner"
                        spin
                        class="shrink-0 text-xs text-muted-foreground"
                        aria-hidden="true"
                    />

                    <button
                        v-if="query.length > 0"
                        type="button"
                        class="inline-flex size-8 shrink-0 items-center justify-center rounded-xs text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        aria-label="Clear search"
                        @click="clearInput('mobile')"
                    >
                        <FontAwesomeIcon :icon="faXmark" class="text-xs" />
                    </button>
                </div>

                <div
                    :id="mobileListboxId"
                    role="listbox"
                    aria-label="Search results"
                    class="-mx-1 max-h-[calc(100dvh-11rem)] overflow-y-auto px-1"
                >
                    <div
                        v-if="trimmedQuery.length === 0"
                        class="px-2 py-6 text-center text-sm text-muted-foreground"
                    >
                        Type a movie or series title to jump straight to it.
                    </div>

                    <div
                        v-else-if="isLoading && flatEntries.length === 0"
                        role="status"
                        aria-live="polite"
                        class="flex items-center justify-center gap-2 px-4 py-6 text-sm text-muted-foreground"
                    >
                        <FontAwesomeIcon :icon="faSpinner" spin />
                        <span>Searching…</span>
                    </div>

                    <div
                        v-else-if="errorMessage"
                        role="alert"
                        class="flex items-center gap-2 px-3 py-4 text-sm text-destructive"
                    >
                        <FontAwesomeIcon
                            :icon="faCircleExclamation"
                            class="shrink-0"
                        />
                        <span>{{ errorMessage }}</span>
                    </div>

                    <div
                        v-else-if="hasSearched && flatEntries.length === 0"
                        role="status"
                        aria-live="polite"
                        class="flex flex-col items-center justify-center gap-1.5 px-4 py-6 text-center text-sm text-muted-foreground"
                    >
                        <FontAwesomeIcon
                            :icon="faMagnifyingGlass"
                            class="text-base opacity-50"
                        />
                        <span>No matching movies or series</span>
                    </div>

                    <template v-else>
                        <div v-if="movieEntries.length > 0" role="group">
                            <div
                                class="flex items-center gap-1.5 px-2 py-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                <FontAwesomeIcon
                                    :icon="faFilm"
                                    class="text-[10px]"
                                />
                                <span>Movies</span>
                            </div>

                            <button
                                v-for="entry in movieEntries"
                                :id="optionId('mobile', entry.flatIndex)"
                                :key="entry.key"
                                type="button"
                                role="option"
                                tabindex="-1"
                                :aria-selected="activeIndex === entry.flatIndex"
                                class="flex min-h-12 w-full items-center gap-2.5 rounded-sm px-2 py-1.5 text-left transition-colors"
                                :class="
                                    activeIndex === entry.flatIndex
                                        ? 'bg-primary/10 text-foreground dark:bg-accent dark:text-accent-foreground'
                                        : 'hover:bg-primary/5 dark:hover:bg-accent/60'
                                "
                                @mouseenter="activeIndex = entry.flatIndex"
                                @click="visitResult(entry.item.url)"
                            >
                                <div
                                    class="h-10 w-7 shrink-0 overflow-hidden rounded-xs bg-muted"
                                >
                                    <img
                                        v-if="
                                            entry.item.posterUrl &&
                                            !brokenPosters.has(entry.key)
                                        "
                                        :src="entry.item.posterUrl"
                                        :alt="entry.item.title"
                                        class="h-full w-full object-cover"
                                        @error="markPosterBroken(entry.key)"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/50"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faFilm"
                                            class="text-xs"
                                        />
                                    </div>
                                </div>

                                <div class="min-w-0 flex-1">
                                    <div
                                        class="truncate text-sm font-medium text-foreground"
                                    >
                                        {{ entry.item.title }}
                                    </div>
                                    <div
                                        class="flex items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        <span v-if="entry.item.year">
                                            {{ entry.item.year }}
                                        </span>
                                        <span
                                            v-if="entry.item.year"
                                            aria-hidden="true"
                                        >
                                            ·
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 font-medium"
                                            :class="
                                                movieStatusMeta(entry.item)
                                                    .className
                                            "
                                        >
                                            <FontAwesomeIcon
                                                v-if="
                                                    movieStatusMeta(entry.item)
                                                        .icon
                                                "
                                                :icon="
                                                    movieStatusMeta(entry.item)
                                                        .icon!
                                                "
                                                class="text-[10px]"
                                            />
                                            {{
                                                movieStatusMeta(entry.item)
                                                    .label
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </button>
                        </div>

                        <div
                            v-if="seriesEntries.length > 0"
                            role="group"
                            :class="
                                movieEntries.length > 0
                                    ? 'mt-1.5 border-t border-border pt-1.5'
                                    : ''
                            "
                        >
                            <div
                                class="flex items-center gap-1.5 px-2 py-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                <FontAwesomeIcon
                                    :icon="faTv"
                                    class="text-[10px]"
                                />
                                <span>Series</span>
                            </div>

                            <button
                                v-for="entry in seriesEntries"
                                :id="optionId('mobile', entry.flatIndex)"
                                :key="entry.key"
                                type="button"
                                role="option"
                                tabindex="-1"
                                :aria-selected="activeIndex === entry.flatIndex"
                                class="flex min-h-12 w-full items-center gap-2.5 rounded-sm px-2 py-1.5 text-left transition-colors"
                                :class="
                                    activeIndex === entry.flatIndex
                                        ? 'bg-primary/10 text-foreground dark:bg-accent dark:text-accent-foreground'
                                        : 'hover:bg-primary/5 dark:hover:bg-accent/60'
                                "
                                @mouseenter="activeIndex = entry.flatIndex"
                                @click="visitResult(entry.item.url)"
                            >
                                <div
                                    class="h-10 w-7 shrink-0 overflow-hidden rounded-xs bg-muted"
                                >
                                    <img
                                        v-if="
                                            entry.item.posterUrl &&
                                            !brokenPosters.has(entry.key)
                                        "
                                        :src="entry.item.posterUrl"
                                        :alt="entry.item.title"
                                        class="h-full w-full object-cover"
                                        @error="markPosterBroken(entry.key)"
                                    />
                                    <div
                                        v-else
                                        class="flex h-full w-full items-center justify-center text-muted-foreground/50"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faTv"
                                            class="text-xs"
                                        />
                                    </div>
                                </div>

                                <div class="min-w-0 flex-1">
                                    <div
                                        class="truncate text-sm font-medium text-foreground"
                                    >
                                        {{ entry.item.title }}
                                    </div>
                                    <div
                                        class="flex items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        <span v-if="entry.item.year">
                                            {{ entry.item.year }}
                                        </span>
                                        <span
                                            v-if="entry.item.year"
                                            aria-hidden="true"
                                        >
                                            ·
                                        </span>
                                        <span
                                            class="inline-flex items-center gap-1 font-medium"
                                            :class="
                                                seriesStatusMeta(entry.item)
                                                    .className
                                            "
                                        >
                                            <FontAwesomeIcon
                                                v-if="
                                                    seriesStatusMeta(entry.item)
                                                        .icon
                                                "
                                                :icon="
                                                    seriesStatusMeta(entry.item)
                                                        .icon!
                                                "
                                                class="text-[10px]"
                                            />
                                            {{
                                                seriesStatusMeta(entry.item)
                                                    .label
                                            }}
                                        </span>
                                    </div>
                                </div>
                            </button>
                        </div>
                    </template>
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
