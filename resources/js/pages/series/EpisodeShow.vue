<script setup lang="ts">
import {
    faArrowLeft,
    faArrowsRotate,
    faPlay,
    faTv,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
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
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes } from '@/lib/formatBytes';
import { show as seriesShow } from '@/routes/series';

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

const props = defineProps<{
    series: EpisodeSeriesSummary;
    episode: EpisodeDetail;
    history: FileHistoryItem[];
}>();

const { formatShortDate } = useDateFormat();

const isTogglingManaged = ref(false);
const isConverting = ref(false);
const isAnalysing = ref(false);

const episodeCode = computed(() => {
    const s = String(props.episode.seasonNumber).padStart(2, '0');
    const e = String(props.episode.episodeNumber).padStart(2, '0');

    return `S${s}E${e}`;
});

const pageTitle = computed(
    () =>
        `${props.series.title} ${episodeCode.value}${props.episode.title ? ` · ${props.episode.title}` : ''}`,
);

const canConvert = computed(
    () =>
        props.episode.file !== null &&
        props.episode.file.activeConversion === null &&
        props.episode.file.status !== 'direct_play' &&
        props.episode.file.status !== 'missing',
);

const managedTooltip = computed(() => {
    if (!props.series.managed) {
        return 'Series is unmanaged — manage the series first to control episodes.';
    }

    return props.episode.managed
        ? 'Managed — Cidarr converts new imports and includes this episode on Needs work. Click to leave it alone.'
        : 'Unmanaged — Cidarr leaves this episode alone on new imports and hides it from Needs work. Click to manage.';
});

function goBack(): void {
    router.visit(seriesShow.url(props.series.id));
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

        <PageToolbar>
            <PageToolbarButton
                label="Series"
                :icon="faArrowLeft"
                @click="goBack"
            />

            <PageToolbarSeparator />

            <PageToolbarButton
                label="Convert Now"
                :icon="faPlay"
                :is-spinning="isConverting"
                :is-disabled="!canConvert"
                data-test="episode-convert"
                @click="convertNow"
            />

            <template #right>
                <PageToolbarButton
                    label="Re-analyse"
                    :icon="faArrowsRotate"
                    :is-spinning="isAnalysing"
                    :is-disabled="!episode.file"
                    data-test="episode-reanalyse"
                    @click="reAnalyse"
                />
            </template>
        </PageToolbar>

        <PageContentBody>
            <div
                class="mb-6 flex flex-col gap-5 rounded-[4px] bg-card p-5 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] sm:flex-row"
            >
                <div
                    class="h-52 w-36 shrink-0 overflow-hidden rounded bg-muted"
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
                            <FontAwesomeIcon :icon="faTv" class="text-4xl" />
                        </div>
                    </Link>
                </div>

                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    <div class="flex flex-col gap-1">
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
                                :tooltip="managedTooltip"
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
                        <MediaStatusBadge
                            :status="episode.file?.status ?? 'no_file'"
                            :active-conversion-status="
                                episode.file?.activeConversion?.status ?? null
                            "
                        />
                        <Badge
                            v-if="!series.managed || !episode.managed"
                            variant="outline"
                            class="border-border text-muted-foreground"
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
