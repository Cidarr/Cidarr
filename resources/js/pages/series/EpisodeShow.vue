<script setup lang="ts">
import {
    faArrowLeft,
    faArrowsRotate,
    faBolt,
    faChevronLeft,
    faChevronRight,
    faPlay,
    faTv,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import SeriesController from '@/actions/App/Http/Controllers/Library/SeriesController';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MediaFileDetails, {
    type FileDetail,
    type FileHistoryItem,
} from '@/components/library/MediaFileDetails.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes } from '@/lib/formatBytes';
import { show as seriesShow } from '@/routes/series';
import { show as episodeShow } from '@/routes/series/episodes';

type EpisodeSeriesSummary = {
    id: number;
    title: string;
    year: number | null;
    network: string | null;
    posterUrl: string | null;
    managed: boolean;
    connectionName: string | null;
};

type EpisodeDetail = {
    id: number;
    seasonNumber: number;
    episodeNumber: number;
    title: string | null;
    overview: string | null;
    airDateUtc: string | null;
    managed: boolean;
    file: FileDetail | null;
};

type AdjacentEpisode = {
    id: number;
    seasonNumber: number;
    episodeNumber: number;
    title: string | null;
};

const props = withDefaults(
    defineProps<{
        series: EpisodeSeriesSummary;
        episode: EpisodeDetail;
        previousEpisode?: AdjacentEpisode | null;
        nextEpisode?: AdjacentEpisode | null;
        history: FileHistoryItem[];
    }>(),
    {
        previousEpisode: null,
        nextEpisode: null,
    },
);

const { formatShortDate } = useDateFormat();
const page = usePage<{ allowForceReencode?: boolean }>();
const allowForceReencode = computed(() =>
    Boolean(page.props.allowForceReencode),
);

const isTogglingManaged = ref(false);
const isConverting = ref(false);
const isForceReencoding = ref(false);
const isAnalysing = ref(false);

function formatEpisodeCode(
    seasonNumber: number,
    episodeNumber: number,
): string {
    const s = String(seasonNumber).padStart(2, '0');
    const e = String(episodeNumber).padStart(2, '0');

    return `S${s}E${e}`;
}

const episodeCode = computed(() =>
    formatEpisodeCode(props.episode.seasonNumber, props.episode.episodeNumber),
);

const pageTitle = computed(
    () =>
        `${props.series.title} ${episodeCode.value}${props.episode.title ? ` · ${props.episode.title}` : ''}`,
);

const canConvert = computed(
    () =>
        props.episode.file !== null &&
        props.episode.file.activeConversion === null &&
        props.episode.file.status !== 'matches_profile' &&
        props.episode.file.status !== 'missing',
);

const canForceReencode = computed(
    () =>
        props.episode.file !== null &&
        props.episode.file.activeConversion === null &&
        props.episode.file.status !== 'missing',
);

const convertTooltip = computed(() => {
    if (!props.episode.file) {
        return 'No file available to convert.';
    }

    if (props.episode.file.activeConversion) {
        return 'Already in the conversion queue.';
    }

    if (props.episode.file.status === 'matches_profile') {
        return 'Already matches its profile — no conversion needed.';
    }

    if (props.episode.file.status === 'missing') {
        return 'File is missing on disk.';
    }

    return 'Queue this episode for conversion.';
});

const forceReencodeTooltip = computed(() =>
    canForceReencode.value
        ? 'Encode the video again, even when it already matches its profile. Every re-encode loses some quality.'
        : convertTooltip.value,
);

function goBack(): void {
    router.visit(seriesShow.url(props.series.id));
}

function goToEpisode(target: AdjacentEpisode | null): void {
    if (!target) {
        return;
    }

    router.visit(episodeShow.url([props.series.id, target.id]));
}

function toggleManaged(): void {
    isTogglingManaged.value = true;

    router.patch(
        SeriesController.toggleEpisodeManaged.url([
            props.series.id,
            props.episode.id,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isTogglingManaged.value = false;
            },
        },
    );
}

function convertNow(): void {
    isConverting.value = true;

    router.post(
        SeriesController.convertEpisode.url([
            props.series.id,
            props.episode.id,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isConverting.value = false;
            },
        },
    );
}

function forceReencode(): void {
    isForceReencoding.value = true;

    router.post(
        SeriesController.convertEpisode.url([
            props.series.id,
            props.episode.id,
        ]),
        { force_reencode: true },
        {
            preserveScroll: true,
            onFinish: () => {
                isForceReencoding.value = false;
            },
        },
    );
}

function reAnalyse(): void {
    isAnalysing.value = true;

    router.post(
        SeriesController.analyseEpisode.url([
            props.series.id,
            props.episode.id,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isAnalysing.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head :title="pageTitle" />

        <PageToolbar overflow-breakpoint="sm">
            <PageToolbarButton
                :label="series.title"
                :title="`Back to ${series.title}`"
                :icon="faArrowLeft"
                class="max-sm:max-w-20 sm:max-w-28"
                data-test="episode-back-series"
                @click="goBack"
            />

            <PageToolbarSeparator class="hidden sm:block" />

            <span class="inline-flex items-stretch" :title="convertTooltip">
                <PageToolbarButton
                    label="Convert Now"
                    :icon="faPlay"
                    :is-spinning="isConverting"
                    :is-disabled="!canConvert"
                    data-test="episode-convert"
                    @click="convertNow"
                />
            </span>

            <span
                v-if="allowForceReencode"
                class="inline-flex items-stretch"
                :title="forceReencodeTooltip"
            >
                <PageToolbarButton
                    label="Force Re-encode"
                    :icon="faBolt"
                    :is-spinning="isForceReencoding"
                    :is-disabled="!canForceReencode"
                    data-test="episode-force-reencode"
                    @click="forceReencode"
                />
            </span>

            <template #right>
                <PageToolbarButton
                    v-if="previousEpisode || nextEpisode"
                    label="Previous"
                    :title="
                        previousEpisode
                            ? `Previous: ${formatEpisodeCode(previousEpisode.seasonNumber, previousEpisode.episodeNumber)}${previousEpisode.title ? ` · ${previousEpisode.title}` : ''}`
                            : 'No previous episode'
                    "
                    :icon="faChevronLeft"
                    :is-disabled="!previousEpisode"
                    data-test="episode-prev"
                    @click="goToEpisode(previousEpisode)"
                />

                <PageToolbarButton
                    v-if="previousEpisode || nextEpisode"
                    label="Next"
                    :title="
                        nextEpisode
                            ? `Next: ${formatEpisodeCode(nextEpisode.seasonNumber, nextEpisode.episodeNumber)}${nextEpisode.title ? ` · ${nextEpisode.title}` : ''}`
                            : 'No next episode'
                    "
                    :icon="faChevronRight"
                    :is-disabled="!nextEpisode"
                    data-test="episode-next"
                    @click="goToEpisode(nextEpisode)"
                />

                <div class="hidden items-stretch sm:flex">
                    <PageToolbarSeparator
                        v-if="previousEpisode || nextEpisode"
                    />

                    <span
                        class="inline-flex items-stretch"
                        :title="
                            episode.file
                                ? 'Re-analyse file'
                                : 'No file available to analyse'
                        "
                    >
                        <PageToolbarButton
                            label="Re-analyse"
                            :icon="faArrowsRotate"
                            :is-spinning="isAnalysing"
                            :is-disabled="!episode.file"
                            data-test="episode-reanalyse"
                            @click="reAnalyse"
                        />
                    </span>
                </div>
            </template>

            <template #overflow>
                <DropdownMenuItem
                    :disabled="!episode.file || isAnalysing"
                    data-test="episode-reanalyse-overflow"
                    @click="reAnalyse"
                >
                    <FontAwesomeIcon
                        :icon="faArrowsRotate"
                        :spin="isAnalysing"
                        class="mr-2 size-3.5 text-muted-foreground"
                    />
                    Re-analyse
                </DropdownMenuItem>
            </template>
        </PageToolbar>

        <PageContentBody>
            <div
                class="mb-6 flex flex-col gap-4 rounded-[4px] bg-card p-4 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] sm:flex-row sm:gap-5 sm:p-5"
            >
                <div class="flex items-start gap-4 sm:contents">
                    <div
                        class="h-28 w-20 shrink-0 overflow-hidden rounded bg-muted sm:h-52 sm:w-36"
                    >
                        <Link
                            :href="seriesShow.url(series.id)"
                            class="block h-full w-full"
                        >
                            <img
                                v-if="series.posterUrl"
                                :src="series.posterUrl"
                                :alt="series.title"
                                class="h-full w-full object-cover"
                            />
                            <div
                                v-else
                                class="flex h-full w-full items-center justify-center text-muted-foreground/40"
                            >
                                <FontAwesomeIcon
                                    :icon="faTv"
                                    class="text-2xl sm:text-4xl"
                                />
                            </div>
                        </Link>
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col gap-1.5 sm:hidden">
                        <Link
                            :href="seriesShow.url(series.id)"
                            class="w-fit text-xs text-link hover:text-link-hover hover:underline"
                        >
                            {{ series.title }}
                            <span
                                v-if="series.year"
                                class="text-muted-foreground"
                            >
                                ({{ series.year }})
                            </span>
                        </Link>
                        <div class="flex items-start gap-1.5">
                            <ManagedToggleButton
                                :managed="episode.managed"
                                :disabled="!series.managed"
                                :loading="isTogglingManaged"
                                entity-label="episode"
                                :parent-unmanaged="!series.managed"
                                @toggle="toggleManaged"
                            />
                            <h1
                                class="text-lg leading-tight font-light text-foreground"
                            >
                                {{ episode.title || 'TBA' }}
                                <span class="text-muted-foreground">
                                    ({{ episodeCode }})
                                </span>
                            </h1>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <MediaStatusBadge
                                :status="episode.file?.status ?? 'no_file'"
                                :active-conversion-status="
                                    episode.file?.activeConversion?.status ??
                                    null
                                "
                            />
                            <Badge
                                v-if="!series.managed || !episode.managed"
                                variant="outline"
                                class="border-border text-muted-foreground"
                            >
                                Unmanaged
                            </Badge>
                        </div>
                    </div>
                </div>

                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    <div class="hidden flex-col gap-1 sm:flex">
                        <Link
                            :href="seriesShow.url(series.id)"
                            class="w-fit text-sm text-link hover:text-link-hover hover:underline"
                        >
                            {{ series.title }}
                            <span
                                v-if="series.year"
                                class="text-muted-foreground"
                            >
                                ({{ series.year }})
                            </span>
                        </Link>
                        <div class="flex flex-wrap items-center gap-2">
                            <ManagedToggleButton
                                :managed="episode.managed"
                                :disabled="!series.managed"
                                :loading="isTogglingManaged"
                                entity-label="episode"
                                :parent-unmanaged="!series.managed"
                                size="md"
                                @toggle="toggleManaged"
                            />
                            <h1 class="text-2xl font-light text-foreground">
                                {{ episode.title || 'TBA' }}
                                <span class="text-muted-foreground">
                                    ({{ episodeCode }})
                                </span>
                            </h1>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <span class="hidden sm:inline-flex">
                            <MediaStatusBadge
                                :status="episode.file?.status ?? 'no_file'"
                                :active-conversion-status="
                                    episode.file?.activeConversion?.status ??
                                    null
                                "
                            />
                        </span>
                        <Badge
                            v-if="!series.managed || !episode.managed"
                            variant="outline"
                            class="hidden border-border text-muted-foreground sm:inline-flex"
                        >
                            Unmanaged
                        </Badge>
                        <Badge v-if="episode.file?.quality" variant="outline">
                            {{ episode.file.quality }}
                        </Badge>
                        <Badge v-if="episode.file?.size" variant="outline">
                            {{ formatBytes(episode.file.size) }}
                        </Badge>
                        <Badge v-if="episode.airDateUtc" variant="outline">
                            {{ formatShortDate(episode.airDateUtc) }}
                        </Badge>
                        <Badge v-if="series.network" variant="outline">
                            {{ series.network }}
                        </Badge>
                        <Badge v-if="series.connectionName" variant="outline">
                            {{ series.connectionName }}
                        </Badge>
                    </div>

                    <p
                        v-if="!series.managed"
                        class="text-xs text-muted-foreground"
                        data-test="episode-unmanaged-note"
                    >
                        This series is unmanaged — manage
                        <Link
                            :href="seriesShow.url(series.id)"
                            class="text-link hover:underline"
                        >
                            {{ series.title }}
                        </Link>
                        first to control its episodes.
                    </p>
                    <p
                        v-else-if="!episode.managed"
                        class="text-xs text-muted-foreground"
                        data-test="episode-unmanaged-note"
                    >
                        This episode is unmanaged — Cidarr leaves it alone on
                        new imports and hides it from Needs Work. Click the
                        bookmark to manage it.
                    </p>

                    <p
                        v-if="episode.overview"
                        class="max-w-3xl text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ episode.overview }}
                    </p>
                </div>
            </div>

            <MediaFileDetails
                v-if="episode.file"
                :file="episode.file"
                :history="history"
                arr-type="sonarr"
            />

            <div
                v-else
                class="rounded-[4px] bg-card p-6 text-sm text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                Sonarr does not have a video file for this episode yet.
            </div>
        </PageContentBody>
    </div>
</template>
