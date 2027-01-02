<script setup lang="ts">
import {
    faArrowLeft,
    faArrowsRotate,
    faBolt,
    faFilm,
    faPlay,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MovieController from '@/actions/App/Http/Controllers/Library/MovieController';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useNavigationHistory } from '@/composables/useNavigationHistory';
import { formatBytes } from '@/lib/formatBytes';
import { index as moviesIndex } from '@/routes/movies';

type ProfileOption = {
    id: number;
    name: string;
    isDefault: boolean;
};

type MovieDetail = {
    id: number;
    title: string;
    year: number | null;
    studio: string | null;
    status: string | null;
    overview: string | null;
    tmdbId: number | null;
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
    file: FileDetail | null;
};

const props = defineProps<{
    movie: MovieDetail;
    profiles: ProfileOption[];
    history: FileHistoryItem[];
}>();

const { goBackOrVisit } = useNavigationHistory();
const page = usePage<{ allowForceReencode?: boolean }>();
const allowForceReencode = computed(() =>
    Boolean(page.props.allowForceReencode),
);

const isTogglingManaged = ref(false);
const isUpdatingProfile = ref(false);
const isConverting = ref(false);
const isForceReencoding = ref(false);
const isAnalysing = ref(false);

const selectedProfileValue = computed(() =>
    props.movie.profileId === null ? 'auto' : String(props.movie.profileId),
);

const autoProfileLabel = computed(() => {
    if (props.movie.profileSource === 'tag' && props.movie.matchedTag) {
        return `Auto (${props.movie.effectiveProfileName} via #${props.movie.matchedTag})`;
    }

    const defaultName =
        props.profiles.find((profile) => profile.isDefault)?.name ??
        props.movie.effectiveProfileName;

    return `Default (${defaultName})`;
});

const canConvert = computed(
    () =>
        props.movie.file !== null &&
        props.movie.file.activeConversion === null &&
        props.movie.file.status !== 'matches_profile' &&
        props.movie.file.status !== 'missing',
);

const canForceReencode = computed(
    () =>
        props.movie.file !== null &&
        props.movie.file.activeConversion === null &&
        props.movie.file.status !== 'missing',
);

const convertTooltip = computed(() => {
    if (!props.movie.file) {
        return 'No file available to convert.';
    }

    if (props.movie.file.activeConversion) {
        return 'Already in the conversion queue.';
    }

    if (props.movie.file.status === 'matches_profile') {
        return 'Already matches its profile — no conversion needed.';
    }

    if (props.movie.file.status === 'missing') {
        return 'File is missing on disk.';
    }

    return 'Queue this movie for conversion.';
});

const forceReencodeTooltip = computed(() =>
    canForceReencode.value
        ? 'Encode the video again, even when it already matches its profile. Every re-encode loses some quality.'
        : convertTooltip.value,
);

function goBack(): void {
    goBackOrVisit(moviesIndex.url());
}

function toggleManaged(): void {
    isTogglingManaged.value = true;

    router.patch(
        MovieController.toggleManaged.url(props.movie.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isTogglingManaged.value = false;
            },
        },
    );
}

function updateProfile(value: string): void {
    const profileId = value === 'auto' ? null : Number(value);

    if (profileId === props.movie.profileId || isUpdatingProfile.value) {
        return;
    }

    isUpdatingProfile.value = true;

    router.patch(
        MovieController.updateProfile.url(props.movie.id),
        { profile_id: profileId },
        {
            preserveScroll: true,
            onFinish: () => {
                isUpdatingProfile.value = false;
            },
        },
    );
}

