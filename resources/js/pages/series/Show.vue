<script setup lang="ts">
import {
    faArrowLeft,
    faArrowsRotate,
    faChevronDown,
    faChevronRight,
    faPlay,
    faSpinner,
    faTv,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import SeriesController from '@/actions/App/Http/Controllers/Library/SeriesController';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes } from '@/lib/formatBytes';
import { index as seriesIndex } from '@/routes/series';
import { show as episodeShow } from '@/routes/series/episodes';

type EpisodeRow = {
    id: number;
    seasonNumber: number;
    episodeNumber: number;
    title: string | null;
    airDateUtc: string | null;
    managed: boolean;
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
};

type SeasonGroup = {
    seasonNumber: number;
    title: string;
    managed: boolean;
    episodeCount: number;
    fileCount: number;
    managedFileCount: number;
    directPlayCount: number;
    activeConversionCount: number;
    needsWorkCount: number;
    size: number;
    episodes: EpisodeRow[];
};

type SeriesDetail = {
    id: number;
    title: string;
    year: number | null;
    network: string | null;
    status: string | null;
    seriesType: string | null;
    overview: string | null;
    tvdbId: number | null;
    imdbId: string | null;
    posterUrl: string | null;
    path: string | null;
    managed: boolean;
    arrMonitored: boolean;
    addedAt: string | null;
    connectionName: string | null;
    fileCount: number;
    managedFileCount: number;
    directPlayCount: number;
    activeConversionCount: number;
    needsWorkCount: number;
    size: number;
};

const props = defineProps<{
    series: SeriesDetail;
    seasons: SeasonGroup[];
}>();

const { formatShortDate } = useDateFormat();

const initialExpanded = props.seasons
    .filter(
        (season, index) =>
            props.seasons.length <= 2 ||
            (index === 0 && season.seasonNumber > 0) ||
            season.needsWorkCount > 0,
    )
    .map((season) => season.seasonNumber);

const expandedSeasons = ref<number[]>(
    initialExpanded.length > 0
        ? initialExpanded
        : props.seasons[0]
          ? [props.seasons[0].seasonNumber]
          : [],
);

const isTogglingManaged = ref(false);
const togglingSeasons = ref<number[]>([]);
const isConvertingSeries = ref(false);
const convertingSeasons = ref<number[]>([]);
const busyEpisodeIds = ref<number[]>([]);

function isExpanded(seasonNumber: number): boolean {
    return expandedSeasons.value.includes(seasonNumber);
}

function toggleSeason(seasonNumber: number): void {
    if (isExpanded(seasonNumber)) {
        expandedSeasons.value = expandedSeasons.value.filter(
            (n) => n !== seasonNumber,
        );
    } else {
        expandedSeasons.value = [...expandedSeasons.value, seasonNumber];
    }
}

function goBack(): void {
    router.visit(seriesIndex.url());
}

function toggleManaged(): void {
    isTogglingManaged.value = true;

    router.patch(
        SeriesController.toggleManaged.url(props.series.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isTogglingManaged.value = false;
            },
        },
    );
}

function toggleSeasonManaged(seasonNumber: number): void {
    if (togglingSeasons.value.includes(seasonNumber)) {
        return;
    }

    togglingSeasons.value = [...togglingSeasons.value, seasonNumber];

    router.patch(
        SeriesController.toggleSeasonManaged.url([
            props.series.id,
            seasonNumber,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                togglingSeasons.value = togglingSeasons.value.filter(
                    (n) => n !== seasonNumber,
                );
            },
        },
    );
}

