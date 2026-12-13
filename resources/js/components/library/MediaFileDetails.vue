<script setup lang="ts">
import {
    faChevronDown,
    faChevronRight,
    faCircleCheck,
    faCircleXmark,
    faListCheck,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed, ref } from 'vue';
import FieldSet from '@/components/FieldSet.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes, formatDuration } from '@/lib/formatBytes';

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
}>();

const showPassedChecks = ref(false);
const { formatDateCell, formatDateTime } = useDateFormat();

const failedChecks = computed(() =>
    props.file.checks.filter((check) => !check.passed),
);

const passedChecks = computed(() =>
    props.file.checks.filter((check) => check.passed),
);

function formatBitrate(bitRate: number | null): string {
    if (bitRate === null || bitRate <= 0) {
        return '—';
    }

    if (bitRate >= 1_000_000) {
        return `${(bitRate / 1_000_000).toFixed(1)} Mb/s`;
    }

    return `${Math.round(bitRate / 1000)} kb/s`;
}
</script>

<template>
    <div class="space-y-6">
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
                            This file already plays everywhere. Nothing to do.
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
                    </div>

                    <div
                        v-if="passedChecks.length > 0"
                        class="border-t border-border/60 pt-3"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground"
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
                    <div>
                        <div class="text-xs text-muted-foreground">
                            Container
                        </div>
                        <div class="font-medium uppercase">
                            {{ file.mediaInfo?.container ?? '—' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted-foreground">
                            Duration
                        </div>
                        <div class="tabular-nums">
                            {{ formatDuration(file.mediaInfo?.duration) }}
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
                                        {{ track.codec.toUpperCase() }}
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
                                        {{ track.width }}×{{ track.height }}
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
                                        {{ track.bitDepth }}-bit ·
                                        {{ track.chromaSubsampling }}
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
                                        {{ track.codec.toUpperCase() }}
                                    </td>
                                    <td class="px-2 py-1.5 tabular-nums">
                                        {{
                                            track.channelLayout ??
                                            `${track.channels} ch`
                                        }}
                                    </td>
                                    <td class="px-2 py-1.5 uppercase">
                                        {{ track.language ?? '—' }}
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
                                        {{ track.codec.toUpperCase() }}
                                    </td>
                                    <td class="px-2 py-1.5 uppercase">
                                        {{ track.language ?? '—' }}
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
                                                v-if="!track.text"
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
                </div>
            </div>
        </FieldSet>

        <FieldSet legend="History">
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
                            <th class="w-32 px-3 py-2 font-medium">Duration</th>
                            <th class="w-40 px-3 py-2 font-medium">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in history"
                            :key="item.id"
                            class="border-b border-border/40 last:border-b-0"
                        >
                            <td class="px-3 py-2 whitespace-nowrap">
                                <Badge variant="outline">
                                    {{ item.statusLabel }}
                                </Badge>
                            </td>
                            <td class="px-3 py-2">
                                <div v-if="item.error" class="text-destructive">
                                    {{ item.error }}
                                </div>
                                <div
                                    v-else-if="item.steps.length > 0"
                                    class="text-muted-foreground"
                                >
                                    {{ item.steps.join(' ') }}
                                </div>
                                <div v-else class="text-muted-foreground">
                                    {{ item.fileName }}
                                </div>
                            </td>
                            <td
                                class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ formatDuration(item.elapsedSeconds) }}
                            </td>
                            <td
                                class="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground"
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
        </FieldSet>
    </div>
</template>