function convertNow(): void {
    isConverting.value = true;

    router.post(
        MovieController.convert.url(props.movie.id),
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
        MovieController.convert.url(props.movie.id),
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
        MovieController.analyse.url(props.movie.id),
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
        <Head :title="movie.title" />

        <PageToolbar>
            <PageToolbarButton
                label="Movies"
                :icon="faArrowLeft"
                @click="goBack"
            />

            <PageToolbarSeparator />

            <span class="inline-flex items-stretch" :title="convertTooltip">
                <PageToolbarButton
                    label="Convert Now"
                    :icon="faPlay"
                    :is-spinning="isConverting"
                    :is-disabled="!canConvert"
                    data-test="movie-convert"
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
                    data-test="movie-force-reencode"
                    @click="forceReencode"
                />
            </span>

            <template #right>
                <span
                    class="inline-flex items-stretch"
                    :title="
                        movie.file
                            ? 'Re-analyse file'
                            : 'No file available to analyse'
                    "
                >
                    <PageToolbarButton
                        label="Re-analyse"
                        :icon="faArrowsRotate"
                        :is-spinning="isAnalysing"
                        :is-disabled="!movie.file"
                        data-test="movie-reanalyse"
                        @click="reAnalyse"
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
                            v-if="movie.posterUrl"
                            :src="movie.posterUrl"
                            :alt="movie.title"
                            class="h-full w-full object-cover"
                        />
                        <div
                            v-else
                            class="flex h-full w-full items-center justify-center text-muted-foreground/40"
                        >
                            <FontAwesomeIcon
                                :icon="faFilm"
                                class="text-2xl sm:text-4xl"
                            />
                        </div>
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col gap-2 sm:hidden">
                        <div class="flex items-start gap-1.5">
                            <ManagedToggleButton
                                :managed="movie.managed"
                                :loading="isTogglingManaged"
                                entity-label="movie"
                                @toggle="toggleManaged"
                            />
                            <h1
                                class="text-xl leading-tight font-light text-foreground"
                            >
                                {{ movie.title }}
                                <span
                                    v-if="movie.year"
                                    class="text-muted-foreground"
                                >
                                    ({{ movie.year }})
                                </span>
                            </h1>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <MediaStatusBadge
                                :status="movie.file?.status ?? 'no_file'"
                                :active-conversion-status="
                                    movie.file?.activeConversion?.status ?? null
                                "
                            />
                            <Badge
                                v-if="!movie.managed"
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
                            :managed="movie.managed"
                            :loading="isTogglingManaged"
                            entity-label="movie"
                            size="md"
                            @toggle="toggleManaged"
                        />
                        <h1 class="text-2xl font-light text-foreground">
                            {{ movie.title }}
                            <span
                                v-if="movie.year"
                                class="text-muted-foreground"
                            >
                                ({{ movie.year }})
                            </span>
                        </h1>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <span class="hidden sm:inline-flex">
                            <MediaStatusBadge
                                :status="movie.file?.status ?? 'no_file'"
                                :active-conversion-status="
                                    movie.file?.activeConversion?.status ?? null
                                "
                            />
                        </span>
                        <Badge
                            v-if="!movie.managed"
                            variant="outline"
                            class="hidden border-border text-muted-foreground sm:inline-flex"
                        >
                            Unmanaged
                        </Badge>
                        <Badge v-if="movie.file?.quality" variant="outline">
                            {{ movie.file.quality }}
                        </Badge>
                        <Badge v-if="movie.file?.size" variant="outline">
                            {{ formatBytes(movie.file.size) }}
                        </Badge>
                        <Badge v-if="movie.studio" variant="outline">
                            {{ movie.studio }}
                        </Badge>
                        <Badge v-if="movie.connectionName" variant="outline">
                            {{ movie.connectionName }}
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
                                data-test="movie-profile-select"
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
                        v-if="!movie.managed"
                        class="text-xs text-muted-foreground"
                        data-test="movie-unmanaged-note"
                    >
                        This movie is unmanaged — Cidarr leaves it alone on new
                        imports and hides it from Needs Work. Click the bookmark
                        to manage it.
                    </p>

                    <p
                        v-if="movie.overview"
                        class="max-w-3xl text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ movie.overview }}
                    </p>
                </div>
            </div>

            <MediaFileDetails
                v-if="movie.file"
                :file="movie.file"
                :history="history"
                arr-type="radarr"
            />

            <div
                v-else
                class="rounded-[4px] bg-card p-6 text-sm text-muted-foreground shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                Radarr does not have a video file for this movie yet.
            </div>
        </PageContentBody>
    </div>
</template>
