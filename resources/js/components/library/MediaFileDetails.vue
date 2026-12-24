<script setup lang="ts">
import {
    faArrowRight,
    faBan,
    faChevronDown,
    faChevronRight,
    faCircleCheck,
    faCircleExclamation,
    faCircleXmark,
    faForwardStep,
    faListCheck,
    faSpinner,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FieldSet from '@/components/FieldSet.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes } from '@/lib/formatBytes';
import {
    formatChannelLayout,
    formatCodec,
    formatContainer,
    formatDurationClock,
    formatDurationHuman,
    formatLanguage,
    formatResolution,
    isImageSubtitleCodec,
} from '@/lib/formatMedia';
import {
    history as activityHistory,
    queue as activityQueue,
} from '@/routes/activity';
import { index as arrIndex } from '@/routes/settings/arr';
import { edit as mediaManagementEdit } from '@/routes/settings/media-management';

export type CompatibilityCheck = {
    area: string;
    label: string;
    passed: boolean;
    detail: string;
};

export type MediaInfoSummary = {
    container: string | null;
    duration: number | null;
    size: number | null;
    bitRate: number | null;
    faststart: boolean | null;
    video: Array<{
        index: number;
        codec: string;
        profile: string | null;
        level: number | null;
        width: number;
        height: number;
        frameRate: number | null;
        bitDepth: number;
        chromaSubsampling: string;
        dynamicRange: string;
        interlaced: boolean;
        referenceFrames: number | null;
        hasClosedCaptions: boolean;
        bitRate: number | null;
        language: string | null;
        title: string | null;
    }>;
    audio: Array<{
        index: number;
        codec: string;
        profile: string | null;
        channels: number;
        channelLayout: string | null;
        sampleRate: number | null;
        bitRate: number | null;
        language: string | null;
        title: string | null;
        default: boolean;
        comment: boolean;
    }>;
    subtitles: Array<{
        index: number;
        codec: string;
        language: string | null;
        title: string | null;
        default: boolean;
        forced: boolean;
        text: boolean;
    }>;
};

export type FileDetail = {
    id: number;
    fileName: string;
    path: string;
    arrPath: string;
    quality: string | null;
    size: number | null;
    status: string;
    statusLabel: string;
    mediaInfo: MediaInfoSummary | null;
    checks: CompatibilityCheck[];
    plannedSteps: string[];
    error: string | null;
    analysedAt: string | null;
    activeConversion: {
        id: number;
        status: string;
        statusLabel: string;
    } | null;
};

export type FileHistoryItem = {
    id: number;
    fileName: string;
    status: string;
    statusLabel: string;
    steps: string[];
    error: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    elapsedSeconds: number | null;
};

const props = defineProps<{
    file: FileDetail;
    history: FileHistoryItem[];
    arrType?: 'radarr' | 'sonarr';
}>();

const page = usePage<{ recycleBinEnabled?: boolean }>();
const recycleBinEnabled = computed(() => Boolean(page.props.recycleBinEnabled));

const showPassedChecks = ref(false);
const { formatDateCell, formatDateTime } = useDateFormat();

const failedChecks = computed(() =>
    props.file.checks.filter((check) => !check.passed),
);

const passedChecks = computed(() =>
    props.file.checks.filter((check) => check.passed),
);

const hasArrPathMismatch = computed(
    () => Boolean(props.file.arrPath) && props.file.arrPath !== props.file.path,
);

const hasInterlacedVideo = computed(
    () =>
        props.file.mediaInfo?.video.some((track) => track.interlaced) ?? false,
);

const hasClosedCaptions = computed(
    () =>
        props.file.mediaInfo?.video.some((track) => track.hasClosedCaptions) ??
        false,
);

const hasImageSubtitles = computed(
    () =>
        props.file.mediaInfo?.subtitles.some(
            (track) => !track.text || isImageSubtitleCodec(track.codec),
        ) ?? false,
);

const activeConversionDescription = computed(() => {
    const status = props.file.activeConversion?.status;

    switch (status) {
        case 'queued':
            return 'This file is queued for conversion.';
        case 'converting':
            return 'This file is currently being converted.';
        case 'verifying':
            return 'Verifying the converted output before replacing the original file.';
        case 'replacing':
            return 'Replacing the original file with the converted output.';
        default:
            return 'This file has an active conversion in progress.';
    }
});

function formatBitrate(bitRate: number | null): string {
    if (bitRate === null || bitRate <= 0) {
        return '—';
    }

    if (bitRate >= 1_000_000) {
        return `${(bitRate / 1_000_000).toFixed(1)} Mb/s`;
    }

    return `${Math.round(bitRate / 1000)} kb/s`;
}

function formatSampleRate(sampleRate: number | null): string | null {
    if (sampleRate === null || sampleRate <= 0) {
        return null;
    }

    return `${Number((sampleRate / 1000).toFixed(1))} kHz`;
}

function formatTrackResolution(width: number, height: number): string {
    const label = formatResolution(width, height);

    if (label) {
        return `${label} (${width}×${height})`;
    }

    return width > 0 && height > 0 ? `${width}×${height}` : '—';
}
</script>

<template>
    <div class="space-y-6">
        <div
            v-if="file.activeConversion"
            class="flex flex-wrap items-center justify-between gap-3 rounded-[4px] border border-info/40 bg-info/10 px-4 py-3 text-sm"
            data-test="active-conversion-banner"
        >
            <div class="flex items-center gap-2.5">
                <FontAwesomeIcon
                    :icon="faSpinner"
                    spin
                    class="shrink-0 text-info"
                />
                <div>
                    <span class="font-medium text-foreground">
                        {{ file.activeConversion.statusLabel }}:
                    </span>
                    <span class="ml-1 text-muted-foreground">
                        {{ activeConversionDescription }}
                    </span>
                </div>
            </div>
            <Button as-child size="sm" variant="outline">
                <Link :href="activityQueue.url()">
                    View in Queue
                    <FontAwesomeIcon
                        :icon="faArrowRight"
                        class="ml-1.5 text-xs"
                    />
                </Link>
            </Button>
        </div>

        <Alert v-if="file.error" variant="destructive">
            <AlertDescription>{{ file.error }}</AlertDescription>
        </Alert>

        <FieldSet legend="Playback Compatibility & Plan">
            <div
                class="space-y-4 rounded-[4px] bg-card p-4 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <p
                    v-if="file.status === 'pending'"
                    class="text-sm text-muted-foreground"
                >
                    This file is queued for analysis. Check back in a moment.
                </p>

                <template v-else-if="file.checks.length > 0">
                    <div
                        v-if="failedChecks.length === 0"
                        class="flex items-center gap-2 text-sm text-success"
                    >
                        <FontAwesomeIcon :icon="faCircleCheck" />
                        <span>
                            This file already matches its playback profile.
                            Nothing to do.
                        </span>
                    </div>

                    <div v-else class="space-y-2">
                        <h4
                            class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            Why it needs work
                        </h4>
                        <ul class="space-y-1.5 text-sm">
                            <li
                                v-for="(check, index) in failedChecks"
                                :key="`${check.label}-${index}`"
                                class="flex items-start gap-2"
                            >
                                <FontAwesomeIcon
                                    :icon="faCircleXmark"
                                    class="mt-0.5 shrink-0 text-destructive"
                                />
                                <span>
                                    <span class="font-medium"
                                        >{{ check.label }}:</span
                                    >
                                    {{ check.detail }}
                                </span>
                            </li>
                        </ul>
                    </div>

                    <div
                        v-if="file.plannedSteps.length > 0"
                        class="space-y-2 border-t border-border/60 pt-4"
                    >
                        <h4
                            class="flex items-center gap-1.5 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            <FontAwesomeIcon :icon="faListCheck" />
                            What Cidarr will do
                        </h4>
                        <ul class="list-disc space-y-1 pl-5 text-sm">
                            <li
                                v-for="(step, index) in file.plannedSteps"
                                :key="index"
                            >
                                {{ step }}
                            </li>
                        </ul>
                        <p
                            class="pt-1 text-xs text-muted-foreground"
                            data-test="file-recycle-note"
                        >
                            <template v-if="recycleBinEnabled">
                                Original will be moved to
                                <code class="font-mono">.cidarr-recycle</code>
                                (restorable in Activity → History).
                            </template>
                            <template v-else>
                                Original will be replaced in place after
                                verification. Enable Recycle Bin in
                                <Link
                                    :href="mediaManagementEdit.url()"
                                    class="text-link hover:text-link-hover hover:underline"
                                >
                                    Media Management
                                </Link>
                                to keep a backup.
                            </template>
                        </p>
                    </div>

                    <div
                        v-if="passedChecks.length > 0"
                        class="border-t border-border/60 pt-3"
                    >
                        <button
                            type="button"
                            :aria-expanded="showPassedChecks"
                            class="inline-flex items-center gap-1.5 rounded text-xs font-medium text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            @click="showPassedChecks = !showPassedChecks"
                        >
                            <FontAwesomeIcon
                                :icon="
                                    showPassedChecks
                                        ? faChevronDown
                                        : faChevronRight
                                "
                                class="text-[10px]"
                            />
                            Passed checks ({{ passedChecks.length }})
                        </button>

                        <ul
                            v-if="showPassedChecks"
                            class="mt-2 grid gap-1.5 text-sm sm:grid-cols-2"
                        >
                            <li
                                v-for="(check, index) in passedChecks"
                                :key="`${check.label}-${index}`"
                                class="flex items-start gap-2 text-muted-foreground"
                            >
                                <FontAwesomeIcon
                                    :icon="faCircleCheck"
                                    class="mt-0.5 shrink-0 text-success"
                                />
                                <span>
                                    <span class="font-medium text-foreground"
                                        >{{ check.label }}:</span
                                    >
                                    {{ check.detail }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </template>

                <div
                    v-else-if="file.status === 'missing'"
                    class="flex items-start gap-2 text-sm text-destructive"
                    data-test="compatibility-missing"
                >
                    <FontAwesomeIcon
                        :icon="faCircleExclamation"
                        class="mt-0.5 shrink-0"
                    />
                    <span>
                        This file couldn't be found on disk. Check your
                        <Link
                            v-if="arrType"
                            :href="arrIndex.url(arrType)"
                            class="font-medium underline underline-offset-2 hover:opacity-80"
                            data-test="missing-path-mappings-link"
                        >
                            path mappings
                        </Link>
                        <template v-else>path mappings</template>
                        or click Re-analyse once the file is available.
                    </span>
                </div>

                <div
                    v-else-if="file.status === 'error'"
                    class="flex items-start gap-2 text-sm text-destructive"
                    data-test="compatibility-error"
                >
                    <FontAwesomeIcon
                        :icon="faCircleExclamation"
                        class="mt-0.5 shrink-0"
                    />
                    <span>
                        Analysis failed for this file. Review the error above
                        and try re-analysing.
                    </span>
                </div>

                <p
                    v-else
                    class="text-sm text-muted-foreground"
                    data-test="compatibility-empty"
                >
                    No compatibility checks available yet. Click Re-analyse to
                    inspect this file.
                </p>
            </div>
        </FieldSet>

        <FieldSet legend="File Details">
            <div
                class="space-y-4 rounded-[4px] bg-card p-4 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <div class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2 lg:col-span-4">
                        <div class="text-xs text-muted-foreground">Path</div>
                        <div class="font-mono text-xs break-all">
                            {{ file.path }}
                        </div>
                    </div>
                    <div
                        v-if="hasArrPathMismatch"
                        class="sm:col-span-2 lg:col-span-4"
                        data-test="file-arr-path"
                    >
                        <div class="text-xs text-muted-foreground">
                            Remote Path
                        </div>
                        <div
                            class="font-mono text-xs break-all text-muted-foreground"
                        >
                            {{ file.arrPath }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted-foreground">
                            Container
                        </div>
                        <div class="font-medium">
                            {{ formatContainer(file.mediaInfo?.container) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted-foreground">
                            Duration
                        </div>
                        <div class="tabular-nums">
                            {{ formatDurationHuman(file.mediaInfo?.duration) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted-foreground">Size</div>
                        <div class="tabular-nums">
                            {{ formatBytes(file.size) }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted-foreground">
                            Analysed
                        </div>
                        <div :title="formatDateTime(file.analysedAt)">
                            {{ formatDateCell(file.analysedAt) }}
                        </div>
                    </div>
                    <div
                        v-if="
                            file.mediaInfo &&
                            (file.mediaInfo.faststart !== null ||
                                hasInterlacedVideo ||
                                hasClosedCaptions)
                        "
                        class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-4"
                        data-test="file-metadata-flags"
                    >
                        <Badge
                            v-if="file.mediaInfo.faststart !== null"
                            variant="outline"
                            :title="
                                file.mediaInfo.faststart
                                    ? 'Playback metadata is at the start of the file so streaming starts right away.'
                                    : 'Playback metadata is at the end of the file, which can delay playback start when streaming.'
                            "
                            :class="
                                file.mediaInfo.faststart
                                    ? 'border-success/50 text-success'
                                    : 'border-warning/60 text-warning'
                            "
                        >
                            Streaming layout (Faststart):
                            {{ file.mediaInfo.faststart ? 'Yes' : 'No' }}
                        </Badge>
                        <Badge
                            v-if="hasInterlacedVideo"
                            variant="outline"
                            title="Video frames are interlaced and need deinterlacing for smooth playback on modern displays."
                            class="border-warning/60 text-warning"
                        >
                            Interlaced
                        </Badge>
                        <Badge
                            v-if="hasClosedCaptions"
                            variant="outline"
                            title="Video stream contains embedded CEA-608/708 closed captions, which can cause compatibility issues on some players."
                            class="border-warning/60 text-warning"
                        >
                            Embedded captions
                        </Badge>
                    </div>
                </div>

                <div
                    v-if="file.mediaInfo && file.mediaInfo.video.length > 0"
                    class="border-t border-border/60 pt-4"
                >
                    <h4
                        class="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        Video Tracks
                    </h4>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="px-2 py-1.5 font-medium">#</th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Codec
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Resolution
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">FPS</th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Range / Depth
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Bitrate
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="track in file.mediaInfo.video"
                                    :key="track.index"
                                    class="border-b border-border/40 last:border-b-0"
                                >
                                    <td
                                        class="px-2 py-1.5 text-muted-foreground tabular-nums"
                                    >
                                        #{{ track.index }}
                                    </td>
                                    <td class="px-2 py-1.5 font-medium">
                                        {{ formatCodec(track.codec) }}
                                        <span
                                            v-if="track.profile"
                                            class="font-normal text-muted-foreground"
                                        >
                                            ({{ track.profile
                                            }}{{
                                                track.level !== null
                                                    ? ` L${track.level}`
                                                    : ''
                                            }})
                                        </span>
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        {{
                                            formatTrackResolution(
                                                track.width,
                                                track.height,
                                            )
                                        }}
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        {{
                                            track.frameRate !== null
                                                ? Number(
                                                      track.frameRate.toFixed(
                                                          3,
                                                      ),
                                                  )
                                                : '—'
                                        }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        {{ track.dynamicRange }} ·
                                        {{ track.bitDepth }}-bit<template
                                            v-if="
                                                track.chromaSubsampling &&
                                                track.chromaSubsampling.toLowerCase() !==
                                                    'unknown'
                                            "
                                        >
                                            ·
                                            {{
                                                track.chromaSubsampling
                                            }}</template
                                        >
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        {{ formatBitrate(track.bitRate) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-if="file.mediaInfo && file.mediaInfo.audio.length > 0"
                    class="border-t border-border/60 pt-4"
                >
                    <h4
                        class="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        Audio Tracks
                    </h4>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="px-2 py-1.5 font-medium">#</th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Codec
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Channels
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Language
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Bitrate
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Title
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Flags
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="track in file.mediaInfo.audio"
                                    :key="track.index"
                                    class="border-b border-border/40 last:border-b-0"
                                >
                                    <td
                                        class="px-2 py-1.5 text-muted-foreground tabular-nums"
                                    >
                                        #{{ track.index }}
                                    </td>
                                    <td class="px-2 py-1.5 font-medium">
                                        {{ formatCodec(track.codec) }}
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        {{
                                            formatChannelLayout(
                                                track.channelLayout,
                                                track.channels,
                                            )
                                        }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        {{ formatLanguage(track.language) }}
                                    </td>
                                    <td
                                        class="px-2 py-1.5 whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ formatBitrate(track.bitRate) }}
                                        <span
                                            v-if="
                                                formatSampleRate(
                                                    track.sampleRate,
                                                )
                                            "
                                            class="text-xs opacity-75"
                                        >
                                            ·
                                            {{
                                                formatSampleRate(
                                                    track.sampleRate,
                                                )
                                            }}
                                        </span>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        {{ track.title ?? '—' }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <span class="inline-flex gap-1">
                                            <Badge
                                                v-if="track.default"
                                                variant="outline"
                                                class="text-[10px]"
                                            >
                                                Default
                                            </Badge>
                                            <Badge
                                                v-if="track.comment"
                                                variant="outline"
                                                class="text-[10px]"
                                            >
                                                Commentary
                                            </Badge>
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-if="file.mediaInfo && file.mediaInfo.subtitles.length > 0"
                    class="border-t border-border/60 pt-4"
                >
                    <h4
                        class="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        Subtitle Tracks
                    </h4>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b border-border/60 text-left text-xs text-muted-foreground"
                                >
                                    <th class="px-2 py-1.5 font-medium">#</th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Codec
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Language
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Title
                                    </th>
                                    <th class="px-2 py-1.5 font-medium">
                                        Flags
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="track in file.mediaInfo.subtitles"
                                    :key="track.index"
                                    class="border-b border-border/40 last:border-b-0"
                                >
                                    <td
                                        class="px-2 py-1.5 text-muted-foreground tabular-nums"
                                    >
                                        #{{ track.index }}
                                    </td>
                                    <td class="px-2 py-1.5 font-medium">
                                        {{ formatCodec(track.codec) }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        {{ formatLanguage(track.language) }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        {{ track.title ?? '—' }}
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <span class="inline-flex gap-1">
                                            <Badge
                                                v-if="track.default"
                                                variant="outline"
                                                class="text-[10px]"
                                            >
                                                Default
                                            </Badge>
                                            <Badge
                                                v-if="track.forced"
                                                variant="outline"
                                                class="text-[10px]"
                                            >
                                                Forced
                                            </Badge>
                                            <Badge
                                                v-if="
                                                    !track.text ||
                                                    isImageSubtitleCodec(
                                                        track.codec,
                                                    )
                                                "
                                                variant="outline"
                                                class="border-warning/60 text-[10px] text-warning"
                                            >
                                                Image
                                            </Badge>
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p
                        v-if="hasImageSubtitles"
                        class="mt-2.5 text-xs text-muted-foreground"
                        data-test="image-subtitle-note"
                    >
                        Image-based subtitles (such as PGS or VobSub) can't be
                        stored in MP4 containers or saved as text files —
                        they're kept in MKV embedded profiles, or optionally
                        burned in when forced and video is re-encoded.
                    </p>
                </div>
            </div>
        </FieldSet>

        <FieldSet legend="History">
            <div class="space-y-3">
                <p
                    v-if="history.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    Cidarr hasn't processed this file yet.
                </p>
                <div
                    v-else
                    class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                >
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b border-border/60 text-left text-xs text-muted-foreground"
                            >
                                <th class="px-3 py-2 font-medium">Status</th>
                                <th class="px-3 py-2 font-medium">Details</th>
                                <th class="w-28 px-3 py-2 font-medium">
                                    Duration
                                </th>
                                <th class="w-36 px-3 py-2 font-medium">Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="item in history"
                                :key="item.id"
                                class="border-b border-border/40 last:border-b-0"
                            >
                                <td
                                    class="px-3 py-2 align-top whitespace-nowrap"
                                >
                                    <Badge
                                        v-if="item.status === 'done'"
                                        variant="outline"
                                        class="border-success/50 text-success"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleCheck"
                                        />
                                        Done
                                    </Badge>
                                    <Badge
                                        v-else-if="item.status === 'skipped'"
                                        variant="secondary"
                                        :title="item.statusLabel"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faForwardStep"
                                        />
                                        Skipped
                                    </Badge>
                                    <Badge
                                        v-else-if="item.status === 'failed'"
                                        variant="outline"
                                        class="border-destructive/60 text-destructive"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleXmark"
                                        />
                                        Failed
                                    </Badge>
                                    <Badge v-else variant="secondary">
                                        <FontAwesomeIcon :icon="faBan" />
                                        {{ item.statusLabel }}
                                    </Badge>
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <div
                                        v-if="item.error"
                                        class="text-destructive"
                                    >
                                        {{ item.error }}
                                    </div>
                                    <div
                                        v-else-if="item.status === 'skipped'"
                                        class="text-muted-foreground"
                                    >
                                        Already matches its profile — no
                                        conversion needed
                                    </div>
                                    <ul
                                        v-else-if="item.steps.length > 0"
                                        class="list-disc space-y-0.5 pl-4 text-xs text-muted-foreground"
                                    >
                                        <li
                                            v-for="(step, idx) in item.steps"
                                            :key="idx"
                                        >
                                            {{ step }}
                                        </li>
                                    </ul>
                                    <div v-else class="text-muted-foreground">
                                        {{ item.fileName }}
                                    </div>
                                </td>
                                <td
                                    class="px-3 py-2 align-top text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                                >
                                    {{
                                        formatDurationClock(item.elapsedSeconds)
                                    }}
                                </td>
                                <td
                                    class="px-3 py-2 align-top text-xs whitespace-nowrap text-muted-foreground"
                                    :title="
                                        formatDateTime(
                                            item.finishedAt ?? item.startedAt,
                                        )
                                    "
                                >
                                    {{
                                        formatDateCell(
                                            item.finishedAt ?? item.startedAt,
                                        )
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="history.length > 0" class="flex justify-end">
                    <Link
                        :href="
                            activityHistory.url({
                                query: { search: file.fileName },
                            })
                        "
                        class="inline-flex items-center gap-1.5 text-xs text-link hover:text-link-hover hover:underline"
                        data-test="view-full-history"
                    >
                        View full conversion history
                        <FontAwesomeIcon
                            :icon="faArrowRight"
                            class="text-[10px]"
                        />
                    </Link>
                </div>
            </div>
        </FieldSet>
    </div>
</template>
