<script setup lang="ts">
import {
    faArrowLeft,
    faArrowsRotate,
    faChevronDown,
    faChevronRight,
    faDownLeftAndUpRightToCenter,
    faPlay,
    faSpinner,
    faTv,
    faUpRightAndDownLeftFromCenter,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import SeriesController from '@/actions/App/Http/Controllers/Library/SeriesController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import ManagedToggleButton from '@/components/library/ManagedToggleButton.vue';
import MediaStatusBadge from '@/components/library/MediaStatusBadge.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PageToolbarSeparator from '@/components/PageToolbarSeparator.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useDateFormat } from '@/composables/useDateFormat';
import { useNavigationHistory } from '@/composables/useNavigationHistory';
import { formatBytes } from '@/lib/formatBytes';
import {
    formatChannelLayout,
    formatCodec,
    formatResolution,
} from '@/lib/formatMedia';
import { index as seriesIndex } from '@/routes/series';
import { show as episodeShow } from '@/routes/series/episodes';
import { edit as mediaManagementEdit } from '@/routes/settings/media-management';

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

type SeasonGroup = {
    seasonNumber: number;
    title: string;
    managed: boolean;
    episodeCount: number;
    fileCount: number;
    managedFileCount: number;
    matchesProfileCount: number;
    activeConversionCount: number;
    needsWorkCount: number;
    pendingCount: number;
    issueCount: number;
    size: number;
    episodes: EpisodeRow[];
};

type ProfileOption = {
    id: number;
    name: string;
    isDefault: boolean;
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
    arrTags: string[];
    profileId: number | null;
    effectiveProfileId: number | null;
    effectiveProfileName: string;
    profileSource: 'manual' | 'tag' | 'default';
    matchedTag: string | null;
    addedAt: string | null;
    connectionName: string | null;
    fileCount: number;
    managedFileCount: number;
    matchesProfileCount: number;
    activeConversionCount: number;
    needsWorkCount: number;
    pendingCount: number;
    issueCount: number;
    size: number;
};