function toggleEpisodeManaged(episode: EpisodeRow): void {
    if (busyEpisodeIds.value.includes(episode.id)) {
        return;
    }

    busyEpisodeIds.value = [...busyEpisodeIds.value, episode.id];

    router.patch(
        SeriesController.toggleEpisodeManaged.url([
            props.series.id,
            episode.id,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busyEpisodeIds.value = busyEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function convertSeries(): void {
    isConvertingSeries.value = true;

    router.post(
        SeriesController.convert.url(props.series.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isConvertingSeries.value = false;
            },
        },
    );
}

function convertSeason(seasonNumber: number): void {
    if (convertingSeasons.value.includes(seasonNumber)) {
        return;
    }

    convertingSeasons.value = [...convertingSeasons.value, seasonNumber];

    router.post(
        SeriesController.convert.url(props.series.id),
        { season: seasonNumber },
        {
            preserveScroll: true,
            onFinish: () => {
                convertingSeasons.value = convertingSeasons.value.filter(
                    (n) => n !== seasonNumber,
                );
            },
        },
    );
}

function canConvertEpisode(episode: EpisodeRow): boolean {
    return (
        episode.hasFile &&
        episode.activeConversionStatus === null &&
        episode.status !== 'direct_play' &&
        episode.status !== 'missing'
    );
}

function convertEpisode(episode: EpisodeRow): void {
    if (busyEpisodeIds.value.includes(episode.id)) {
        return;
    }

    busyEpisodeIds.value = [...busyEpisodeIds.value, episode.id];

    router.post(
        SeriesController.convertEpisode.url([props.series.id, episode.id]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busyEpisodeIds.value = busyEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function analyseEpisode(episode: EpisodeRow): void {
    if (busyEpisodeIds.value.includes(episode.id)) {
        return;
    }

    busyEpisodeIds.value = [...busyEpisodeIds.value, episode.id];

    router.post(
        SeriesController.analyseEpisode.url([props.series.id, episode.id]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busyEpisodeIds.value = busyEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function seasonManagedTooltip(season: SeasonGroup): string {
    if (!props.series.managed) {
        return 'Series is unmanaged — manage the series first to control seasons.';
    }

    return season.managed
        ? 'Season is managed — click to unmanage all episodes in this season.'
        : 'Season is unmanaged — click to manage all episodes in this season.';
}

function episodeManagedTooltip(episode: EpisodeRow): string {
    if (!props.series.managed) {
        return 'Series is unmanaged — manage the series first to control episodes.';
    }

    return episode.managed
        ? 'Managed — Cidarr converts new imports and includes this episode on Needs work. Click to leave it alone.'
        : 'Unmanaged — Cidarr leaves this episode alone on new imports and hides it from Needs work. Click to manage.';
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head :title="series.title" />

        <PageToolbar>
            <PageToolbarButton
                label="Series"
                :icon="faArrowLeft"
                @click="goBack"
            />

            <PageToolbarSeparator />

            <PageToolbarButton
                label="Convert All"
                title="Queue all managed episodes that need work"
                :icon="faPlay"
                :is-spinning="isConvertingSeries"
                :is-disabled="!series.managed || series.needsWorkCount === 0"
                data-test="series-convert"
                @click="convertSeries"
            />
        </PageToolbar>

        <PageContentBody>
            <div
                class="mb-6 flex flex-col gap-5 rounded-[4px] bg-card p-5 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] sm:flex-row"
            >
                <div
                    class="h-52 w-36 shrink-0 overflow-hidden rounded bg-muted"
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
                        <FontAwesomeIcon :icon="faTv" class="text-4xl" />
                    </div>
                </div>

                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <ManagedToggleButton
                            :managed="series.managed"
                            :loading="isTogglingManaged"
                            size="md"
                            @toggle="toggleManaged"
                        />
                        <h1 class="text-2xl font-light text-foreground">
                            {{ series.title }}
                            <span
                                v-if="series.year"
                                class="text-muted-foreground"
                            >
                                ({{ series.year }})
                            </span>
                        </h1>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <Badge
                            v-if="series.managedFileCount > 0"
                            variant="outline"
                            :class="
                                series.needsWorkCount > 0
                                    ? 'border-warning/60 text-warning'
                                    : series.activeConversionCount > 0
                                      ? 'border-info/50 text-info'
                                      : 'border-success/50 text-success'
                            "
                        >
                            {{ series.directPlayCount }} /
                            {{ series.managedFileCount }} Direct play
                        </Badge>
                        <Badge
                            v-if="series.activeConversionCount > 0"
                            variant="outline"
                            class="border-info/50 text-info"
                        >
                            <FontAwesomeIcon
                                :icon="faSpinner"
                                spin
                                class="mr-1 text-[10px]"
                            />
                            {{ series.activeConversionCount }} Converting
                        </Badge>
                        <Badge
                            v-if="series.managed && series.needsWorkCount > 0"
                            variant="outline"
                            class="border-warning/60 text-warning"
                        >
                            {{ series.needsWorkCount }} Needs work
                        </Badge>
                        <Badge
                            v-if="!series.managed"
                            variant="outline"
                            class="border-border text-muted-foreground"
                        >
                            Unmanaged
                        </Badge>
                        <Badge v-if="series.size > 0" variant="outline">
                            {{ formatBytes(series.size) }}
                        </Badge>
                        <Badge v-if="series.network" variant="outline">
                            {{ series.network }}
                        </Badge>
                        <Badge
                            v-if="series.status"
                            variant="outline"
                            class="capitalize"
                        >
                            {{ series.status }}
                        </Badge>
                        <Badge v-if="series.connectionName" variant="outline">
                            {{ series.connectionName }}
                        </Badge>
                    </div>

                    <p
                        v-if="series.overview"
                        class="max-w-3xl text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ series.overview }}
                    </p>
                </div>
            </div>

            <div
                v-if="seasons.length === 0"
                class="rounded-[4px] bg-card p-6 text-sm text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                Sonarr does not list any episodes for this series yet.
            </div>

            <div v-else class="space-y-4">
                <div
                    v-for="season in seasons"
                    :key="season.seasonNumber"
                    class="overflow-hidden rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    :data-test="`season-${season.seasonNumber}`"
                >
                    <div
                        class="flex cursor-pointer flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-accent/40"
                        @click="toggleSeason(season.seasonNumber)"
                    >
                        <div class="flex items-center gap-2">
                            <ManagedToggleButton
                                :managed="season.managed"
                                :disabled="!series.managed"
                                :loading="
                                    togglingSeasons.includes(
                                        season.seasonNumber,
                                    )
                                "
                                :tooltip="seasonManagedTooltip(season)"
                                :data-test="`season-managed-${season.seasonNumber}`"
                                @toggle="
                                    toggleSeasonManaged(season.seasonNumber)
                                "
                            />
                            <FontAwesomeIcon
                                :icon="
                                    isExpanded(season.seasonNumber)
                                        ? faChevronDown
                                        : faChevronRight
                                "
                                class="w-3 text-xs text-muted-foreground"
                            />
                            <h2 class="text-base font-medium">
                                {{ season.title }}
                            </h2>
                            <Badge
                                v-if="season.managedFileCount > 0"
                                variant="outline"
                                :class="
                                    season.needsWorkCount > 0
                                        ? 'border-warning/60 text-warning'
                                        : season.activeConversionCount > 0
                                          ? 'border-info/50 text-info'
                                          : 'border-success/50 text-success'
                                "
                            >
                                {{ season.directPlayCount }} /
                                {{ season.managedFileCount }} Direct play
                            </Badge>
                            <Badge
                                v-else-if="season.fileCount > 0"
                                variant="outline"
                                class="border-border text-muted-foreground"
                            >
                                Unmanaged
                            </Badge>
                            <Badge
                                v-else
                                variant="outline"
                                class="border-border text-muted-foreground"
                            >
                                No files
                            </Badge>
                            <Badge
                                v-if="season.activeConversionCount > 0"
                                variant="outline"
                                class="border-info/50 text-info"
                            >
                                <FontAwesomeIcon
                                    :icon="faSpinner"
                                    spin
                                    class="mr-1 text-[10px]"
                                />
                                {{ season.activeConversionCount }} Converting
                            </Badge>
                            <span
                                v-if="season.size > 0"
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{ formatBytes(season.size) }}
                            </span>
                        </div>

                        <div class="flex items-center gap-2">
                            <Button
                                v-if="
                                    series.managed && season.needsWorkCount > 0
                                "
                                type="button"
                                size="sm"
                                variant="outline"
                                :disabled="
                                    convertingSeasons.includes(
                                        season.seasonNumber,
                                    )
                                "
                                :data-test="`convert-season-${season.seasonNumber}`"
                                @click.stop="convertSeason(season.seasonNumber)"
                            >
                                <FontAwesomeIcon
                                    :icon="faPlay"
                                    class="mr-1.5 text-[10px]"
                                />
                                Convert {{ season.needsWorkCount }}
                            </Button>
                        </div>
                    </div>

                    <div
                        v-if="isExpanded(season.seasonNumber)"
                        class="overflow-x-auto border-t border-border/60"
                    >
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="w-10 px-3 py-2" />
                                    <th class="w-12 px-3 py-2 font-medium">
                                        #
                                    </th>
                                    <th class="px-3 py-2 font-medium">Title</th>
                                    <th class="w-28 px-3 py-2 font-medium">
                                        Air Date
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        Quality
                                    </th>
                                    <th class="px-3 py-2 font-medium">
                                        Video / Audio
                                    </th>
                                    <th class="w-24 px-3 py-2 font-medium">
                                        Size
                                    </th>
                                    <th class="w-40 px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th class="w-20 px-3 py-2 text-right" />
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="episode in season.episodes"
                                    :key="episode.id"
                                    class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                                    :class="
                                        !series.managed || !episode.managed
                                            ? 'opacity-65'
                                            : ''
                                    "
                                    data-test="episode-row"
                                >
                                    <td class="px-3 py-2 text-center">
                                        <ManagedToggleButton
                                            :managed="episode.managed"
                                            :disabled="!series.managed"
                                            :loading="
                                                busyEpisodeIds.includes(
                                                    episode.id,
                                                )
                                            "
                                            :tooltip="
                                                episodeManagedTooltip(episode)
                                            "
                                            :data-test="`episode-managed-${episode.id}`"
                                            @toggle="
                                                toggleEpisodeManaged(episode)
                                            "
                                        />
                                    </td>
                                    <td
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ episode.episodeNumber }}
                                    </td>
                                    <td class="px-3 py-2 font-medium">
                                        <Link
                                            :href="
                                                episodeShow.url([
                                                    series.id,
                                                    episode.id,
                                                ])
                                            "
                                            :class="
                                                episode.hasFile
                                                    ? 'text-link hover:text-link-hover hover:underline'
                                                    : 'font-normal text-muted-foreground hover:text-link hover:underline'
                                            "
                                        >
                                            {{ episode.title || 'TBA' }}
                                        </Link>
                                    </td>
                                    <td
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{
                                            formatShortDate(episode.airDateUtc)
                                        }}
                                    </td>
                                    <td
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ episode.quality ?? '—' }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        <template
                                            v-if="
                                                episode.videoSummary ||
                                                episode.audioSummary
                                            "
                                        >
                                            {{
                                                [
                                                    episode.videoSummary,
                                                    episode.audioSummary,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')
                                            }}
                                        </template>
                                        <template v-else>—</template>
                                    </td>
                                    <td
                                        class="px-3 py-2 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ formatBytes(episode.size) }}
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">
                                        <MediaStatusBadge
                                            :status="episode.status"
                                            :active-conversion-status="
                                                episode.activeConversionStatus
                                            "
                                            :failed-check-count="
                                                episode.failedCheckCount
                                            "
                                            :href="
                                                episodeShow.url([
                                                    series.id,
                                                    episode.id,
                                                ])
                                            "
                                            :tooltip="
                                                episode.failedReasons.length > 0
                                                    ? episode.failedReasons.join(
                                                          '\n',
                                                      )
                                                    : undefined
                                            "
                                        />
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right whitespace-nowrap"
                                    >
                                        <div
                                            v-if="episode.hasFile"
                                            class="inline-flex items-center gap-2"
                                        >
                                            <button
                                                type="button"
                                                class="text-muted-foreground hover:text-primary disabled:opacity-35"
                                                :disabled="
                                                    !canConvertEpisode(
                                                        episode,
                                                    ) ||
                                                    busyEpisodeIds.includes(
                                                        episode.id,
                                                    )
                                                "
                                                title="Convert now"
                                                aria-label="Convert now"
                                                :data-test="`episode-convert-${episode.id}`"
                                                @click="convertEpisode(episode)"
                                            >
                                                <FontAwesomeIcon
                                                    :icon="faPlay"
                                                    class="text-xs"
                                                />
                                            </button>
                                            <button
                                                type="button"
                                                class="text-muted-foreground hover:text-foreground disabled:opacity-35"
                                                :disabled="
                                                    busyEpisodeIds.includes(
                                                        episode.id,
                                                    )
                                                "
                                                title="Re-analyse file"
                                                aria-label="Re-analyse file"
                                                :data-test="`episode-analyse-${episode.id}`"
                                                @click="analyseEpisode(episode)"
                                            >
                                                <FontAwesomeIcon
                                                    :icon="faArrowsRotate"
                                                    class="text-xs"
                                                />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </PageContentBody>
    </div>
</template>