const props = defineProps<{
    series: SeriesDetail;
    profiles: ProfileOption[];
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

const { goBackOrVisit } = useNavigationHistory();

const page = usePage<{ recycleBinEnabled?: boolean }>();
const recycleBinEnabled = computed(() => Boolean(page.props.recycleBinEnabled));

const isTogglingManaged = ref(false);
const isUpdatingProfile = ref(false);
const togglingSeasons = ref<number[]>([]);

const selectedProfileValue = computed(() =>
    props.series.profileId === null ? 'auto' : String(props.series.profileId),
);

const autoProfileLabel = computed(() => {
    if (props.series.profileSource === 'tag' && props.series.matchedTag) {
        return `Auto (${props.series.effectiveProfileName} via #${props.series.matchedTag})`;
    }

    const defaultName =
        props.profiles.find((profile) => profile.isDefault)?.name ??
        props.series.effectiveProfileName;

    return `Default (${defaultName})`;
});
const isConvertingSeries = ref(false);
const isAnalysingSeries = ref(false);
const convertingSeasons = ref<number[]>([]);
const togglingEpisodeIds = ref<number[]>([]);
const convertingEpisodeIds = ref<number[]>([]);
const analysingEpisodeIds = ref<number[]>([]);
const confirmConvertTarget = ref<
    { mode: 'all' } | { mode: 'season'; season: SeasonGroup } | null
>(null);

const isConfirmConvertOpen = computed({
    get: () => confirmConvertTarget.value !== null,
    set: (open: boolean) => {
        if (!open && !isConfirmConverting.value) {
            confirmConvertTarget.value = null;
        }
    },
});

const isConfirmConverting = computed(() => {
    if (confirmConvertTarget.value === null) {
        return false;
    }

    if (confirmConvertTarget.value.mode === 'all') {
        return isConvertingSeries.value;
    }

    return convertingSeasons.value.includes(
        confirmConvertTarget.value.season.seasonNumber,
    );
});

const confirmConvertCount = computed(() => {
    if (confirmConvertTarget.value === null) {
        return 0;
    }

    return confirmConvertTarget.value.mode === 'all'
        ? props.series.needsWorkCount
        : confirmConvertTarget.value.season.needsWorkCount;
});

const confirmConvertTitle = computed(() => {
    if (confirmConvertTarget.value?.mode === 'season') {
        return `Convert ${confirmConvertTarget.value.season.title} episodes?`;
    }

    return 'Convert all managed episodes?';
});

const confirmConvertDescription = computed(() => {
    const count = confirmConvertCount.value;
    const noun = count === 1 ? 'file' : 'files';

    if (confirmConvertTarget.value?.mode === 'season') {
        return `This will queue ${count} managed episode ${noun} in ${confirmConvertTarget.value.season.title} for conversion.`;
    }

    return `This will queue ${count} managed episode ${noun} across ${props.series.title} for conversion.`;
});

function profileMatchBadgeClass(counts: {
    matchesProfileCount: number;
    managedFileCount: number;
    needsWorkCount: number;
    activeConversionCount: number;
    pendingCount: number;
    issueCount: number;
}): string {
    if (counts.issueCount > 0) {
        return 'border-destructive/60 text-destructive';
    }

    if (counts.needsWorkCount > 0) {
        return 'border-warning/60 text-warning';
    }

    if (counts.activeConversionCount > 0 || counts.pendingCount > 0) {
        return 'border-info/50 text-info';
    }

    if (counts.matchesProfileCount === counts.managedFileCount) {
        return 'border-success/50 text-success';
    }

    return 'border-border text-muted-foreground';
}

const allSeasonsExpanded = computed(
    () =>
        props.seasons.length > 0 &&
        props.seasons.every((season) =>
            expandedSeasons.value.includes(season.seasonNumber),
        ),
);

const convertSeriesTooltip = computed(() => {
    if (!props.series.managed) {
        return 'Manage this series first to bulk-convert episodes.';
    }

    if (props.series.needsWorkCount === 0) {
        return 'No managed episodes need work.';
    }

    return 'Queue all managed episodes that need work.';
});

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

function toggleAllSeasons(): void {
    expandedSeasons.value = allSeasonsExpanded.value
        ? []
        : props.seasons.map((season) => season.seasonNumber);
}

function goBack(): void {
    goBackOrVisit(seriesIndex.url());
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
    if (togglingEpisodeIds.value.includes(episode.id)) {
        return;
    }

    togglingEpisodeIds.value = [...togglingEpisodeIds.value, episode.id];

    router.patch(
        SeriesController.toggleEpisodeManaged.url([
            props.series.id,
            episode.id,
        ]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                togglingEpisodeIds.value = togglingEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function openConfirmConvertAll(): void {
    if (!props.series.managed || props.series.needsWorkCount === 0) {
        return;
    }

    confirmConvertTarget.value = { mode: 'all' };
}

function openConfirmConvertSeason(season: SeasonGroup): void {
    if (!props.series.managed || season.needsWorkCount === 0) {
        return;
    }

    confirmConvertTarget.value = { mode: 'season', season };
}

function submitConfirmConvert(): void {
    if (confirmConvertTarget.value === null || isConfirmConverting.value) {
        return;
    }

    if (confirmConvertTarget.value.mode === 'all') {
        convertSeries();

        return;
    }

    convertSeason(confirmConvertTarget.value.season.seasonNumber);
}

function updateProfile(value: string): void {
    const profileId = value === 'auto' ? null : Number(value);

    if (profileId === props.series.profileId || isUpdatingProfile.value) {
        return;
    }

    isUpdatingProfile.value = true;

    router.patch(
        SeriesController.updateProfile.url(props.series.id),
        { profile_id: profileId },
        {
            preserveScroll: true,
            onFinish: () => {
                isUpdatingProfile.value = false;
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
            onSuccess: () => {
                confirmConvertTarget.value = null;
            },
            onFinish: () => {
                isConvertingSeries.value = false;
            },
        },
    );
}

function reAnalyseSeries(): void {
    if (isAnalysingSeries.value || props.series.fileCount === 0) {
        return;
    }

    isAnalysingSeries.value = true;

    router.post(
        SeriesController.bulk.url(),
        { ids: [props.series.id], action: 'analyse' },
        {
            preserveScroll: true,
            onFinish: () => {
                isAnalysingSeries.value = false;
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
            onSuccess: () => {
                confirmConvertTarget.value = null;
            },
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
        episode.status !== 'matches_profile' &&
        episode.status !== 'missing'
    );
}

function episodeConvertTooltip(episode: EpisodeRow): string {
    if (episode.activeConversionStatus !== null) {
        return 'Already in the conversion queue';
    }

    if (episode.status === 'matches_profile') {
        return 'Already matches its profile — no conversion needed';
    }

    if (episode.status === 'missing') {
        return 'File is missing on disk';
    }

    return 'Convert now';
}

function convertEpisode(episode: EpisodeRow): void {
    if (convertingEpisodeIds.value.includes(episode.id)) {
        return;
    }

    convertingEpisodeIds.value = [...convertingEpisodeIds.value, episode.id];

    router.post(
        SeriesController.convertEpisode.url([props.series.id, episode.id]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                convertingEpisodeIds.value = convertingEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function analyseEpisode(episode: EpisodeRow): void {
    if (analysingEpisodeIds.value.includes(episode.id)) {
        return;
    }

    analysingEpisodeIds.value = [...analysingEpisodeIds.value, episode.id];

    router.post(
        SeriesController.analyseEpisode.url([props.series.id, episode.id]),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                analysingEpisodeIds.value = analysingEpisodeIds.value.filter(
                    (id) => id !== episode.id,
                );
            },
        },
    );
}

function formatEpisodeMedia(episode: EpisodeRow): string {
    const parts: string[] = [];

    if (episode.video) {
        const videoParts = [
            episode.video.codec ? formatCodec(episode.video.codec) : null,
            formatResolution(episode.video.width, episode.video.height),
        ].filter(Boolean);

        if (videoParts.length > 0) {
            parts.push(videoParts.join(' '));
        }
    } else if (episode.videoSummary) {
        parts.push(episode.videoSummary);
    }

    if (episode.audio) {
        const audioParts = [
            episode.audio.codec ? formatCodec(episode.audio.codec) : null,
            episode.audio.channelLayout || episode.audio.channels
                ? formatChannelLayout(
                      episode.audio.channelLayout,
                      episode.audio.channels,
                  )
                : null,
        ].filter((part) => part && part !== '—');

        if (audioParts.length > 0) {
            parts.push(audioParts.join(' '));
        }
    } else if (episode.audioSummary) {
        parts.push(episode.audioSummary);
    }

    return parts.length > 0 ? parts.join(' · ') : '—';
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

            <span
                class="inline-flex items-stretch"
                :title="convertSeriesTooltip"
            >
                <PageToolbarButton
                    label="Convert All"
                    :icon="faPlay"
                    :is-spinning="isConvertingSeries"
                    :is-disabled="
                        !series.managed || series.needsWorkCount === 0
                    "
                    data-test="series-convert"
                    @click="openConfirmConvertAll"
                />
            </span>

            <template #right>
                <PageToolbarButton
                    v-if="seasons.length > 1"
                    :label="allSeasonsExpanded ? 'Collapse All' : 'Expand All'"
                    :icon="
                        allSeasonsExpanded
                            ? faDownLeftAndUpRightToCenter
                            : faUpRightAndDownLeftFromCenter
                    "
                    data-test="series-toggle-seasons"
                    @click="toggleAllSeasons"
                />

                <span
                    class="inline-flex items-stretch"
                    :title="
                        series.fileCount > 0
                            ? 'Re-analyse all files in this series'
                            : 'No files available to analyse'
                    "
                >
                    <PageToolbarButton
                        label="Re-analyse"
                        :icon="faArrowsRotate"
                        :is-spinning="isAnalysingSeries"
                        :is-disabled="series.fileCount === 0"
                        data-test="series-reanalyse"
                        @click="reAnalyseSeries"
                    />
                </span>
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
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col gap-2 sm:hidden">
                        <div class="flex items-start gap-1.5">
                            <ManagedToggleButton
                                :managed="series.managed"
                                :loading="isTogglingManaged"
                                entity-label="series"
                                @toggle="toggleManaged"
                            />
                            <h1
                                class="text-xl leading-tight font-light text-foreground"
                            >
                                {{ series.title }}
                                <span
                                    v-if="series.year"
                                    class="text-muted-foreground"
                                >
                                    ({{ series.year }})
                                </span>
                            </h1>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <Badge
                                v-if="
                                    series.managed &&
                                    series.managedFileCount > 0
                                "
                                variant="outline"
                                :class="profileMatchBadgeClass(series)"
                            >
                                {{ series.matchesProfileCount }} /
                                {{ series.managedFileCount }} Match Profile
                            </Badge>
                            <Badge
                                v-else-if="!series.managed"
                                variant="outline"
                                class="border-border text-muted-foreground"
                            >
                                Unmanaged
                            </Badge>
                        </div>
                    </div>
                </div>

                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    <div class="hidden flex-wrap items-center gap-2 sm:flex">
                        <ManagedToggleButton
                            :managed="series.managed"
                            :loading="isTogglingManaged"
                            entity-label="series"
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
                            v-if="series.managed && series.managedFileCount > 0"
                            variant="outline"
                            class="hidden sm:inline-flex"
                            :class="profileMatchBadgeClass(series)"
                        >
                            {{ series.matchesProfileCount }} /
                            {{ series.managedFileCount }} Match Profile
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
                            {{ series.needsWorkCount }} Needs Work
                        </Badge>
                        <Badge
                            v-if="!series.managed"
                            variant="outline"
                            class="hidden border-border text-muted-foreground sm:inline-flex"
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

                    <div
                        v-if="profiles.length > 1"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span class="text-xs font-medium text-muted-foreground">
                            Profile:
                        </span>
                        <Select
                            :model-value="selectedProfileValue"
                            :disabled="isUpdatingProfile"
                            @update:model-value="
                                (value) => updateProfile(String(value))
                            "
                        >
                            <SelectTrigger
                                class="h-7 w-auto min-w-[180px] text-xs"
                                aria-label="Playback profile"
                                data-test="series-profile-select"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="auto">
                                    {{ autoProfileLabel }}
                                </SelectItem>
                                <SelectItem
                                    v-for="profile in profiles"
                                    :key="profile.id"
                                    :value="String(profile.id)"
                                >
                                    {{ profile.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <p
                        v-if="!series.managed"
                        class="text-xs text-muted-foreground"
                        data-test="series-unmanaged-note"
                    >
                        This series is unmanaged — Cidarr leaves its episodes
                        alone on new imports and hides them from Needs Work.
                        Click the bookmark to manage it.
                    </p>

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
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 sm:px-4"
                    >
                        <div class="flex min-w-0 flex-1 items-center gap-1.5">
                            <ManagedToggleButton
                                :managed="season.managed"
                                :disabled="!series.managed"
                                :loading="
                                    togglingSeasons.includes(
                                        season.seasonNumber,
                                    )
                                "
                                entity-label="season"
                                :parent-unmanaged="!series.managed"
                                :data-test="`season-managed-${season.seasonNumber}`"
                                @toggle="
                                    toggleSeasonManaged(season.seasonNumber)
                                "
                            />

                            <button
                                type="button"
                                :aria-expanded="isExpanded(season.seasonNumber)"
                                class="flex min-w-0 flex-1 flex-wrap items-center gap-2 rounded px-1.5 py-1 text-left transition-colors hover:bg-accent/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                :data-test="`season-toggle-${season.seasonNumber}`"
                                @click="toggleSeason(season.seasonNumber)"
                            >
                                <FontAwesomeIcon
                                    :icon="
                                        isExpanded(season.seasonNumber)
                                            ? faChevronDown
                                            : faChevronRight
                                    "
                                    class="w-3 shrink-0 text-xs text-muted-foreground"
                                />
                                <h2 class="text-base font-medium">
                                    {{ season.title }}
                                </h2>
                                <Badge
                                    v-if="
                                        series.managed &&
                                        season.managedFileCount > 0
                                    "
                                    variant="outline"
                                    :class="profileMatchBadgeClass(season)"
                                >
                                    {{ season.matchesProfileCount }} /
                                    {{ season.managedFileCount }} Match Profile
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
                                    {{ season.activeConversionCount }}
                                    Converting
                                </Badge>
                                <span
                                    v-if="season.size > 0"
                                    class="text-xs text-muted-foreground tabular-nums"
                                >
                                    {{ formatBytes(season.size) }}
                                </span>
                            </button>
                        </div>

                        <div
                            v-if="series.managed && season.needsWorkCount > 0"
                            class="flex shrink-0 items-center gap-2"
                        >
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                :disabled="
                                    convertingSeasons.includes(
                                        season.seasonNumber,
                                    )
                                "
                                :data-test="`convert-season-${season.seasonNumber}`"
                                @click="openConfirmConvertSeason(season)"
                            >
                                <FontAwesomeIcon
                                    :icon="
                                        convertingSeasons.includes(
                                            season.seasonNumber,
                                        )
                                            ? faSpinner
                                            : faPlay
                                    "
                                    :spin="
                                        convertingSeasons.includes(
                                            season.seasonNumber,
                                        )
                                    "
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
                        <table class="w-full min-w-[580px] text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="w-10 px-2 py-2 font-medium">
                                        <span class="sr-only">Managed</span>
                                    </th>
                                    <th class="w-12 px-3 py-2 font-medium">
                                        #
                                    </th>
                                    <th class="px-3 py-2 font-medium">Title</th>
                                    <th
                                        class="hidden w-28 px-3 py-2 font-medium lg:table-cell"
                                    >
                                        Air Date
                                    </th>
                                    <th
                                        class="hidden px-3 py-2 font-medium md:table-cell"
                                    >
                                        Quality
                                    </th>
                                    <th
                                        class="hidden px-3 py-2 font-medium lg:table-cell"
                                    >
                                        Video / Audio
                                    </th>
                                    <th class="w-24 px-3 py-2 font-medium">
                                        Size
                                    </th>
                                    <th class="w-40 px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th
                                        class="w-24 px-3 py-2 text-right font-medium"
                                    >
                                        <span class="sr-only">Actions</span>
                                    </th>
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
                                    <td class="px-2 py-1.5 text-center">
                                        <ManagedToggleButton
                                            :managed="episode.managed"
                                            :disabled="!series.managed"
                                            :loading="
                                                togglingEpisodeIds.includes(
                                                    episode.id,
                                                )
                                            "
                                            entity-label="episode"
                                            :parent-unmanaged="!series.managed"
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
                                        class="hidden px-3 py-2 text-xs whitespace-nowrap text-muted-foreground tabular-nums lg:table-cell"
                                    >
                                        {{
                                            formatShortDate(episode.airDateUtc)
                                        }}
                                    </td>
                                    <td
                                        class="hidden px-3 py-2 whitespace-nowrap text-muted-foreground md:table-cell"
                                    >
                                        {{ episode.quality ?? '—' }}
                                    </td>
                                    <td
                                        class="hidden px-3 py-2 text-xs whitespace-nowrap text-muted-foreground lg:table-cell"
                                    >
                                        {{ formatEpisodeMedia(episode) }}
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
                                        class="px-3 py-1.5 text-right whitespace-nowrap"
                                    >
                                        <div
                                            v-if="episode.hasFile"
                                            class="inline-flex items-center gap-1.5"
                                        >
                                            <button
                                                type="button"
                                                class="inline-flex size-8 items-center justify-center rounded text-muted-foreground transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none enabled:hover:bg-accent enabled:hover:text-primary disabled:cursor-not-allowed disabled:opacity-35"
                                                :disabled="
                                                    !canConvertEpisode(
                                                        episode,
                                                    ) ||
                                                    convertingEpisodeIds.includes(
                                                        episode.id,
                                                    )
                                                "
                                                :title="
                                                    episodeConvertTooltip(
                                                        episode,
                                                    )
                                                "
                                                aria-label="Convert now"
                                                :data-test="`episode-convert-${episode.id}`"
                                                @click="convertEpisode(episode)"
                                            >
                                                <FontAwesomeIcon
                                                    :icon="
                                                        convertingEpisodeIds.includes(
                                                            episode.id,
                                                        )
                                                            ? faSpinner
                                                            : faPlay
                                                    "
                                                    :spin="
                                                        convertingEpisodeIds.includes(
                                                            episode.id,
                                                        )
                                                    "
                                                    class="text-xs"
                                                />
                                            </button>
                                            <button
                                                type="button"
                                                class="inline-flex size-8 items-center justify-center rounded text-muted-foreground transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none enabled:hover:bg-accent enabled:hover:text-foreground disabled:cursor-not-allowed disabled:opacity-35"
                                                :disabled="
                                                    analysingEpisodeIds.includes(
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
                                                    :spin="
                                                        analysingEpisodeIds.includes(
                                                            episode.id,
                                                        )
                                                    "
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

        <ConfirmDialog
            v-model:open="isConfirmConvertOpen"
            :title="confirmConvertTitle"
            :description="confirmConvertDescription"
            :confirm-label="`Queue ${confirmConvertCount} ${confirmConvertCount === 1 ? 'file' : 'files'}`"
            :confirm-disabled="confirmConvertCount === 0"
            :loading="isConfirmConverting"
            @confirm="submitConfirmConvert"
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
    </div>
</template>
