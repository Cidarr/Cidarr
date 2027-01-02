<script setup lang="ts">
import {
    faCircleInfo,
    faClone,
    faCog,
    faPlus,
    faRotateLeft,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import EncodingController from '@/actions/App/Http/Controllers/Settings/EncodingController';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import ResetProfileController from '@/actions/App/Http/Controllers/Settings/ResetProfileController';
import RestoreDefaultProfilesController from '@/actions/App/Http/Controllers/Settings/RestoreDefaultProfilesController';
import AdvancedSettingsButton from '@/components/AdvancedSettingsButton.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import LanguagePicker, {
    type LanguageOption,
} from '@/components/LanguagePicker.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import TagInput from '@/components/TagInput.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';
import type { HardwareEncoderOption } from '@/types';

type BitrateLimits = {
    uhd: number;
    fhd: number;
    hd: number;
    sd: number;
};

type ContainerValue = 'mp4' | 'mkv';
type VideoCodecValue = 'h264' | 'h264_hevc' | 'hevc' | 'h264_hevc_av1' | 'av1';
type HdrModeValue = 'tonemap' | 'keep';
type AudioModeValue = 'universal' | 'stereo_only' | 'copy';
type AudioLanguageModeValue = 'all' | 'keep' | 'skip';
type SubtitleModeValue = 'embedded' | 'external' | 'remove';
type SubtitleLanguageModeValue = 'all' | 'keep' | 'skip';
type ModalTab = 'general' | 'video' | 'audio' | 'subtitles';

type SmartQualityTargetOption = {
    value: number;
    label: string;
    description: string;
};

type ProfileItem = {
    id: number;
    name: string;
    builtinKey: string | null;
    isDefault: boolean;
    isBuiltIn: boolean;
    isCustomized: boolean;
    container: ContainerValue;
    videoCodec: VideoCodecValue;
    tenBit: boolean;
    hdrMode: HdrModeValue;
    convertDvProfile5: boolean;
    maxLongSide: number | null;
    maxShortSide: number | null;
    maxFrameRate: number | null;
    maxLevel: number;
    videoPreset: string;
    videoCrf: number;
    smartQuality: boolean;
    smartQualityTarget: number;
    smartQualityMinCrf: number | null;
    smartQualityMaxCrf: number | null;
    perSceneQuality: boolean;
    cloudEncoding: boolean;
    targetBitrate: boolean;
    limitMaxBitrate: boolean;
    enforceMaxBitrate: boolean;
    bitrateLimits: BitrateLimits;
    hardwareEncoder: string | null;
    stereoBitrate: number;
    audioMode: AudioModeValue;
    keepMainAudioOnly: boolean;
    dropCommentary: boolean;
    dropAccessibility: boolean;
    audioLanguageMode: AudioLanguageModeValue;
    audioLanguages: string[];
    subtitleMode: SubtitleModeValue;
    keepMainSubtitleOnly: boolean;
    subtitleLanguageMode: SubtitleLanguageModeValue;
    subtitleLanguages: string[];
    burnForcedImageSubtitles: boolean;
    dropAssSubtitles: boolean;
    fixLanguageTags: boolean;
    arrTags: string[];
    moviesCount: number;
    seriesCount: number;
};

type ResolutionChoice = '720p' | '1080p' | '4k' | 'unlimited';
type FrameRateChoice = '30' | '60' | 'unlimited';

const props = defineProps<{
    profiles: ProfileItem[];
    presets: string[];
    svtAv1Presets: Record<string, number>;
    smartQualityTargets: SmartQualityTargetOption[];
    smartQualityCrfLimits: {
        processorMinimum: number;
        hardwareMinimum: number;
        maximum: number;
        av1Maximum: number;
    };
    stereoBitrateOptions: number[];
    availableTags: string[];
    languageOptions: LanguageOption[];
    defaultBitrateLimits: BitrateLimits;
    hardwareEncoders: HardwareEncoderOption[];
    usesCloud: boolean;
    globalHardwareEncoder: string;
    hasBuiltInDrift: boolean;
}>();

const containerOptions: {
    value: ContainerValue;
    title: string;
    useCase: string;
    description: string;
}[] = [
    {
        value: 'mp4',
        title: 'MP4',
        useCase: 'Best for browsers, phones & Apple TV',
        description:
            'Text subtitles only; image subtitles (PGS/VobSub) are dropped.',
    },
    {
        value: 'mkv',
        title: 'MKV',
        useCase: 'Best for smart TVs, Shield & native apps',
        description:
            'Keeps image subtitles (PGS/VobSub), styled ASS subtitles and lossless audio.',
    },
];

const audioModeOptions: {
    value: AudioModeValue;
    title: string;
    useCase: string;
    description: string;
}[] = [
    {
        value: 'universal',
        title: 'AAC stereo + keep surround',
        useCase: 'Best for mixed devices (phones + soundbar/AVR)',
        description:
            'Adds a default AAC stereo track per language and keeps or converts surround.',
    },
    {
        value: 'stereo_only',
        title: 'Stereo only',
        useCase: 'Best for TV speakers, phones & smaller files',
        description: 'Keeps AAC stereo per language and drops surround tracks.',
    },
    {
        value: 'copy',
        title: 'Leave untouched (copy)',
        useCase: 'Best for receivers & passthrough setups',
        description:
            'Copies audio as-is without adding stereo tracks or changing defaults.',
    },
];

const languageModeOptions: {
    value: AudioLanguageModeValue;
    label: string;
}[] = [
    { value: 'all', label: 'Keep all' },
    { value: 'keep', label: 'Keep only' },
    { value: 'skip', label: 'Remove selected' },
];

const resolutionOptions: {
    value: ResolutionChoice;
    label: string;
    longSide: number | null;
    shortSide: number | null;
}[] = [
    { value: '720p', label: '720p (1280×720)', longSide: 1280, shortSide: 720 },
    {
        value: '1080p',
        label: '1080p (1920×1080)',
        longSide: 1920,
        shortSide: 1080,
    },
    { value: '4k', label: '4K (3840×2160)', longSide: 3840, shortSide: 2160 },
    {
        value: 'unlimited',
        label: 'Original (no limit)',
        longSide: null,
        shortSide: null,
    },
];

const frameRateOptions: {
    value: FrameRateChoice;
    label: string;
    fps: number | null;
}[] = [
    { value: '30', label: '30 fps', fps: 30 },
    { value: '60', label: '60 fps', fps: 60 },
    { value: 'unlimited', label: 'Original (no limit)', fps: null },
];

const generalErrorFields = [
    'name',
    'is_default',
    'container',
    'arr_tags',
    'fix_language_tags',
];
const videoErrorFields = [
    'video_codec',
    'ten_bit',
    'hdr_mode',
    'convert_dv_profile_5',
    'max_long_side',
    'max_short_side',
    'max_frame_rate',
    'video_crf',
    'smart_quality',
    'smart_quality_target',
    'smart_quality_min_crf',
    'smart_quality_max_crf',
    'per_scene_quality',
    'cloud_encoding',
    'target_bitrate',
    'video_preset',
    'hardware_encoder',
    'limit_max_bitrate',
    'enforce_max_bitrate',
    'max_bitrate_uhd',
    'max_bitrate_fhd',
    'max_bitrate_hd',
    'max_bitrate_sd',
];
const audioErrorFields = [
    'audio_mode',
    'stereo_bitrate',
    'keep_main_audio_only',
    'drop_commentary',
    'drop_accessibility',
    'audio_language_mode',
    'audio_languages',
];
const subtitleErrorFields = [
    'subtitle_mode',
    'keep_main_subtitle_only',
    'subtitle_language_mode',
    'subtitle_languages',
    'burn_forced_image_subtitles',
    'drop_ass_subtitles',
];
const advancedErrorFields = [
    'fix_language_tags',
    'convert_dv_profile_5',
    'smart_quality_min_crf',
    'smart_quality_max_crf',
    'hardware_encoder',
    'limit_max_bitrate',
    'enforce_max_bitrate',
    'max_bitrate_uhd',
    'max_bitrate_fhd',
    'max_bitrate_hd',
    'max_bitrate_sd',
    'stereo_bitrate',
];

const { showAdvancedSettings, toggleAdvancedSettings } = useAdvancedSettings();
const isModalOpen = ref(false);
const activeTab = ref<ModalTab>('general');
const editing = ref<ProfileItem | null>(null);
const isDeleteConfirmOpen = ref(false);
const isResetConfirmOpen = ref(false);
const isRestoreAllConfirmOpen = ref(false);
const deleting = ref(false);
const resetting = ref(false);
const restoringAll = ref(false);

const resolutionChoice = ref<ResolutionChoice>('1080p');
const frameRateChoice = ref<FrameRateChoice>('30');

const form = useForm({
    name: '',
    is_default: false,
    container: 'mp4' as ContainerValue,
    video_codec: 'h264' as VideoCodecValue,
    ten_bit: true,
    hdr_mode: 'tonemap' as HdrModeValue,
    convert_dv_profile_5: false,
    max_long_side: 1920 as number | null,
    max_short_side: 1080 as number | null,
    max_frame_rate: 30 as number | null,
    video_preset: 'medium',
    video_crf: 22,
    smart_quality: false,
    smart_quality_target: 95,
    smart_quality_min_crf: '' as number | '',
    smart_quality_max_crf: '' as number | '',
    per_scene_quality: false,
    cloud_encoding: false,
    target_bitrate: false,
    limit_max_bitrate: false,
    enforce_max_bitrate: false,
    max_bitrate_uhd: props.defaultBitrateLimits.uhd,
    max_bitrate_fhd: props.defaultBitrateLimits.fhd,
    max_bitrate_hd: props.defaultBitrateLimits.hd,
    max_bitrate_sd: props.defaultBitrateLimits.sd,
    hardware_encoder: null as string | null,
    stereo_bitrate: 160,
    audio_mode: 'universal' as AudioModeValue,
    keep_main_audio_only: false,
    drop_commentary: false,
    drop_accessibility: false,
    audio_language_mode: 'all' as AudioLanguageModeValue,
    audio_languages: [] as string[],
    subtitle_mode: 'embedded' as SubtitleModeValue,
    keep_main_subtitle_only: false,
    subtitle_language_mode: 'all' as SubtitleLanguageModeValue,
    subtitle_languages: [] as string[],
    burn_forced_image_subtitles: false,
    drop_ass_subtitles: true,
    fix_language_tags: false,
    arr_tags: [] as string[],
});

const subtitleModeOptions = computed<
    {
        value: SubtitleModeValue;
        title: string;
        useCase: string;
        description: string;
    }[]
>(() => [
    {
        value: 'embedded',
        title: 'Keep embedded',
        useCase: 'Best for single-file libraries',
        description:
            form.container === 'mkv'
                ? 'Keeps all subtitles inside the MKV, including image subtitles (PGS/VobSub) and styled ASS.'
                : 'Keeps text subtitles inside the MP4 as plain text.',
    },
    {
        value: 'external',
        title: 'Save as separate files',
        useCase: 'Best for Bazarr, Jellyfin & styled anime subs',
        description:
            'Saves text subtitles (.srt, .ass, .vtt) next to the video with styling intact — named for Jellyfin, Plex & Bazarr (never overwrites existing files) — and removes the embedded copy.',
    },
    {
        value: 'remove',
        title: 'Remove all',
        useCase: 'Best if you download subtitles separately',
        description: 'Strips all embedded subtitles from the file.',
    },
]);

const videoCodecLabels: Record<VideoCodecValue, string> = {
    h264: 'H.264',
    h264_hevc: 'H.264 / H.265',
    hevc: 'H.265 only',
    h264_hevc_av1: 'H.264 / H.265 / AV1',
    av1: 'AV1 only',
};

const videoCodecBadges: Partial<Record<VideoCodecValue, string>> = {
    h264_hevc: 'H.265',
    hevc: 'H.265 only',
    h264_hevc_av1: 'AV1',
    av1: 'AV1 only',
};

const targetCodec = computed<'h264' | 'hevc' | 'av1'>(() => {
    if (form.video_codec === 'h264') {
        return 'h264';
    }

    return ['hevc', 'h264_hevc'].includes(form.video_codec) ? 'hevc' : 'av1';
});

const targetCodecLabel = computed(
    () => ({ h264: 'H.264', hevc: 'H.265', av1: 'AV1' })[targetCodec.value],
);

const allowsHdr = computed(() => targetCodec.value !== 'h264');

const keepsHdr = computed(() => allowsHdr.value && form.hdr_mode === 'keep');

const usesTargetBitrate = computed(
    () => form.target_bitrate && targetCodec.value === 'h264',
);

const offersTargetBitrate = computed(
    () => showAdvancedSettings.value || form.target_bitrate,
);

const usesSmartQuality = computed(
    () => form.smart_quality && !keepsHdr.value && !usesTargetBitrate.value,
);

const usesFixedCrf = computed(
    () => !usesSmartQuality.value && !usesTargetBitrate.value,
);

const usesPerSceneQuality = computed(
    () => usesSmartQuality.value && form.per_scene_quality,
);

const canUseCloud = computed(() => props.usesCloud || form.cloud_encoding);

const offersPerSceneQuality = computed(
    () => showAdvancedSettings.value || usesPerSceneQuality.value,
);

type QualityMode = 'smart' | 'fixed' | 'bitrate' | 'scene';

const qualityMode = computed<QualityMode>(() => {
    if (usesTargetBitrate.value) {
        return 'bitrate';
    }

    if (usesPerSceneQuality.value) {
        return 'scene';
    }

    return usesSmartQuality.value ? 'smart' : 'fixed';
});

const qualityModeOptions = computed(() => {
    const hdrReason = keepsHdr.value
        ? "Not available while this profile keeps HDR, because quality can't be measured reliably on HDR video."
        : null;

    const options: {
        value: QualityMode;
        title: string;
        useCase: string;
        description: string;
        unavailable: string | null;
        isAdvanced: boolean;
        offered: boolean;
    }[] = [
        {
            value: 'smart',
            title: 'Smart Quality (recommended)',
            useCase: 'Best for most libraries',
            description:
                'Tests short samples of each video and picks the smallest file that still looks good.',
            unavailable: hdrReason,
            isAdvanced: false,
            offered: true,
        },
        {
            value: 'fixed',
            title: 'Fixed CRF',
            useCase: 'Best if you know which CRF you want',
            description: 'Uses the same number for every video.',
            unavailable: null,
            isAdvanced: false,
            offered: true,
        },
        {
            value: 'bitrate',
            title: 'Target Bitrate',
            useCase: 'Best for predictable file sizes',
            description: 'Aims for the same average bitrate in every video.',
            unavailable: allowsHdr.value
                ? 'Only available when the video codec is H.264.'
                : null,
            isAdvanced: true,
            offered: offersTargetBitrate.value,
        },
        {
            value: 'scene',
            title: 'Per-Scene (experimental)',
            useCase: "Best quality, if time doesn't matter",
            description: 'Tests every scene separately. Very slow.',
            unavailable: hdrReason,
            isAdvanced: true,
            offered: offersPerSceneQuality.value,
        },
    ];

    return options.filter((option) => option.offered);
});

function chooseQualityMode(mode: QualityMode): void {
    form.smart_quality = mode === 'smart' || mode === 'scene';
    form.per_scene_quality = mode === 'scene';
    form.target_bitrate = mode === 'bitrate';
}

type BitrateField =
    | 'max_bitrate_uhd'
    | 'max_bitrate_fhd'
    | 'max_bitrate_hd'
    | 'max_bitrate_sd';

type BitrateTier = {
    label: string;
    limit: keyof BitrateLimits;
    field: BitrateField;
    aboveLongSide: number;
    aboveShortSide: number;
};

function bitrateTiersUpTo(
    maxLongSide: number | null,
    maxShortSide: number | null,
): BitrateTier[] {
    const longSide = maxLongSide ?? Infinity;
    const shortSide = maxShortSide ?? Infinity;
    const tiers: BitrateTier[] = [
        {
            label: '4K',
            limit: 'uhd',
            field: 'max_bitrate_uhd',
            aboveLongSide: 1920,
            aboveShortSide: 1080,
        },
        {
            label: '1080p',
            limit: 'fhd',
            field: 'max_bitrate_fhd',
            aboveLongSide: 1280,
            aboveShortSide: 720,
        },
        {
            label: '720p',
            limit: 'hd',
            field: 'max_bitrate_hd',
            aboveLongSide: 720,
            aboveShortSide: 576,
        },
        {
            label: 'SD',
            limit: 'sd',
            field: 'max_bitrate_sd',
            aboveLongSide: 0,
            aboveShortSide: 0,
        },
    ];

    return tiers.filter(
        (tier) =>
            longSide > tier.aboveLongSide || shortSide > tier.aboveShortSide,
    );
}

const allBitrateTiers = bitrateTiersUpTo(null, null);

const targetBitrateTiers = computed(() =>
    bitrateTiersUpTo(form.max_long_side, form.max_short_side),
);

function qualitySummary(profile: ProfileItem): string {
    if (profile.targetBitrate) {
        const [highestTier] = bitrateTiersUpTo(
            profile.maxLongSide,
            profile.maxShortSide,
        );

        return `${profile.bitrateLimits[highestTier.limit]} kb/s`;
    }

    if (profile.smartQuality) {
        return `${profile.perSceneQuality ? 'Per-scene' : 'Smart'} ${profile.smartQualityTarget}/100`;
    }

    return `CRF ${profile.videoCrf}`;
}

function sizeForTwoHours(kilobitsPerSecond: number): string | null {
    if (!(kilobitsPerSecond > 0)) {
        return null;
    }

    const gigabytes = (kilobitsPerSecond * 7200) / 8 / 1_000_000;

    return `About ${Number(gigabytes.toFixed(1))} GB per 2 hours`;
}

const USE_GLOBAL_SETTING = 'global';
const PROCESSOR = 'none';

const hardwareEncoderChoice = computed<string>({
    get: () => form.hardware_encoder ?? USE_GLOBAL_SETTING,
    set: (value) => {
        form.hardware_encoder = value === USE_GLOBAL_SETTING ? null : value;
    },
});

const effectiveHardwareEncoder = computed(
    () => form.hardware_encoder ?? props.globalHardwareEncoder,
);

const selectedHardwareEncoder = computed(() =>
    props.hardwareEncoders.find(
        (option) => option.value === form.hardware_encoder,
    ),
);

function hardwareEncoderLabel(value: string): string {
    return (
        props.hardwareEncoders.find((option) => option.value === value)
            ?.label ?? 'None (processor)'
    );
}

const presetHelpText = computed(() => {
    if (effectiveHardwareEncoder.value.startsWith('vaapi:')) {
        return 'Your graphics card has no speed setting. This only counts when Cidarr uses the processor.';
    }

    if (encodesOnCard.value) {
        return 'Slower presets keep more detail at the same file size. The times and sizes in this list are for the processor.';
    }

    if (usesTargetBitrate.value) {
        return 'Slower presets keep more detail at the same file size.';
    }

    if (targetCodec.value === 'av1') {
        return 'Slower presets compress a little better at the same quality. The numbers are the presets of SVT-AV1, the AV1 encoder, which is much faster than x265 at the same speed.';
    }

    return `Slower ${targetCodec.value === 'hevc' ? 'H.265 (x265)' : 'H.264 (x264)'} presets compress better at the same quality — slow makes files roughly 10% smaller than medium.`;
});

const presetLabels = computed<Record<string, string>>(() => ({
    ultrafast: 'Ultrafast — fastest encode, much larger files',
    superfast: 'Superfast — very fast, larger files',
    veryfast: 'Very fast — fast, slightly larger files',
    faster: 'Faster — quick with mild size increase',
    fast: 'Fast — quicker than medium, near-identical size',
    medium: 'Medium — balanced speed and size (recommended)',
    ...{
        h264: {
            slow: 'Slow — ~10% smaller files, ~2× slower',
            slower: 'Slower — modest extra savings, much slower',
            veryslow: 'Very slow — tiny extra savings, extremely slow',
        },
        hevc: {
            slow: 'Slow — ~10% smaller files, ~2–3× slower on H.265',
            slower: 'Slower — small extra savings, very heavy on H.265 CPU',
            veryslow:
                'Very slow — diminishing returns, extremely slow on H.265',
        },
        av1: {
            slow: 'Slow — slightly smaller files, a bit slower',
            slower: 'Slower — small extra savings, ~1.5× slower than medium',
            veryslow: 'Very slow — tiny extra savings, much slower',
        },
    }[targetCodec.value],
}));

const encodesOnCard = computed(
    () => effectiveHardwareEncoder.value !== PROCESSOR,
);

function presetLabel(preset: string): string {
    const label = presetLabels.value[preset] ?? preset;
    const svtAv1Preset = props.svtAv1Presets[preset];

    return targetCodec.value === 'av1' && svtAv1Preset !== undefined
        ? label.replace(' — ', ` (preset ${svtAv1Preset}) — `)
        : label;
}

const lowestAutomaticCrf = computed(() =>
    encodesOnCard.value
        ? props.smartQualityCrfLimits.hardwareMinimum
        : props.smartQualityCrfLimits.processorMinimum,
);

const highestAutomaticCrf = computed(() =>
    targetCodec.value === 'av1'
        ? props.smartQualityCrfLimits.av1Maximum
        : props.smartQualityCrfLimits.maximum,
);

const highestCrf = computed(() => (targetCodec.value === 'av1' ? 63 : 51));

const crfGuide = computed(
    () =>
        ({
            h264: {
                usual: '18–23',
                suggested: 22,
                low: lowestAutomaticCrf.value,
                high: 28,
                comparison: null,
            },
            hevc: {
                usual: '20–25',
                suggested: 24,
                low: lowestAutomaticCrf.value + 2,
                high: 30,
                comparison:
                    'That is about 2 higher than for H.264 at a similar quality.',
            },
            av1: {
                usual: '25–35',
                suggested: 30,
                low: lowestAutomaticCrf.value + 2,
                high: 38,
                comparison:
                    'AV1 uses a longer scale than H.264 and H.265, so its numbers are higher at a similar quality.',
            },
        })[targetCodec.value],
);

const crfHelpText = computed(() =>
    [
        `Constant Rate Factor (1–${highestCrf.value}). Lower numbers keep more detail and make larger files.`,
        `For ${targetCodecLabel.value}, ${crfGuide.value.usual} suits most videos, and ${crfGuide.value.suggested} is a good start.`,
        crfGuide.value.comparison,
        encodesOnCard.value
            ? 'A graphics card often needs a lower number for the same quality.'
            : null,
    ]
        .filter(Boolean)
        .join(' '),
);

const crfWarning = computed(() => {
    if (!usesFixedCrf.value || !form.video_crf) {
        return null;
    }

    if (form.video_crf <= crfGuide.value.low) {
        return `CRF ${form.video_crf} is very low for ${targetCodecLabel.value}. Files can become larger than the original with little visible benefit.`;
    }

    if (form.video_crf >= crfGuide.value.high) {
        return `CRF ${form.video_crf} is high for ${targetCodecLabel.value}. Dark or fast-moving scenes can show visible blocks or banding.`;
    }

    return null;
});

const offersCrfRange = computed(
    () =>
        !usesPerSceneQuality.value &&
        (showAdvancedSettings.value ||
            Boolean(form.smart_quality_min_crf) ||
            Boolean(form.smart_quality_max_crf)),
);

const crfRangeWarnings = computed(() => {
    const warnings: string[] = [];

    if (
        form.smart_quality_min_crf &&
        form.smart_quality_min_crf < lowestAutomaticCrf.value
    ) {
        warnings.push(
            `With a minimum below ${lowestAutomaticCrf.value}, a video that can't reach your target can become much larger than the original.`,
        );
    }

    if (
        form.smart_quality_max_crf &&
        form.smart_quality_max_crf > crfGuide.value.high + 2
    ) {
        warnings.push(
            `A maximum above ${crfGuide.value.high + 2} is high for ${targetCodecLabel.value}. The samples can reach your target while dark or fast-moving scenes elsewhere show visible blocks or banding.`,
        );
    }

    return warnings;
});

const presetWarning = computed(() => {
    if (encodesOnCard.value) {
        return null;
    }

    if (form.video_preset === 'veryslow') {
        if (targetCodec.value === 'hevc') {
            return usesSmartQuality.value
                ? 'Very slow on H.265 (x265) can take 5–10× longer than medium for only a few percent smaller files, and Smart Quality sampling will also take several minutes per file. Slow is usually a much better trade-off.'
                : 'Very slow on H.265 (x265) can take 5–10× longer than medium for only a few percent smaller files. Slow is usually a much better trade-off.';
        }

        return usesSmartQuality.value
            ? 'Very slow takes significantly longer than slow for only a few percent smaller files, and also slows down Smart Quality sampling.'
            : 'Very slow takes significantly longer than slow for only a few percent smaller files. Slow or slower is usually a better trade-off.';
    }

    if (form.video_preset === 'slower' && targetCodec.value === 'hevc') {
        return usesSmartQuality.value
            ? 'Slower on H.265 (x265) is very CPU-intensive and makes Smart Quality sampling noticeably slower. Slow usually gives almost the same size in half the time.'
            : 'Slower on H.265 (x265) is very CPU-intensive. Slow usually gives almost the same size in half the time.';
    }

    return null;
});

const convertsOlderCodecs = computed<boolean>({
    get: () => ['hevc', 'av1'].includes(form.video_codec),
    set: (value) => {
        if (targetCodec.value === 'av1') {
            changeVideoCodec(value ? 'av1' : 'h264_hevc_av1');
        } else {
            changeVideoCodec(value ? 'hevc' : 'h264_hevc');
        }
    },
});

function changeVideoCodec(codec: VideoCodecValue): void {
    const usesSuggestedCrf = form.video_crf === crfGuide.value.suggested;

    form.video_codec = codec;

    if (usesSuggestedCrf) {
        form.video_crf = crfGuide.value.suggested;
    }
}

function selectTargetCodec(codec: 'h264' | 'hevc' | 'av1'): void {
    if (codec === targetCodec.value) {
        return;
    }

    if (codec === 'h264') {
        changeVideoCodec('h264');
        form.hdr_mode = 'tonemap';
        form.convert_dv_profile_5 = false;

        return;
    }

    changeVideoCodec(codec === 'hevc' ? 'h264_hevc' : 'h264_hevc_av1');
}

const burnInNotNeeded = computed(
    () => form.container === 'mkv' && form.subtitle_mode === 'embedded',
);

const languageLabelMap = computed(() => {
    const map: Record<string, string> = {};

    for (const option of props.languageOptions) {
        map[option.code] = option.label;
    }

    return map;
});

function formatLanguages(codes: string[]): string {
    return codes
        .map((code) => languageLabelMap.value[code] ?? code.toUpperCase())
        .join(', ');
}

const tagsUsedByOtherProfiles = computed<Record<string, string>>(() => {
    const map: Record<string, string> = {};

    for (const profile of props.profiles) {
        if (editing.value && profile.id === editing.value.id) {
            continue;
        }

        for (const tag of profile.arrTags) {
            map[tag] = profile.name;
        }
    }

    return map;
});

const deleteBlockedReason = computed(() => {
    if (!editing.value) {
        return undefined;
    }

    if (editing.value.isDefault) {
        return 'Set another profile as default before deleting this one.';
    }

    const parts: string[] = [];

    if (editing.value.moviesCount > 0) {
        parts.push(
            `${editing.value.moviesCount} ${editing.value.moviesCount === 1 ? 'movie' : 'movies'}`,
        );
    }

    if (editing.value.seriesCount > 0) {
        parts.push(`${editing.value.seriesCount} series`);
    }

    if (parts.length > 0) {
        return `Assigned to ${parts.join(' and ')}. Reassign them before deleting.`;
    }

    return undefined;
});

const computedLevel = computed(() => {
    const exceedsFullHd =
        form.max_long_side === null ||
        form.max_short_side === null ||
        form.max_long_side > 1920 ||
        form.max_short_side > 1080;
    const exceeds30Fps =
        form.max_frame_rate === null || form.max_frame_rate > 30;

    if (exceedsFullHd) {
        return exceeds30Fps ? '5.2' : '5.1';
    }

    return exceeds30Fps ? '4.2' : '4.1';
});

const resolutionHelpText = computed(() =>
    showAdvancedSettings.value && form.video_codec !== 'av1'
        ? `Videos above this size are scaled down. Resulting ${allowsHdr.value ? 'H.265 / H.264' : 'H.264'} ceiling: Level ${computedLevel.value}.`
        : 'Videos above this size are scaled down.',
);

const enforcesBitrate = computed(
    () =>
        form.enforce_max_bitrate &&
        (usesTargetBitrate.value || form.limit_max_bitrate),
);

const videoOutcomePreview = computed(() => {
    const keptCodecs = {
        h264: 'H.264',
        hevc: 'H.265',
        h264_hevc: 'H.264 and H.265',
        h264_hevc_av1: 'H.264, H.265 and AV1',
        av1: 'AV1',
    }[form.video_codec];
    const [highestTier] = targetBitrateTiers.value;
    const size =
        form.max_long_side === null || form.max_short_side === null
            ? null
            : highestTier.label;
    const frameRate =
        form.max_frame_rate === null ? null : `${form.max_frame_rate} fps`;
    const limits = [size, frameRate].filter(Boolean).join(' and ');
    const bitrateName = usesTargetBitrate.value
        ? 'target bitrate'
        : 'peak bitrate limit';
    const highestBitrate = Number(form[highestTier.field]);
    const bitrateCondition = enforcesBitrate.value
        ? `, and only below your ${bitrateName}${highestBitrate > 0 ? ` (${highestBitrate.toLocaleString('en-US')} kb/s for ${highestTier.label})` : ''}`
        : '';
    const quality = {
        smart: 'with Smart Quality',
        scene: 'with Per-Scene quality',
        bitrate: 'at your target bitrate',
        fixed: `at CRF ${form.video_crf}`,
    }[qualityMode.value];
    const peakLimit =
        form.limit_max_bitrate &&
        !usesTargetBitrate.value &&
        !enforcesBitrate.value
            ? ' and within your peak bitrate limit'
            : '';
    const hdr = !keepsHdr.value
        ? 'HDR and Dolby Vision become SDR.'
        : `HDR is kept. Dolby Vision is kept too, but becomes HDR10 when the video has to be converted.${form.convert_dv_profile_5 ? ' Dolby Vision Profile 5 always becomes SDR.' : ''}`;

    return `Result: Only ${keptCodecs} videos${limits ? ` up to ${limits}` : ''} stay as they are${bitrateCondition}. Everything else is converted to ${targetCodecLabel.value} ${quality}${peakLimit}. ${hdr}`;
});

const liveSummary = computed(() => {
    const res =
        form.max_long_side === null || form.max_short_side === null
            ? 'Original res'
            : form.max_long_side === 3840
              ? '≤ 4K'
              : form.max_long_side === 1920
                ? '≤ 1080p'
                : '≤ 720p';
    const fps =
        form.max_frame_rate === null
            ? 'Original fps'
            : `${form.max_frame_rate} fps`;

    const audio =
        form.audio_mode === 'copy'
            ? form.container === 'mkv'
                ? 'Audio copy (100%)'
                : 'Audio copy (MP4-safe)'
            : form.audio_mode === 'stereo_only'
              ? 'Stereo only'
              : 'AAC stereo + surround';

    const extras: string[] = [];

    if (form.keep_main_audio_only) {
        extras.push(
            form.audio_mode === 'universal'
                ? 'main track only'
                : '1 track/lang',
        );
    } else {
        if (form.drop_commentary) {
            extras.push('no commentary');
        }

        if (form.drop_accessibility) {
            extras.push('no accessibility');
        }
    }

    if (
        form.audio_language_mode === 'keep' &&
        form.audio_languages.length > 0
    ) {
        extras.push(`keep ${formatLanguages(form.audio_languages)}`);
    } else if (
        form.audio_language_mode === 'skip' &&
        form.audio_languages.length > 0
    ) {
        extras.push(`skip ${formatLanguages(form.audio_languages)}`);
    }

    const subtitleParts: string[] = [];

    if (form.subtitle_mode === 'external') {
        subtitleParts.push('External subs');
    } else if (form.subtitle_mode === 'remove') {
        subtitleParts.push('No subs');
    }

    if (form.subtitle_mode !== 'remove') {
        if (form.keep_main_subtitle_only) {
            subtitleParts.push('1 sub/lang');
        }

        if (form.burn_forced_image_subtitles && !burnInNotNeeded.value) {
            subtitleParts.push('burn forced');
        }

        if (
            form.container === 'mp4' &&
            form.subtitle_mode === 'embedded' &&
            !form.drop_ass_subtitles
        ) {
            subtitleParts.push('keep ASS as text');
        }

        if (
            form.subtitle_language_mode === 'keep' &&
            form.subtitle_languages.length > 0
        ) {
            subtitleParts.push(
                `keep ${formatLanguages(form.subtitle_languages)} subs`,
            );
        } else if (
            form.subtitle_language_mode === 'skip' &&
            form.subtitle_languages.length > 0
        ) {
            subtitleParts.push(
                `skip ${formatLanguages(form.subtitle_languages)} subs`,
            );
        }
    }

    const codecLabel = videoCodecLabels[form.video_codec];
    const hdrLabel =
        allowsHdr.value && form.hdr_mode === 'keep' ? ' · HDR / DV' : '';

    const qualityLabel = usesTargetBitrate.value
        ? `${form[targetBitrateTiers.value[0].field]} kb/s (${form.video_preset})`
        : usesSmartQuality.value
          ? `${usesPerSceneQuality.value ? 'Per-scene' : 'Smart'} ${form.smart_quality_target}/100 (${form.video_preset})`
          : `CRF ${form.video_crf} (${form.video_preset})`;

    const summaryParts = [
        form.container.toUpperCase(),
        `${codecLabel} ${res} @ ${fps}${hdrLabel}`,
        qualityLabel,
        extras.length > 0 ? `${audio} · ${extras.join(', ')}` : audio,
    ];

    if (subtitleParts.length > 0) {
        summaryParts.push(subtitleParts.join(', '));
    }

    return summaryParts.join(' · ');
});

function describeLanguages(
    mode: AudioLanguageModeValue | SubtitleLanguageModeValue,
    codes: string[],
): string {
    if (mode === 'all' || codes.length === 0) {
        return 'every language';
    }

    const languages = new Intl.ListFormat('en-GB').format(
        codes.map((code) => formatLanguages([code])),
    );

    return mode === 'keep' ? languages : `every language except ${languages}`;
}

const subtitleOutcomePreview = computed(() => {
    if (form.subtitle_mode === 'remove') {
        return 'Result: Removes all subtitles from the file.';
    }

    const languages = describeLanguages(
        form.subtitle_language_mode,
        form.subtitle_languages,
    );
    const container = form.container.toUpperCase();

    if (form.subtitle_mode === 'embedded' && form.container === 'mkv') {
        return form.keep_main_subtitle_only
            ? `Result: Keeps only the main subtitle track for ${languages} inside the MKV, plus forced subtitles.`
            : `Result: Keeps all subtitles for ${languages} inside the MKV.`;
    }

    const textSubtitles = form.keep_main_subtitle_only
        ? `only the main text subtitle for ${languages}, plus forced subtitles,`
        : `text subtitles for ${languages}`;
    const burnedSubtitles =
        'If the video has to be converted, a forced image subtitle is burned into the picture. Other image subtitles are dropped.';

    if (form.subtitle_mode === 'external') {
        return `Result: Saves ${textSubtitles} as separate files next to the video. No subtitles stay inside the ${container}. ${form.burn_forced_image_subtitles ? burnedSubtitles : 'Image subtitles are dropped.'}`;
    }

    const otherSubtitles = form.burn_forced_image_subtitles
        ? `${form.drop_ass_subtitles ? 'ASS/SSA subtitles are dropped.' : 'ASS/SSA subtitles lose their styling.'} ${burnedSubtitles}`
        : form.drop_ass_subtitles
          ? 'ASS/SSA and image subtitles are dropped.'
          : 'ASS/SSA subtitles lose their styling, and image subtitles are dropped.';

    return `Result: Keeps ${textSubtitles} inside the MP4 as plain text. ${otherSubtitles}`;
});

const audioOutcomePreview = computed(() => {
    const languages = describeLanguages(
        form.audio_language_mode,
        form.audio_languages,
    );
    const mainOnly = form.keep_main_audio_only;
    const each =
        form.audio_language_mode === 'keep' && form.audio_languages.length > 1
            ? ' each'
            : '';
    const surround =
        'Surround in formats like DTS and TrueHD is converted to AC-3.';

    const kept = {
        universal: mainOnly
            ? `Keeps only the main audio track for ${languages}, plus an AAC stereo version of it. ${surround}`
            : `Keeps the audio for ${languages}, and adds an AAC stereo track where there is none. ${surround}`,
        stereo_only: mainOnly
            ? `Keeps only one AAC stereo track${each} for ${languages}.`
            : `Keeps only stereo audio for ${languages}, and makes an AAC stereo track where there is none.`,
        copy: `Copies ${mainOnly ? 'only the main audio track' : 'all audio'} for ${languages} unchanged.${form.container === 'mp4' ? " Formats that don't fit in MP4, like DTS and TrueHD, are converted." : ''}`,
    }[form.audio_mode];

    const dropped = [
        form.audio_mode === 'stereo_only' ? 'surround' : null,
        mainOnly || form.drop_commentary ? 'commentary' : null,
        mainOnly || form.drop_accessibility ? 'accessibility' : null,
        mainOnly ? 'duplicate' : null,
    ].filter((kind) => kind !== null);
    const droppedTracks =
        dropped.length > 0
            ? ` Drops ${new Intl.ListFormat('en-GB').format(dropped)} tracks.`
            : '';

    return `Result: ${kept}${droppedTracks}`;
});

const tabHasErrors = computed<Record<ModalTab, boolean>>(() => {
    const keys = Object.keys(form.errors);

    return {
        general: keys.some((key) =>
            generalErrorFields.some(
                (field) => key === field || key.startsWith(`${field}.`),
            ),
        ),
        video: keys.some((key) => videoErrorFields.includes(key)),
        audio: keys.some((key) =>
            audioErrorFields.some(
                (field) => key === field || key.startsWith(`${field}.`),
            ),
        ),
        subtitles: keys.some((key) =>
            subtitleErrorFields.some(
                (field) => key === field || key.startsWith(`${field}.`),
            ),
        ),
    };
});

function resolutionFromProfile(profile: ProfileItem): ResolutionChoice {
    if (profile.maxLongSide === null || profile.maxShortSide === null) {
        return 'unlimited';
    }

    if (profile.maxLongSide <= 1280 && profile.maxShortSide <= 720) {
        return '720p';
    }

    if (profile.maxLongSide <= 1920 && profile.maxShortSide <= 1080) {
        return '1080p';
    }

    return '4k';
}

function frameRateFromProfile(profile: ProfileItem): FrameRateChoice {
    if (profile.maxFrameRate === null) {
        return 'unlimited';
    }

    return profile.maxFrameRate <= 30 ? '30' : '60';
}

function applyResolutionChoice(value: string): void {
    const match = resolutionOptions.find((option) => option.value === value);

    if (!match) {
        return;
    }

    resolutionChoice.value = match.value;
    form.max_long_side = match.longSide;
    form.max_short_side = match.shortSide;
}

function applyFrameRateChoice(value: string): void {
    const match = frameRateOptions.find((option) => option.value === value);

    if (!match) {
        return;
    }

    frameRateChoice.value = match.value;
    form.max_frame_rate = match.fps;
}

function populateFromProfile(profile: ProfileItem, cloned = false): void {
    form.clearErrors();
    activeTab.value = 'general';
    form.name = cloned ? `${profile.name} (Copy)` : profile.name;
    form.is_default = cloned ? false : profile.isDefault;
    form.container = profile.container;
    form.video_codec = profile.videoCodec;
    form.ten_bit = targetCodec.value !== 'hevc' || profile.tenBit;
    form.hdr_mode = profile.hdrMode;
    form.convert_dv_profile_5 = profile.convertDvProfile5;
    form.max_long_side = profile.maxLongSide;
    form.max_short_side = profile.maxShortSide;
    form.max_frame_rate = profile.maxFrameRate;
    form.video_preset = profile.videoPreset;
    form.video_crf = profile.videoCrf;
    form.smart_quality = profile.smartQuality;
    form.smart_quality_target = profile.smartQualityTarget;
    form.smart_quality_min_crf = profile.smartQualityMinCrf ?? '';
    form.smart_quality_max_crf = profile.smartQualityMaxCrf ?? '';
    form.per_scene_quality = profile.perSceneQuality;
    form.cloud_encoding = profile.cloudEncoding;
    form.target_bitrate = profile.targetBitrate;
    form.limit_max_bitrate = profile.limitMaxBitrate;
    form.enforce_max_bitrate = profile.enforceMaxBitrate;
    form.max_bitrate_uhd = profile.bitrateLimits.uhd;
    form.max_bitrate_fhd = profile.bitrateLimits.fhd;
    form.max_bitrate_hd = profile.bitrateLimits.hd;
    form.max_bitrate_sd = profile.bitrateLimits.sd;
    form.hardware_encoder = profile.hardwareEncoder;
    form.stereo_bitrate = profile.stereoBitrate;
    form.audio_mode = profile.audioMode;
    form.keep_main_audio_only = profile.keepMainAudioOnly;
    form.drop_commentary = profile.dropCommentary;
    form.drop_accessibility = profile.dropAccessibility;
    form.audio_language_mode = profile.audioLanguageMode;
    form.audio_languages = [...profile.audioLanguages];
    form.subtitle_mode = profile.subtitleMode;
    form.keep_main_subtitle_only = profile.keepMainSubtitleOnly;
    form.subtitle_language_mode = profile.subtitleLanguageMode;
    form.subtitle_languages = [...profile.subtitleLanguages];
    form.burn_forced_image_subtitles = profile.burnForcedImageSubtitles;
    form.drop_ass_subtitles = profile.dropAssSubtitles;
    form.fix_language_tags = profile.fixLanguageTags;
    form.arr_tags = cloned ? [] : [...profile.arrTags];
    resolutionChoice.value = resolutionFromProfile(profile);
    frameRateChoice.value = frameRateFromProfile(profile);
}

function openAdd(): void {
    editing.value = null;
    form.clearErrors();
    activeTab.value = 'general';
    form.name = '';
    form.is_default = false;
    form.container = 'mp4';
    form.video_codec = 'h264';
    form.ten_bit = true;
    form.hdr_mode = 'tonemap';
    form.convert_dv_profile_5 = false;
    form.max_long_side = 1920;
    form.max_short_side = 1080;
    form.max_frame_rate = 30;
    form.video_preset = 'medium';
    form.video_crf = 22;
    form.smart_quality = true;
    form.smart_quality_target = 95;
    form.smart_quality_min_crf = '';
    form.smart_quality_max_crf = '';
    form.per_scene_quality = false;
    form.cloud_encoding = false;
    form.target_bitrate = false;
    form.limit_max_bitrate = false;
    form.enforce_max_bitrate = false;
    form.max_bitrate_uhd = props.defaultBitrateLimits.uhd;
    form.max_bitrate_fhd = props.defaultBitrateLimits.fhd;
    form.max_bitrate_hd = props.defaultBitrateLimits.hd;
    form.max_bitrate_sd = props.defaultBitrateLimits.sd;
    form.hardware_encoder = null;
    form.stereo_bitrate = 160;
    form.audio_mode = 'universal';
    form.keep_main_audio_only = false;
    form.drop_commentary = false;
    form.drop_accessibility = false;
    form.audio_language_mode = 'all';
    form.audio_languages = [];
    form.subtitle_mode = 'embedded';
    form.keep_main_subtitle_only = false;
    form.subtitle_language_mode = 'all';
    form.subtitle_languages = [];
    form.burn_forced_image_subtitles = false;
    form.drop_ass_subtitles = true;
    form.fix_language_tags = false;
    form.arr_tags = [];
    resolutionChoice.value = '1080p';
    frameRateChoice.value = '30';
    isModalOpen.value = true;
}

function openEdit(profile: ProfileItem): void {
    editing.value = profile;
    populateFromProfile(profile, false);
    isModalOpen.value = true;
}

function openClone(profile: ProfileItem): void {
    editing.value = null;
    populateFromProfile(profile, true);
    isModalOpen.value = true;
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            isModalOpen.value = false;
        },
        onError: (errors: Record<string, string>) => {
            if (advancedErrorFields.some((field) => field in errors)) {
                showAdvancedSettings.value = true;
            }

            if (tabHasErrors.value.general) {
                activeTab.value = 'general';
            } else if (tabHasErrors.value.video) {
                activeTab.value = 'video';
            } else if (tabHasErrors.value.audio) {
                activeTab.value = 'audio';
            } else if (tabHasErrors.value.subtitles) {
                activeTab.value = 'subtitles';
            }
        },
    };

    if (editing.value) {
        form.put(ProfileController.update.url(editing.value.id), options);
    } else {
        form.post(ProfileController.store.url(), options);
    }
}

function confirmDelete(): void {
    if (!editing.value || deleting.value) {
        return;
    }

    deleting.value = true;

    router.delete(ProfileController.destroy.url(editing.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            isDeleteConfirmOpen.value = false;
            isModalOpen.value = false;
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
}

function confirmResetProfile(): void {
    if (!editing.value || resetting.value) {
        return;
    }

    resetting.value = true;

    router.post(
        ResetProfileController.url(editing.value.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                isResetConfirmOpen.value = false;
                isModalOpen.value = false;
            },
            onFinish: () => {
                resetting.value = false;
            },
        },
    );
}

function confirmRestoreAll(): void {
    if (restoringAll.value) {
        return;
    }

    restoringAll.value = true;

    router.post(
        RestoreDefaultProfilesController.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                isRestoreAllConfirmOpen.value = false;
            },
            onFinish: () => {
                restoringAll.value = false;
            },
        },
    );
}

function resolutionLabel(profile: ProfileItem): string {
    if (profile.maxLongSide === null || profile.maxShortSide === null) {
        return 'Original res';
    }

    if (profile.maxLongSide === 3840 && profile.maxShortSide === 2160) {
        return '≤ 4K';
    }

    if (profile.maxLongSide === 1920 && profile.maxShortSide === 1080) {
        return '≤ 1080p';
    }

    if (profile.maxLongSide === 1280 && profile.maxShortSide === 720) {
        return '≤ 720p';
    }

    return `≤ ${profile.maxLongSide}×${profile.maxShortSide}`;
}

function frameRateLabel(profile: ProfileItem): string {
    if (profile.maxFrameRate === null) {
        return 'Original fps';
    }

    return `≤ ${profile.maxFrameRate} fps`;
}

const builtInDescriptions: Record<string, string> = {
    universal:
        'Plays on almost every device, browser, phone and older TV — H.264 MP4 up to 1080p SDR with Smart Quality (95/100 auto-CRF) and a default AAC stereo track.',
    modern_tv:
        'For 4K smart TVs, Android TV, Shield and modern receivers — keeps 4K, 60 fps, H.265, HDR / Dolby Vision, lossless audio and Blu-ray / ASS subtitles untouched in MKV, and re-encodes at CRF 24 only when needed.',
    space_saver:
        'Shrinks library size with H.265 (converting H.264 too), Smart Quality (93/100 auto-CRF, slow preset) and a single stereo track per language.',
    yify: 'Classic compact YIFY / YTS style — H.264 MP4 at about 2.25 Mb/s (1080p) / 1.15 Mb/s (720p), 128 kb/s stereo audio and no subtitles. Shrinks bloated files too.',
};

function builtInDescription(profile: ProfileItem): string | null {
    if (!profile.builtinKey) {
        return null;
    }

    return builtInDescriptions[profile.builtinKey] ?? null;
}

function audioBadgeLabel(profile: ProfileItem): string | null {
    if (profile.audioMode === 'stereo_only') {
        return 'Stereo only';
    }

    if (profile.audioMode === 'copy') {
        return 'Audio copy';
    }

    return null;
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Profiles" />

        <PageToolbar>
            <AdvancedSettingsButton />
            <PageToolbarButton
                label="Restore Defaults"
                :icon="faRotateLeft"
                :is-spinning="restoringAll"
                :is-disabled="!hasBuiltInDrift"
                data-test="restore-default-profiles-button"
                @click="isRestoreAllConfirmOpen = true"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet legend="Playback Profiles">
                <p class="mb-4 text-sm text-muted-foreground">
                    Profiles define the container, video, audio, and subtitle
                    rules Cidarr checks and converts files against. You can edit
                    built-in profiles freely and restore their defaults at any
                    time.
                </p>

                <div class="flex flex-wrap gap-2.5">
                    <div
                        v-for="profile in profiles"
                        :key="profile.id"
                        class="group relative flex min-h-[120px] w-full flex-col justify-between rounded-[4px] bg-card p-2.5 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] transition-shadow hover:shadow-[0_0_10px_1px_rgba(0,0,0,0.25)] sm:w-[290px]"
                        :data-test="`profile-card-${profile.id}`"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <button
                                type="button"
                                class="min-w-0 flex-1 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                                :data-test="`edit-profile-${profile.id}`"
                                @click="openEdit(profile)"
                            >
                                <div class="mb-1 truncate text-2xl font-light">
                                    {{ profile.name }}
                                </div>
                                <div
                                    class="mb-2.5 text-xs text-muted-foreground"
                                >
                                    {{ profile.container.toUpperCase() }} ·
                                    {{ videoCodecLabels[profile.videoCodec] }} ·
                                    <template
                                        v-if="profile.videoCodec !== 'av1'"
                                    >
                                        up to L{{
                                            (profile.maxLevel / 10).toFixed(1)
                                        }}
                                        ·
                                    </template>
                                    {{ qualitySummary(profile) }}
                                    ·
                                    {{ profile.videoPreset }}
                                </div>
                            </button>

                            <div class="flex shrink-0 items-center gap-0.5">
                                <div
                                    v-if="builtInDescription(profile)"
                                    class="group/info relative"
                                >
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="size-7 text-muted-foreground hover:text-foreground"
                                        :aria-label="`About ${profile.name}`"
                                        :data-test="`profile-info-${profile.id}`"
                                        @click.stop
                                    >
                                        <FontAwesomeIcon
                                            :icon="faCircleInfo"
                                            class="size-3.5"
                                        />
                                    </Button>
                                    <div
                                        role="tooltip"
                                        class="pointer-events-none absolute top-full right-0 z-50 mt-1 w-64 rounded-md border border-border bg-popover px-2.5 py-2 text-xs leading-snug text-popover-foreground opacity-0 shadow-md transition-opacity group-focus-within/info:opacity-100 group-hover/info:opacity-100"
                                    >
                                        {{ builtInDescription(profile) }}
                                    </div>
                                </div>

                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-7 text-muted-foreground hover:text-foreground"
                                    :aria-label="`Clone ${profile.name}`"
                                    title="Clone Profile"
                                    :data-test="`clone-profile-${profile.id}`"
                                    @click="openClone(profile)"
                                >
                                    <FontAwesomeIcon
                                        :icon="faClone"
                                        class="size-3.5"
                                    />
                                </Button>
                            </div>
                        </div>

                        <button
                            type="button"
                            class="flex flex-wrap gap-1 text-left focus-visible:outline-none"
                            tabindex="-1"
                            @click="openEdit(profile)"
                        >
                            <Badge v-if="profile.isDefault" variant="default">
                                Default
                            </Badge>
                            <Badge
                                v-if="
                                    profile.isBuiltIn && !profile.isCustomized
                                "
                                variant="outline"
                            >
                                Built-in
                            </Badge>
                            <Badge
                                v-else-if="profile.isCustomized"
                                variant="outline"
                                class="border-warning/60 text-warning"
                            >
                                Customized
                            </Badge>
                            <Badge
                                v-if="videoCodecBadges[profile.videoCodec]"
                                variant="secondary"
                            >
                                {{ videoCodecBadges[profile.videoCodec] }}
                            </Badge>
                            <Badge
                                v-if="
                                    profile.videoCodec !== 'h264' &&
                                    profile.hdrMode === 'keep'
                                "
                                variant="secondary"
                            >
                                HDR / DV
                            </Badge>
                            <Badge
                                v-if="
                                    profile.videoCodec !== 'h264' &&
                                    profile.hdrMode === 'keep' &&
                                    profile.convertDvProfile5
                                "
                                variant="outline"
                            >
                                No DV P5
                            </Badge>
                            <Badge variant="secondary">
                                {{ resolutionLabel(profile) }}
                            </Badge>
                            <Badge variant="secondary">
                                {{ frameRateLabel(profile) }}
                            </Badge>
                            <Badge
                                v-if="audioBadgeLabel(profile)"
                                variant="secondary"
                            >
                                {{ audioBadgeLabel(profile) }}
                            </Badge>
                            <Badge
                                v-if="profile.keepMainAudioOnly"
                                variant="outline"
                            >
                                {{
                                    profile.audioMode === 'universal'
                                        ? 'Main track only'
                                        : '1 track / lang'
                                }}
                            </Badge>
                            <template v-else-if="activeTab === 'audio'">
                                <Badge
                                    v-if="profile.dropCommentary"
                                    variant="outline"
                                >
                                    No commentary
                                </Badge>
                                <Badge
                                    v-if="profile.dropAccessibility"
                                    variant="outline"
                                >
                                    No accessibility
                                </Badge>
                            </template>
                            <Badge
                                v-if="
                                    profile.audioLanguageMode !== 'all' &&
                                    profile.audioLanguages.length > 0
                                "
                                variant="outline"
                            >
                                {{
                                    profile.audioLanguageMode === 'keep'
                                        ? 'Keep'
                                        : 'Skip'
                                }}:
                                {{ formatLanguages(profile.audioLanguages) }}
                            </Badge>
                            <Badge
                                v-if="profile.subtitleMode === 'external'"
                                variant="secondary"
                            >
                                External subs
                            </Badge>
                            <Badge
                                v-else-if="profile.subtitleMode === 'remove'"
                                variant="secondary"
                            >
                                No subs
                            </Badge>
                            <Badge
                                v-if="
                                    profile.subtitleMode !== 'remove' &&
                                    profile.keepMainSubtitleOnly
                                "
                                variant="outline"
                            >
                                1 sub / lang
                            </Badge>
                            <Badge
                                v-if="
                                    profile.subtitleMode !== 'remove' &&
                                    profile.subtitleLanguageMode !== 'all' &&
                                    profile.subtitleLanguages.length > 0
                                "
                                variant="outline"
                            >
                                Subs
                                {{
                                    profile.subtitleLanguageMode === 'keep'
                                        ? 'keep'
                                        : 'skip'
                                }}:
                                {{ formatLanguages(profile.subtitleLanguages) }}
                            </Badge>
                            <Badge
                                v-if="
                                    profile.burnForcedImageSubtitles &&
                                    profile.subtitleMode !== 'remove' &&
                                    !(
                                        profile.container === 'mkv' &&
                                        profile.subtitleMode === 'embedded'
                                    )
                                "
                                variant="outline"
                            >
                                Burn forced subs
                            </Badge>
                            <Badge
                                v-if="
                                    profile.container === 'mp4' &&
                                    profile.subtitleMode === 'embedded' &&
                                    !profile.dropAssSubtitles
                                "
                                variant="outline"
                            >
                                Keep ASS as text
                            </Badge>
                            <Badge
                                v-if="profile.fixLanguageTags"
                                variant="outline"
                            >
                                Clean language tags
                            </Badge>
                            <Badge
                                v-if="profile.smartQuality"
                                variant="secondary"
                            >
                                {{
                                    profile.perSceneQuality
                                        ? 'Per-scene quality'
                                        : 'Smart quality'
                                }}
                            </Badge>
                            <Badge
                                v-if="profile.targetBitrate"
                                variant="secondary"
                            >
                                Target bitrate
                            </Badge>
                            <Badge
                                v-if="profile.limitMaxBitrate"
                                variant="outline"
                            >
                                Peak limit
                            </Badge>
                            <Badge
                                v-for="tag in profile.arrTags"
                                :key="tag"
                                variant="outline"
                                class="border-info/50 text-info"
                            >
                                #{{ tag }}
                            </Badge>
                            <Badge
                                v-if="
                                    profile.moviesCount + profile.seriesCount >
                                    0
                                "
                                variant="outline"
                                class="text-muted-foreground"
                            >
                                {{ profile.moviesCount + profile.seriesCount }}
                                assigned
                            </Badge>
                        </button>
                    </div>

                    <button
                        type="button"
                        class="flex min-h-[120px] w-full items-center justify-center rounded-[4px] border-2 border-dashed border-border bg-card text-4xl text-muted-foreground hover:text-emerald-700 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none sm:w-[290px] dark:hover:text-brand"
                        aria-label="Add Profile"
                        data-test="add-profile-button"
                        @click="openAdd"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                    </button>
                </div>
            </FieldSet>
        </PageContentBody>

        <Dialog v-model:open="isModalOpen">
            <DialogContent
                class="flex max-h-[90vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
                data-test="profile-modal"
            >
                <div class="border-b border-border px-6 pt-5 pb-0">
                    <DialogHeader>
                        <DialogTitle>
                            {{
                                editing
                                    ? `Edit Profile - ${editing.name}`
                                    : 'Add Profile'
                            }}
                        </DialogTitle>
                        <DialogDescription class="sr-only">
                            Configure container, video, audio, and subtitle
                            rules for this playback profile.
                        </DialogDescription>
                    </DialogHeader>

                    <div
                        class="mt-3 rounded-md bg-muted/60 px-3 py-2 text-xs text-muted-foreground"
                        data-test="profile-live-summary"
                    >
                        {{ liveSummary }}
                    </div>

                    <div
                        class="mt-3 flex gap-1"
                        role="tablist"
                        aria-label="Profile sections"
                    >
                        <button
                            v-for="tab in [
                                { key: 'general', label: 'General' },
                                { key: 'video', label: 'Video' },
                                { key: 'audio', label: 'Audio' },
                                { key: 'subtitles', label: 'Subtitles' },
                            ] as const"
                            :key="tab.key"
                            type="button"
                            role="tab"
                            :aria-selected="activeTab === tab.key"
                            :data-test="`profile-tab-${tab.key}`"
                            class="relative flex items-center gap-1.5 border-b-2 px-3 py-2 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            :class="
                                activeTab === tab.key
                                    ? 'border-primary text-foreground'
                                    : 'border-transparent text-muted-foreground hover:text-foreground'
                            "
                            @click="activeTab = tab.key"
                        >
                            <span>{{ tab.label }}</span>
                            <span
                                v-if="tabHasErrors[tab.key]"
                                class="size-1.5 rounded-full bg-destructive"
                                aria-label="Has validation errors"
                            />
                        </button>
                    </div>
                </div>

                <form
                    class="flex min-h-0 flex-1 flex-col"
                    @submit.prevent="save"
                >
                    <div
                        class="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-5"
                    >
                        <template v-if="activeTab === 'general'">
                            <FormGroup
                                label="Name"
                                for="profile_name"
                                :error="form.errors.name"
                            >
                                <Input
                                    id="profile_name"
                                    v-model="form.name"
                                    type="text"
                                    maxlength="80"
                                    required
                                    data-test="profile-name-input"
                                />
                            </FormGroup>

                            <FormGroup
                                label="Default Profile"
                                :error="form.errors.is_default"
                            >
                                <label
                                    for="profile_is_default"
                                    class="flex items-start gap-2.5 pt-1"
                                    :class="
                                        editing?.isDefault
                                            ? 'cursor-not-allowed'
                                            : 'cursor-pointer'
                                    "
                                >
                                    <Checkbox
                                        id="profile_is_default"
                                        v-model="form.is_default"
                                        :disabled="Boolean(editing?.isDefault)"
                                        class="mt-0.5"
                                        data-test="profile-default-checkbox"
                                    />
                                    <span class="flex flex-col">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Use as the default profile
                                        </span>
                                        <span
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{
                                                editing?.isDefault
                                                    ? 'This is the default now. To switch, mark another profile as default.'
                                                    : 'For all movies and series that have no other profile.'
                                            }}
                                        </span>
                                    </span>
                                </label>
                            </FormGroup>

                            <FormGroup
                                label="Container"
                                :error="form.errors.container"
                            >
                                <div
                                    class="grid grid-cols-1 gap-2.5 sm:grid-cols-2"
                                    role="radiogroup"
                                    aria-label="Output container"
                                >
                                    <button
                                        v-for="option in containerOptions"
                                        :key="option.value"
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.container === option.value
                                        "
                                        :data-test="`profile-container-${option.value}`"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.container === option.value
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="form.container = option.value"
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            {{ option.title }}
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            {{ option.useCase }}
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            {{ option.description }}
                                        </span>
                                    </button>
                                </div>
                            </FormGroup>

                            <FormGroup
                                label="Apply for Sonarr / Radarr Tags"
                                for="profile_arr_tags"
                                :help-text="
                                    form.is_default
                                        ? undefined
                                        : 'Movies or series carrying any of these tags in Sonarr or Radarr use this profile automatically, unless overridden in Cidarr. Tags from your synced library appear as suggestions.'
                                "
                                :error="form.errors.arr_tags"
                            >
                                <p
                                    v-if="form.is_default"
                                    class="pt-1.5 text-sm text-muted-foreground"
                                    data-test="profile-default-tags-note"
                                >
                                    This is the default profile — it already
                                    applies to all movies and series that don't
                                    match another profile by tag or manual
                                    override.
                                </p>
                                <TagInput
                                    v-else
                                    id="profile_arr_tags"
                                    v-model="form.arr_tags"
                                    :suggestions="availableTags"
                                    :used-by-other-profile="
                                        tagsUsedByOtherProfiles
                                    "
                                    placeholder="Pick a synced tag or type one and press Enter"
                                    data-test="profile-arr-tags-input"
                                />
                            </FormGroup>

                            <FormGroup
                                v-if="showAdvancedSettings"
                                label="Language Tags"
                                is-advanced
                                :error="form.errors.fix_language_tags"
                            >
                                <label
                                    for="profile_fix_language_tags"
                                    class="flex cursor-pointer items-start gap-2.5 pt-1"
                                >
                                    <Checkbox
                                        id="profile_fix_language_tags"
                                        v-model="form.fix_language_tags"
                                        class="mt-0.5"
                                        data-test="profile-fix-language-tags-checkbox"
                                    />
                                    <span class="flex flex-col">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Fix non-standard language tags
                                        </span>
                                        <span
                                            class="text-xs text-muted-foreground"
                                        >
                                            Marks files with old or unusual
                                            language codes (like dut, fre, or en
                                            instead of nld, fra, or eng) as
                                            Needs Work, so Cidarr can correct
                                            them without converting the video.
                                        </span>
                                    </span>
                                </label>
                            </FormGroup>
                        </template>

                        <template v-else-if="activeTab === 'video'">
                            <FormGroup
                                label="Video Codec"
                                :error="form.errors.video_codec"
                            >
                                <div
                                    class="grid grid-cols-1 gap-2.5 sm:grid-cols-3"
                                    role="radiogroup"
                                    aria-label="Video codec"
                                >
                                    <button
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.video_codec === 'h264'
                                        "
                                        data-test="profile-video-codec-h264"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.video_codec === 'h264'
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="selectTargetCodec('h264')"
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            H.264
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            Best for every device &amp; browser
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            Accepts H.264 (8-bit) only; converts
                                            everything else to H.264.
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        role="radio"
                                        :aria-checked="targetCodec === 'hevc'"
                                        data-test="profile-video-codec-hevc"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            targetCodec === 'hevc'
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="selectTargetCodec('hevc')"
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            H.265 / HEVC
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            Best for modern TVs, 4K &amp;
                                            smaller files
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            Keeps both H.264 and H.265 (8-bit
                                            &amp; 10-bit); converts older codecs
                                            to H.265.
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        role="radio"
                                        :aria-checked="targetCodec === 'av1'"
                                        data-test="profile-video-codec-av1"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            targetCodec === 'av1'
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="selectTargetCodec('av1')"
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            AV1
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            Best for the smallest files on newer
                                            devices
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            Keeps H.264, H.265 and AV1; converts
                                            older codecs to AV1 (10-bit).
                                        </span>
                                    </button>
                                </div>

                                <Alert
                                    v-if="targetCodec === 'av1'"
                                    class="mt-2.5 border-warning/40 bg-warning/10 py-2 text-xs"
                                    data-test="profile-av1-device-warning"
                                >
                                    <FontAwesomeIcon
                                        :icon="faTriangleExclamation"
                                        class="text-warning"
                                    />
                                    <AlertDescription class="text-xs">
                                        Not every device plays AV1. In Jellyfin,
                                        Chrome, Edge, Firefox, Android, Roku and
                                        Kodi do, Safari only on some Apple
                                        devices, and the iOS app doesn't. On
                                        other devices, your media server has to
                                        convert the video while you watch.
                                    </AlertDescription>
                                </Alert>

                                <div
                                    v-if="allowsHdr"
                                    class="mt-2.5 ml-2 border-l-2 border-border/70 py-1 pl-3.5"
                                >
                                    <label
                                        for="profile_converts_older_codecs"
                                        class="flex cursor-pointer items-start gap-2.5"
                                    >
                                        <Checkbox
                                            id="profile_converts_older_codecs"
                                            v-model="convertsOlderCodecs"
                                            class="mt-0.5"
                                            data-test="profile-converts-older-codecs-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                {{
                                                    targetCodec === 'av1'
                                                        ? 'Also convert H.264 and H.265 to AV1'
                                                        : 'Also convert H.264 to H.265'
                                                }}
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Re-encodes existing
                                                {{
                                                    targetCodec === 'av1'
                                                        ? 'H.264 and H.265'
                                                        : 'H.264'
                                                }}
                                                files to
                                                {{ targetCodecLabel }} to save
                                                disk space. Takes longer and
                                                re-encodes already-compatible
                                                files.
                                            </span>
                                        </span>
                                    </label>

                                    <label
                                        v-if="targetCodec === 'hevc'"
                                        for="profile_ten_bit"
                                        class="mt-2.5 flex cursor-pointer items-start gap-2.5"
                                    >
                                        <Checkbox
                                            id="profile_ten_bit"
                                            v-model="form.ten_bit"
                                            class="mt-0.5"
                                            data-test="profile-ten-bit-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                Encode in 10-bit
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Smaller files with less banding,
                                                but slower to encode. Turn off
                                                for older devices that only play
                                                8-bit H.265. HDR is always
                                                10-bit.
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            </FormGroup>

                            <FormGroup
                                label="HDR & Dolby Vision"
                                :error="
                                    form.errors.hdr_mode ||
                                    form.errors.convert_dv_profile_5
                                "
                            >
                                <div
                                    class="grid grid-cols-1 gap-2.5 sm:grid-cols-2"
                                    role="radiogroup"
                                    aria-label="HDR and Dolby Vision handling"
                                >
                                    <button
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.hdr_mode === 'tonemap'
                                        "
                                        data-test="profile-hdr-mode-tonemap"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.hdr_mode === 'tonemap'
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="form.hdr_mode = 'tonemap'"
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Convert HDR to SDR
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            Best for mixed screens &amp;
                                            browsers
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            Converts all HDR and Dolby Vision
                                            video to normal colors (SDR).
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        role="radio"
                                        :aria-checked="form.hdr_mode === 'keep'"
                                        :disabled="!allowsHdr"
                                        data-test="profile-hdr-mode-keep"
                                        class="flex flex-col gap-1 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            !allowsHdr
                                                ? 'cursor-not-allowed border-border opacity-60'
                                                : form.hdr_mode === 'keep'
                                                  ? 'border-primary bg-primary/5'
                                                  : 'border-border hover:border-foreground/30'
                                        "
                                        @click="
                                            if (allowsHdr) {
                                                form.hdr_mode = 'keep';
                                            }
                                        "
                                    >
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Keep HDR &amp; Dolby Vision
                                        </span>
                                        <span
                                            class="text-xs font-medium text-foreground/80"
                                        >
                                            Best for HDR &amp; OLED TVs
                                        </span>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            Keeps HDR10, HDR10+, HLG, and Dolby
                                            Vision untouched.
                                        </span>
                                    </button>
                                </div>

                                <p
                                    v-if="!allowsHdr"
                                    class="mt-2 text-xs text-muted-foreground"
                                >
                                    Keeping HDR &amp; Dolby Vision requires
                                    H.265 or AV1.
                                    <button
                                        type="button"
                                        class="ml-1 font-medium text-link underline underline-offset-2 hover:text-link-hover"
                                        data-test="switch-to-hevc-for-hdr-button"
                                        @click="
                                            changeVideoCodec('h264_hevc');
                                            form.hdr_mode = 'keep';
                                        "
                                    >
                                        Switch to H.265 &amp; Keep HDR
                                    </button>
                                </p>

                                <Alert
                                    v-else-if="
                                        form.hdr_mode === 'keep' &&
                                        form.container === 'mp4' &&
                                        form.video_codec !== 'av1'
                                    "
                                    class="mt-3 border-info/30 bg-info/10"
                                    data-test="hdr-keep-container-note"
                                >
                                    <FontAwesomeIcon
                                        :icon="faCircleInfo"
                                        class="text-info"
                                    />
                                    <AlertDescription class="inline text-xs">
                                        MP4 uses Apple/TV-compatible hvc1 tags
                                        for HEVC and dvh1 tags for Dolby Vision.
                                    </AlertDescription>
                                </Alert>

                                <div
                                    v-if="
                                        showAdvancedSettings &&
                                        allowsHdr &&
                                        form.hdr_mode === 'keep'
                                    "
                                    class="mt-2.5 ml-2 border-l-2 border-border/70 py-1 pl-3.5"
                                >
                                    <label
                                        for="profile_convert_dv_profile_5"
                                        class="flex cursor-pointer items-start gap-2.5"
                                    >
                                        <Checkbox
                                            id="profile_convert_dv_profile_5"
                                            v-model="form.convert_dv_profile_5"
                                            class="mt-0.5"
                                            data-test="profile-convert-dv5-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-warning"
                                            >
                                                Convert Dolby Vision Profile 5
                                                to SDR
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Profile 5 (streaming-only DV)
                                                has no HDR10 fallback and turns
                                                green/purple on Samsung TVs and
                                                non-DV screens. Tonemaps only
                                                Profile 5 while keeping Profile
                                                7/8, HDR10, and HLG.
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            </FormGroup>

                            <FormGroup
                                label="Maximum Resolution"
                                for="profile_resolution"
                                :help-text="resolutionHelpText"
                                :error="
                                    form.errors.max_long_side ||
                                    form.errors.max_short_side
                                "
                            >
                                <Select
                                    :model-value="resolutionChoice"
                                    @update:model-value="
                                        (value) =>
                                            applyResolutionChoice(String(value))
                                    "
                                >
                                    <SelectTrigger
                                        id="profile_resolution"
                                        class="w-full"
                                        data-test="profile-resolution-select"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="option in resolutionOptions"
                                            :key="option.value"
                                            :value="option.value"
                                        >
                                            {{ option.label }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </FormGroup>

                            <FormGroup
                                label="Maximum Frame Rate"
                                for="profile_frame_rate"
                                help-text="Videos above this are reduced evenly, for example from 60 to 30 fps."
                                :error="form.errors.max_frame_rate"
                            >
                                <Select
                                    :model-value="frameRateChoice"
                                    @update:model-value="
                                        (value) =>
                                            applyFrameRateChoice(String(value))
                                    "
                                >
                                    <SelectTrigger
                                        id="profile_frame_rate"
                                        class="w-full"
                                        data-test="profile-frame-rate-select"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="option in frameRateOptions"
                                            :key="option.value"
                                            :value="option.value"
                                        >
                                            {{ option.label }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </FormGroup>

                            <FormGroup
                                label="Quality"
                                :for="
                                    usesTargetBitrate
                                        ? `profile_target_${targetBitrateTiers[0].field}`
                                        : usesSmartQuality
                                          ? 'profile_smart_quality_target'
                                          : 'profile_crf'
                                "
                                :error="
                                    form.errors.video_crf ||
                                    form.errors.smart_quality ||
                                    form.errors.smart_quality_target ||
                                    form.errors.smart_quality_min_crf ||
                                    form.errors.smart_quality_max_crf ||
                                    form.errors.per_scene_quality ||
                                    form.errors.cloud_encoding ||
                                    form.errors.target_bitrate ||
                                    (usesTargetBitrate
                                        ? form.errors.max_bitrate_uhd ||
                                          form.errors.max_bitrate_fhd ||
                                          form.errors.max_bitrate_hd ||
                                          form.errors.max_bitrate_sd ||
                                          form.errors.enforce_max_bitrate
                                        : undefined)
                                "
                            >
                                <div
                                    class="space-y-2"
                                    role="radiogroup"
                                    aria-label="Quality mode"
                                >
                                    <button
                                        v-for="option in qualityModeOptions"
                                        :key="option.value"
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            qualityMode === option.value
                                        "
                                        :disabled="option.unavailable !== null"
                                        :data-test="`profile-quality-mode-${option.value}`"
                                        class="flex w-full flex-col gap-0.5 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            option.unavailable !== null
                                                ? 'cursor-not-allowed border-border'
                                                : qualityMode === option.value
                                                  ? 'border-primary bg-primary/5'
                                                  : 'border-border hover:border-foreground/30'
                                        "
                                        @click="chooseQualityMode(option.value)"
                                    >
                                        <div
                                            class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5"
                                            :class="{
                                                'opacity-60':
                                                    option.unavailable !== null,
                                            }"
                                        >
                                            <span
                                                class="text-sm font-medium"
                                                :class="
                                                    option.isAdvanced
                                                        ? 'text-warning'
                                                        : 'text-foreground'
                                                "
                                            >
                                                {{ option.title }}
                                            </span>
                                            <span
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                {{ option.useCase }}
                                            </span>
                                        </div>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            {{
                                                option.unavailable ??
                                                option.description
                                            }}
                                        </span>
                                    </button>
                                </div>

                                <div
                                    v-if="usesTargetBitrate"
                                    class="mt-3 space-y-2.5"
                                >
                                    <div
                                        class="grid gap-3"
                                        :class="
                                            targetBitrateTiers.length === 3
                                                ? 'sm:grid-cols-3'
                                                : 'sm:grid-cols-2'
                                        "
                                    >
                                        <div
                                            v-for="tier in targetBitrateTiers"
                                            :key="tier.field"
                                        >
                                            <label
                                                :for="`profile_target_${tier.field}`"
                                                class="mb-1 block text-xs font-medium text-muted-foreground"
                                            >
                                                {{ tier.label }}
                                            </label>
                                            <div class="relative">
                                                <Input
                                                    :id="`profile_target_${tier.field}`"
                                                    v-model.number="
                                                        form[tier.field]
                                                    "
                                                    type="number"
                                                    min="250"
                                                    max="100000"
                                                    required
                                                    class="pr-12"
                                                    :data-test="`profile-target-${tier.field}`"
                                                />
                                                <span
                                                    class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-muted-foreground"
                                                >
                                                    kb/s
                                                </span>
                                            </div>
                                            <p
                                                class="mt-1 text-xs text-muted-foreground"
                                            >
                                                {{
                                                    sizeForTwoHours(
                                                        form[tier.field],
                                                    )
                                                }}
                                            </p>
                                        </div>
                                    </div>
                                    <p class="text-xs text-muted-foreground">
                                        Difficult movies can look worse than
                                        with Smart Quality. Videos that already
                                        use less are not made bigger.
                                    </p>
                                    <label
                                        for="profile_target_enforce"
                                        class="flex cursor-pointer items-start gap-2.5 pt-1"
                                    >
                                        <Checkbox
                                            id="profile_target_enforce"
                                            v-model="form.enforce_max_bitrate"
                                            class="mt-0.5"
                                            data-test="profile-target-enforce-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                Re-encode videos above this
                                                bitrate
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Also shrinks files that already
                                                play everywhere, if their
                                                bitrate is higher than this.
                                            </span>
                                        </span>
                                    </label>
                                </div>

                                <div
                                    v-else-if="usesFixedCrf"
                                    class="mt-3 space-y-1.5"
                                >
                                    <label
                                        for="profile_crf"
                                        class="block text-xs font-medium text-muted-foreground"
                                    >
                                        CRF
                                    </label>
                                    <Input
                                        id="profile_crf"
                                        v-model.number="form.video_crf"
                                        type="number"
                                        min="1"
                                        :max="highestCrf"
                                        required
                                        data-test="profile-crf-input"
                                    />
                                    <p class="text-xs text-muted-foreground">
                                        {{ crfHelpText }}
                                    </p>
                                    <Alert
                                        v-if="crfWarning"
                                        data-test="profile-crf-warning"
                                        class="border-warning/40 bg-warning/10 py-2 text-xs"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faTriangleExclamation"
                                            class="text-warning"
                                        />
                                        <AlertDescription class="text-xs">
                                            {{ crfWarning }}
                                        </AlertDescription>
                                    </Alert>
                                </div>

                                <div v-else class="mt-3 space-y-1.5">
                                    <label
                                        for="profile_smart_quality_target"
                                        class="block text-xs font-medium text-muted-foreground"
                                    >
                                        Quality target
                                    </label>
                                    <Select
                                        :model-value="
                                            String(form.smart_quality_target)
                                        "
                                        @update:model-value="
                                            (value) => {
                                                form.smart_quality_target =
                                                    Number(value);
                                            }
                                        "
                                    >
                                        <SelectTrigger
                                            id="profile_smart_quality_target"
                                            class="w-full"
                                            data-test="profile-smart-quality-target-select"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem
                                                v-for="option in smartQualityTargets"
                                                :key="option.value"
                                                :value="String(option.value)"
                                            >
                                                {{ option.label }} —
                                                {{ option.description }}
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <Alert
                                        v-if="usesPerSceneQuality"
                                        class="border-warning/40 bg-warning/10 py-2 text-xs"
                                        data-test="profile-per-scene-warning"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faTriangleExclamation"
                                            class="text-warning"
                                        />
                                        <AlertDescription class="text-xs">
                                            <p>
                                                <strong>
                                                    Experimental and very slow.
                                                </strong>
                                                A 1080p movie can take many
                                                hours, even on a fast processor,
                                                and much longer on a small
                                                server or in 4K. Only use this
                                                if you have the time and want
                                                the best possible quality.
                                            </p>
                                        </AlertDescription>
                                    </Alert>
                                    <label
                                        v-if="usesPerSceneQuality"
                                        for="profile_cloud_encoding"
                                        class="flex items-start gap-2.5 py-1"
                                        :class="
                                            canUseCloud
                                                ? 'cursor-pointer'
                                                : 'cursor-not-allowed'
                                        "
                                    >
                                        <Checkbox
                                            id="profile_cloud_encoding"
                                            v-model="form.cloud_encoding"
                                            class="mt-0.5"
                                            :disabled="!canUseCloud"
                                            data-test="profile-cloud-encoding-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-warning"
                                            >
                                                Encode the scenes in the cloud
                                            </span>
                                            <span
                                                v-if="usesCloud"
                                                class="text-xs text-muted-foreground"
                                            >
                                                Encodes all scenes at the same
                                                time in your Cloudflare account,
                                                which costs money for every
                                                video. Always uses the processor
                                                encoder, also when a graphics
                                                card is chosen.
                                            </span>
                                            <span
                                                v-else
                                                class="text-xs text-muted-foreground"
                                            >
                                                Much faster. First connect your
                                                Cloudflare account in
                                                <Link
                                                    :href="
                                                        EncodingController.edit.url()
                                                    "
                                                    class="text-link hover:underline"
                                                    >Settings &gt;
                                                    Encoding</Link
                                                >.
                                            </span>
                                        </span>
                                    </label>
                                    <p
                                        v-if="usesPerSceneQuality"
                                        class="text-xs text-muted-foreground"
                                    >
                                        Splits the video into scenes, encodes
                                        each whole scene up to 4 times until it
                                        comes within 1 point of your target, and
                                        joins the best versions. Difficult
                                        scenes, such as dark ones, get more
                                        data, so files can become larger than
                                        the original. Needs free space for a
                                        second copy of the video. A video that
                                        can't be split safely uses Smart Quality
                                        instead.
                                    </p>
                                    <p
                                        v-else
                                        class="text-xs text-muted-foreground"
                                    >
                                        Samples 5 short clips across the movie,
                                        measures visual quality with VMAF
                                        (0–100), and picks the highest CRF that
                                        still reaches your target. Falls back to
                                        CRF {{ form.video_crf }} on clips under
                                        1 minute.
                                    </p>
                                    <div
                                        v-if="offersCrfRange"
                                        class="space-y-1.5 pt-2"
                                    >
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label
                                                    for="profile_smart_quality_min_crf"
                                                    class="mb-1 block text-xs font-medium text-warning"
                                                >
                                                    Minimum CRF
                                                </label>
                                                <Input
                                                    id="profile_smart_quality_min_crf"
                                                    v-model.number="
                                                        form.smart_quality_min_crf
                                                    "
                                                    type="number"
                                                    min="1"
                                                    :max="highestCrf"
                                                    :placeholder="`Automatic (${lowestAutomaticCrf})`"
                                                    data-test="profile-smart-quality-min-crf"
                                                />
                                            </div>
                                            <div>
                                                <label
                                                    for="profile_smart_quality_max_crf"
                                                    class="mb-1 block text-xs font-medium text-warning"
                                                >
                                                    Maximum CRF
                                                </label>
                                                <Input
                                                    id="profile_smart_quality_max_crf"
                                                    v-model.number="
                                                        form.smart_quality_max_crf
                                                    "
                                                    type="number"
                                                    min="1"
                                                    :max="highestCrf"
                                                    :placeholder="`Automatic (${highestAutomaticCrf})`"
                                                    data-test="profile-smart-quality-max-crf"
                                                />
                                            </div>
                                        </div>
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            The CRF values Smart Quality can
                                            choose from (1–{{ highestCrf }}).
                                            Leave empty for automatic. A lower
                                            minimum reaches your target more
                                            often but makes larger files. A
                                            wider range takes longer to test.
                                        </p>
                                        <Alert
                                            v-for="warning in crfRangeWarnings"
                                            :key="warning"
                                            class="border-warning/40 bg-warning/10 py-2 text-xs"
                                            data-test="profile-crf-range-warning"
                                        >
                                            <FontAwesomeIcon
                                                :icon="faTriangleExclamation"
                                                class="text-warning"
                                            />
                                            <AlertDescription class="text-xs">
                                                {{ warning }}
                                            </AlertDescription>
                                        </Alert>
                                    </div>
                                </div>
                            </FormGroup>

                            <FormGroup
                                v-if="
                                    showAdvancedSettings &&
                                    hardwareEncoders.length > 0
                                "
                                label="Hardware Encoding"
                                is-advanced
                                for="profile_hardware_encoder"
                                help-text="Choose a different card, or the processor, for this profile. Files from the processor are usually smaller at the same quality."
                                :error="form.errors.hardware_encoder"
                            >
                                <Select v-model="hardwareEncoderChoice">
                                    <SelectTrigger
                                        id="profile_hardware_encoder"
                                        class="w-full"
                                        data-test="profile-hardware-encoder-select"
                                    >
                                        <SelectValue>
                                            <span
                                                v-if="
                                                    form.hardware_encoder ===
                                                    null
                                                "
                                                class="sm:truncate"
                                            >
                                                Use global setting
                                                <span
                                                    class="ml-2 text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        hardwareEncoderLabel(
                                                            globalHardwareEncoder,
                                                        )
                                                    }}
                                                </span>
                                            </span>
                                            <template v-else>
                                                {{
                                                    hardwareEncoderLabel(
                                                        form.hardware_encoder,
                                                    )
                                                }}
                                            </template>
                                        </SelectValue>
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            :value="USE_GLOBAL_SETTING"
                                            text-value="Use global setting"
                                        >
                                            <span>Use global setting</span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{
                                                    hardwareEncoderLabel(
                                                        globalHardwareEncoder,
                                                    )
                                                }}
                                            </span>
                                        </SelectItem>
                                        <SelectItem
                                            :value="PROCESSOR"
                                            text-value="None (processor)"
                                        >
                                            None (processor)
                                        </SelectItem>
                                        <SelectItem
                                            v-for="option in hardwareEncoders"
                                            :key="option.value"
                                            :value="option.value"
                                            :text-value="option.label"
                                        >
                                            <span>{{ option.label }}</span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{ option.hint }}
                                            </span>
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <FormInputHelpText
                                    v-if="
                                        selectedHardwareEncoder &&
                                        !selectedHardwareEncoder.available
                                    "
                                    variant="warning"
                                >
                                    Cidarr can't find this card right now, so it
                                    encodes on the processor.
                                </FormInputHelpText>
                            </FormGroup>

                            <FormGroup
                                label="Encoding Speed"
                                for="profile_preset"
                                :help-text="presetHelpText"
                                :error="form.errors.video_preset"
                            >
                                <Select v-model="form.video_preset">
                                    <SelectTrigger
                                        id="profile_preset"
                                        class="w-full"
                                        data-test="profile-preset-select"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="preset in presets"
                                            :key="preset"
                                            :value="preset"
                                        >
                                            {{ presetLabel(preset) }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <Alert
                                    v-if="presetWarning"
                                    class="mt-2 border-warning/40 bg-warning/10 py-2 text-xs"
                                    data-test="profile-preset-warning"
                                >
                                    <FontAwesomeIcon
                                        :icon="faTriangleExclamation"
                                        class="text-warning"
                                    />
                                    <AlertDescription class="text-xs">
                                        {{ presetWarning }}
                                    </AlertDescription>
                                </Alert>
                            </FormGroup>

                            <FormGroup
                                v-if="
                                    showAdvancedSettings && !usesTargetBitrate
                                "
                                label="Limit Peak Bitrate"
                                is-advanced
                                :error="form.errors.limit_max_bitrate"
                            >
                                <label
                                    for="profile_limit_max_bitrate"
                                    class="flex cursor-pointer items-start gap-2.5 pt-1"
                                >
                                    <Checkbox
                                        id="profile_limit_max_bitrate"
                                        v-model="form.limit_max_bitrate"
                                        class="mt-0.5"
                                        data-test="profile-limit-bitrate-checkbox"
                                    />
                                    <span class="flex flex-col">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Limit the bitrate in busy scenes
                                        </span>
                                        <span
                                            class="text-xs text-muted-foreground"
                                        >
                                            Keeps remote streams and slow Wi-Fi
                                            from buffering. Those scenes can
                                            lose some detail.
                                        </span>
                                    </span>
                                </label>
                            </FormGroup>

                            <FormGroup
                                v-if="
                                    showAdvancedSettings &&
                                    !usesTargetBitrate &&
                                    form.limit_max_bitrate
                                "
                                label="Peak Bitrate"
                                is-advanced
                                :error="
                                    form.errors.max_bitrate_uhd ||
                                    form.errors.max_bitrate_fhd ||
                                    form.errors.max_bitrate_hd ||
                                    form.errors.max_bitrate_sd ||
                                    form.errors.enforce_max_bitrate
                                "
                            >
                                <div class="grid grid-cols-2 gap-3">
                                    <div
                                        v-for="tier in allBitrateTiers"
                                        :key="tier.field"
                                    >
                                        <label
                                            :for="`profile_bitrate_${tier.limit}`"
                                            class="mb-1 block text-xs font-medium text-muted-foreground"
                                        >
                                            {{ tier.label }}
                                        </label>
                                        <div class="relative">
                                            <Input
                                                :id="`profile_bitrate_${tier.limit}`"
                                                v-model.number="
                                                    form[tier.field]
                                                "
                                                type="number"
                                                min="250"
                                                max="100000"
                                                required
                                                class="pr-12"
                                                :data-test="`profile-bitrate-${tier.limit}-input`"
                                            />
                                            <span
                                                class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-muted-foreground"
                                            >
                                                kb/s
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    class="mt-3 ml-2 border-l-2 border-border/70 py-1 pl-3.5"
                                >
                                    <label
                                        for="profile_enforce_max_bitrate"
                                        class="flex cursor-pointer items-start gap-2.5"
                                    >
                                        <Checkbox
                                            id="profile_enforce_max_bitrate"
                                            v-model="form.enforce_max_bitrate"
                                            class="mt-0.5"
                                            data-test="profile-enforce-bitrate-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                Re-encode videos that average
                                                more than this
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Also shrinks files that already
                                                play everywhere. Files with only
                                                short peaks above the limit are
                                                left alone.
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            </FormGroup>

                            <div
                                class="rounded-md bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                                data-test="video-outcome-preview"
                            >
                                {{ videoOutcomePreview }}
                            </div>
                        </template>

                        <template v-else-if="activeTab === 'audio'">
                            <FormGroup
                                label="Audio Handling"
                                :error="form.errors.audio_mode"
                            >
                                <div
                                    class="space-y-2"
                                    role="radiogroup"
                                    aria-label="Audio handling"
                                >
                                    <button
                                        v-for="option in audioModeOptions"
                                        :key="option.value"
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.audio_mode === option.value
                                        "
                                        :data-test="`profile-audio-mode-${option.value}`"
                                        class="flex w-full flex-col gap-0.5 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.audio_mode === option.value
                                                ? 'border-primary bg-primary/5'
                                                : 'border-border hover:border-foreground/30'
                                        "
                                        @click="form.audio_mode = option.value"
                                    >
                                        <div
                                            class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5"
                                        >
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                {{ option.title }}
                                            </span>
                                            <span
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                {{ option.useCase }}
                                            </span>
                                        </div>
                                        <span
                                            class="text-xs leading-snug text-muted-foreground"
                                        >
                                            {{ option.description }}
                                        </span>
                                    </button>
                                </div>

                                <Alert
                                    v-if="
                                        form.audio_mode === 'copy' &&
                                        form.container === 'mkv'
                                    "
                                    class="mt-3 border-info/30 bg-info/10"
                                    data-test="audio-copy-mkv-note"
                                >
                                    <FontAwesomeIcon
                                        :icon="faCircleInfo"
                                        class="text-info"
                                    />
                                    <AlertDescription class="inline text-xs">
                                        MKV supports every audio codec — all
                                        kept audio tracks pass through 100%
                                        untouched.
                                    </AlertDescription>
                                </Alert>

                                <Alert
                                    v-else-if="
                                        form.audio_mode === 'copy' &&
                                        form.container === 'mp4'
                                    "
                                    class="mt-3 border-warning/40 bg-warning/10"
                                    data-test="audio-copy-mp4-warning"
                                >
                                    <FontAwesomeIcon
                                        :icon="faTriangleExclamation"
                                        class="text-warning"
                                    />
                                    <AlertDescription class="inline text-xs">
                                        MP4 can't store codecs such as TrueHD,
                                        DTS or PCM, so Cidarr will still convert
                                        only tracks that don't fit.
                                        <button
                                            type="button"
                                            class="ml-1 font-medium text-link underline underline-offset-2 hover:text-link-hover"
                                            data-test="switch-to-mkv-button"
                                            @click="form.container = 'mkv'"
                                        >
                                            Switch container to MKV
                                        </button>
                                        for 100% passthrough.
                                    </AlertDescription>
                                </Alert>
                            </FormGroup>

                            <FormGroup
                                v-if="
                                    showAdvancedSettings &&
                                    form.audio_mode !== 'copy'
                                "
                                label="Stereo Bitrate"
                                is-advanced
                                for="profile_stereo_bitrate"
                                help-text="Bitrate used when encoding AAC stereo tracks. 160 kb/s is transparent; 96–128 kb/s saves space (YIFY style)."
                                :error="form.errors.stereo_bitrate"
                            >
                                <Select
                                    :model-value="String(form.stereo_bitrate)"
                                    @update:model-value="
                                        (value) => {
                                            form.stereo_bitrate = Number(value);
                                        }
                                    "
                                >
                                    <SelectTrigger
                                        id="profile_stereo_bitrate"
                                        class="w-full"
                                        data-test="profile-stereo-bitrate-select"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="rate in stereoBitrateOptions"
                                            :key="rate"
                                            :value="String(rate)"
                                        >
                                            {{ rate }} kb/s{{
                                                rate === 160 ? ' (default)' : ''
                                            }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </FormGroup>

                            <FormGroup label="Extra Tracks">
                                <div class="space-y-2.5 pt-1">
                                    <label
                                        for="profile_keep_main_audio_only"
                                        class="flex cursor-pointer items-start gap-2.5"
                                    >
                                        <Checkbox
                                            id="profile_keep_main_audio_only"
                                            v-model="form.keep_main_audio_only"
                                            class="mt-0.5"
                                            data-test="profile-keep-main-audio-only-checkbox"
                                        />
                                        <span class="flex flex-col">
                                            <span
                                                class="text-sm font-medium text-foreground"
                                            >
                                                Keep only the main track per
                                                language
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                Best when you just want one
                                                clean track — drops commentary,
                                                accessibility, and duplicate
                                                mixes.
                                            </span>
                                        </span>
                                    </label>

                                    <div
                                        v-if="!form.keep_main_audio_only"
                                        class="space-y-2.5 border-l-2 border-border/70 pl-3.5"
                                    >
                                        <label
                                            for="profile_drop_commentary"
                                            class="flex cursor-pointer items-start gap-2.5"
                                        >
                                            <Checkbox
                                                id="profile_drop_commentary"
                                                v-model="form.drop_commentary"
                                                class="mt-0.5"
                                                data-test="profile-drop-commentary-checkbox"
                                            />
                                            <span class="flex flex-col">
                                                <span
                                                    class="text-sm font-medium text-foreground"
                                                >
                                                    Remove commentary tracks
                                                </span>
                                                <span
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    Drops director and cast
                                                    commentary tracks.
                                                </span>
                                            </span>
                                        </label>

                                        <label
                                            for="profile_drop_accessibility"
                                            class="flex cursor-pointer items-start gap-2.5"
                                        >
                                            <Checkbox
                                                id="profile_drop_accessibility"
                                                v-model="
                                                    form.drop_accessibility
                                                "
                                                class="mt-0.5"
                                                data-test="profile-drop-accessibility-checkbox"
                                            />
                                            <span class="flex flex-col">
                                                <span
                                                    class="text-sm font-medium text-foreground"
                                                >
                                                    Remove accessibility tracks
                                                </span>
                                                <span
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    Drops audio description
                                                    (visually impaired) and
                                                    hearing-impaired tracks.
                                                </span>
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            </FormGroup>

                            <FormGroup
                                label="Languages"
                                :error="
                                    form.errors.audio_language_mode ||
                                    form.errors.audio_languages
                                "
                            >
                                <div
                                    class="inline-flex rounded-md border border-border p-0.5"
                                    role="radiogroup"
                                    aria-label="Audio language filter"
                                >
                                    <button
                                        v-for="option in languageModeOptions"
                                        :key="option.value"
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.audio_language_mode ===
                                            option.value
                                        "
                                        :data-test="`profile-language-mode-${option.value}`"
                                        class="rounded-sm px-3 py-1 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.audio_language_mode ===
                                            option.value
                                                ? 'bg-primary text-primary-foreground'
                                                : 'text-muted-foreground hover:text-foreground'
                                        "
                                        @click="
                                            form.audio_language_mode =
                                                option.value
                                        "
                                    >
                                        {{ option.label }}
                                    </button>
                                </div>

                                <div
                                    v-if="form.audio_language_mode !== 'all'"
                                    class="mt-3 space-y-1.5"
                                >
                                    <LanguagePicker
                                        id="profile_audio_languages"
                                        v-model="form.audio_languages"
                                        :options="languageOptions"
                                        :placeholder="
                                            form.audio_language_mode === 'keep'
                                                ? 'Choose languages to keep (e.g. English, Dutch)'
                                                : 'Choose languages to remove (e.g. French, German)'
                                        "
                                    />
                                    <p class="text-xs text-muted-foreground">
                                        {{
                                            form.audio_language_mode === 'keep'
                                                ? 'If a file has none of these languages, Cidarr keeps its original audio so nothing is ever muted.'
                                                : 'If removing these languages would leave no audio tracks, Cidarr keeps the file’s original audio so nothing is ever muted.'
                                        }}
                                    </p>
                                </div>
                            </FormGroup>

                            <div
                                class="rounded-md bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                                data-test="audio-outcome-preview"
                            >
                                {{ audioOutcomePreview }}
                            </div>
                        </template>

                        <template v-else>
                            <FormGroup
                                label="Subtitle Handling"
                                :error="form.errors.subtitle_mode"
                            >
                                <div
                                    class="space-y-2"
                                    role="radiogroup"
                                    aria-label="Subtitle handling"
                                >
                                    <div
                                        v-for="option in subtitleModeOptions"
                                        :key="option.value"
                                        class="space-y-2"
                                    >
                                        <button
                                            type="button"
                                            role="radio"
                                            :aria-checked="
                                                form.subtitle_mode ===
                                                option.value
                                            "
                                            :data-test="`profile-subtitle-mode-${option.value}`"
                                            class="flex w-full flex-col gap-0.5 rounded-md border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                            :class="
                                                form.subtitle_mode ===
                                                option.value
                                                    ? 'border-primary bg-primary/5'
                                                    : 'border-border hover:border-foreground/30'
                                            "
                                            @click="
                                                form.subtitle_mode =
                                                    option.value
                                            "
                                        >
                                            <div
                                                class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5"
                                            >
                                                <span
                                                    class="text-sm font-medium text-foreground"
                                                >
                                                    {{ option.title }}
                                                </span>
                                                <span
                                                    class="text-[11px] text-muted-foreground"
                                                >
                                                    {{ option.useCase }}
                                                </span>
                                            </div>
                                            <span
                                                class="text-xs leading-snug text-muted-foreground"
                                            >
                                                {{ option.description }}
                                            </span>
                                        </button>

                                        <div
                                            v-if="
                                                option.value === 'embedded' &&
                                                form.subtitle_mode ===
                                                    'embedded' &&
                                                form.container === 'mp4'
                                            "
                                            class="ml-2 border-l-2 border-border/70 py-1 pl-3.5"
                                        >
                                            <label
                                                for="profile_drop_ass_subtitles"
                                                class="flex cursor-pointer items-start gap-2.5"
                                            >
                                                <Checkbox
                                                    id="profile_drop_ass_subtitles"
                                                    v-model="
                                                        form.drop_ass_subtitles
                                                    "
                                                    class="mt-0.5"
                                                    data-test="profile-drop-ass-checkbox"
                                                />
                                                <span class="flex flex-col">
                                                    <span
                                                        class="text-sm font-medium text-foreground"
                                                    >
                                                        Drop ASS/SSA subtitles
                                                    </span>
                                                    <span
                                                        class="text-xs text-muted-foreground"
                                                    >
                                                        MP4 strips ASS/SSA
                                                        styling and positioning.
                                                        Uncheck to keep them as
                                                        plain text instead.
                                                    </span>
                                                </span>
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <Alert
                                    v-if="
                                        form.subtitle_mode === 'embedded' &&
                                        form.container === 'mp4'
                                    "
                                    class="mt-3 border-warning/40 bg-warning/10"
                                    data-test="subtitle-embedded-mp4-note"
                                >
                                    <FontAwesomeIcon
                                        :icon="faTriangleExclamation"
                                        class="text-warning"
                                    />
                                    <AlertDescription class="inline text-xs">
                                        <template
                                            v-if="form.drop_ass_subtitles"
                                        >
                                            MP4 can't keep styled ASS/SSA or
                                            image subtitles (PGS/VobSub), so
                                            they will be dropped.
                                        </template>
                                        <template v-else>
                                            MP4 only holds plain text subtitles.
                                            Styled ASS/SSA loses its formatting
                                            and image subtitles (PGS/VobSub) are
                                            dropped.
                                        </template>
                                        <button
                                            type="button"
                                            class="ml-1 font-medium text-link underline underline-offset-2 hover:text-link-hover"
                                            data-test="subtitle-switch-to-mkv-button"
                                            @click="form.container = 'mkv'"
                                        >
                                            Switch container to MKV
                                        </button>
                                        to keep all subtitle types intact.
                                    </AlertDescription>
                                </Alert>

                                <Alert
                                    v-else-if="
                                        form.subtitle_mode === 'external'
                                    "
                                    class="mt-3 border-warning/40 bg-warning/10"
                                    data-test="subtitle-external-warning"
                                >
                                    <FontAwesomeIcon
                                        :icon="faTriangleExclamation"
                                        class="text-warning"
                                    />
                                    <AlertDescription class="inline text-xs">
                                        <template
                                            v-if="
                                                form.burn_forced_image_subtitles
                                            "
                                        >
                                            Image subtitles (PGS/VobSub) can't
                                            be saved as text files. Forced ones
                                            are burned in when re-encoding, and
                                            the others are dropped.
                                        </template>
                                        <template v-else>
                                            Image subtitles (PGS/VobSub) can't
                                            be saved as text files, so they will
                                            be dropped.
                                        </template>
                                        <button
                                            type="button"
                                            class="ml-1 font-medium text-link underline underline-offset-2 hover:text-link-hover"
                                            data-test="subtitle-switch-to-mkv-embedded-button"
                                            @click="
                                                form.container = 'mkv';
                                                form.subtitle_mode = 'embedded';
                                            "
                                        >
                                            {{
                                                form.container === 'mkv'
                                                    ? 'Keep embedded in MKV'
                                                    : 'Switch to MKV + Keep embedded'
                                            }}
                                        </button>
                                        to keep them intact.
                                    </AlertDescription>
                                </Alert>
                            </FormGroup>

                            <FormGroup
                                v-if="form.subtitle_mode !== 'remove'"
                                label="Extra Tracks"
                                :error="form.errors.keep_main_subtitle_only"
                            >
                                <label
                                    for="profile_keep_main_subtitle_only"
                                    class="flex cursor-pointer items-start gap-2.5 pt-1"
                                >
                                    <Checkbox
                                        id="profile_keep_main_subtitle_only"
                                        v-model="form.keep_main_subtitle_only"
                                        class="mt-0.5"
                                        data-test="profile-keep-main-subtitle-only-checkbox"
                                    />
                                    <span class="flex flex-col">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Keep only the main track per
                                            language
                                        </span>
                                        <span
                                            class="text-xs text-muted-foreground"
                                        >
                                            Drops SDH, commentary and duplicate
                                            subtitles. SDH stays when a language
                                            has nothing else. Forced subtitles
                                            stay too.
                                        </span>
                                    </span>
                                </label>
                            </FormGroup>

                            <FormGroup
                                v-if="form.subtitle_mode !== 'remove'"
                                label="Image Subtitles"
                                :error="form.errors.burn_forced_image_subtitles"
                            >
                                <label
                                    for="profile_burn_forced_image_subtitles"
                                    class="flex items-start gap-2.5 pt-1"
                                    :class="
                                        burnInNotNeeded
                                            ? 'cursor-not-allowed opacity-60'
                                            : 'cursor-pointer'
                                    "
                                >
                                    <Checkbox
                                        id="profile_burn_forced_image_subtitles"
                                        v-model="
                                            form.burn_forced_image_subtitles
                                        "
                                        :disabled="burnInNotNeeded"
                                        class="mt-0.5"
                                        data-test="profile-burn-forced-checkbox"
                                    />
                                    <span class="flex flex-col">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            Burn forced image subtitles when
                                            re-encoding
                                        </span>
                                        <span
                                            v-if="burnInNotNeeded"
                                            class="text-xs text-muted-foreground"
                                            data-test="burn-in-mkv-note"
                                        >
                                            Not needed for MKV with embedded
                                            subtitles. MKV already keeps image
                                            subtitles (PGS/VobSub).
                                        </span>
                                        <span
                                            v-else
                                            class="text-xs text-muted-foreground"
                                        >
                                            When Cidarr is already re-encoding
                                            the video, draws forced image
                                            subtitles (PGS/VobSub) onto the
                                            picture instead of dropping them.
                                            Never re-encodes video just for
                                            subtitles.
                                        </span>
                                    </span>
                                </label>
                            </FormGroup>

                            <FormGroup
                                v-if="form.subtitle_mode !== 'remove'"
                                label="Languages"
                                :error="
                                    form.errors.subtitle_language_mode ||
                                    form.errors.subtitle_languages
                                "
                            >
                                <div
                                    class="inline-flex rounded-md border border-border p-0.5"
                                    role="radiogroup"
                                    aria-label="Subtitle language filter"
                                >
                                    <button
                                        v-for="option in languageModeOptions"
                                        :key="option.value"
                                        type="button"
                                        role="radio"
                                        :aria-checked="
                                            form.subtitle_language_mode ===
                                            option.value
                                        "
                                        :data-test="`profile-subtitle-language-mode-${option.value}`"
                                        class="rounded-sm px-3 py-1 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :class="
                                            form.subtitle_language_mode ===
                                            option.value
                                                ? 'bg-primary text-primary-foreground'
                                                : 'text-muted-foreground hover:text-foreground'
                                        "
                                        @click="
                                            form.subtitle_language_mode =
                                                option.value
                                        "
                                    >
                                        {{ option.label }}
                                    </button>
                                </div>

                                <div
                                    v-if="form.subtitle_language_mode !== 'all'"
                                    class="mt-3 space-y-1.5"
                                >
                                    <LanguagePicker
                                        id="profile_subtitle_languages"
                                        v-model="form.subtitle_languages"
                                        :options="languageOptions"
                                        :placeholder="
                                            form.subtitle_language_mode ===
                                            'keep'
                                                ? 'Choose subtitle languages to keep (e.g. English, Dutch)'
                                                : 'Choose subtitle languages to remove (e.g. French, German)'
                                        "
                                    />
                                    <p class="text-xs text-muted-foreground">
                                        {{
                                            form.subtitle_language_mode ===
                                            'keep'
                                                ? 'Only subtitles in these languages are kept. Files without them simply end up with no subtitles.'
                                                : 'Subtitles in these languages are dropped. Files with only these languages end up with no subtitles.'
                                        }}
                                    </p>
                                </div>
                            </FormGroup>

                            <div
                                class="rounded-md bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                                data-test="subtitle-outcome-preview"
                            >
                                {{ subtitleOutcomePreview }}
                            </div>
                        </template>
                    </div>

                    <DialogFooter
                        class="flex flex-col-reverse gap-2 border-t border-border px-6 py-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                v-if="editing"
                                type="button"
                                variant="destructive"
                                :disabled="
                                    Boolean(deleteBlockedReason) || deleting
                                "
                                :title="deleteBlockedReason"
                                data-test="delete-profile-button"
                                @click="isDeleteConfirmOpen = true"
                            >
                                Delete
                            </Button>

                            <Button
                                v-if="editing?.isBuiltIn"
                                type="button"
                                variant="outline"
                                :disabled="!editing.isCustomized || resetting"
                                data-test="reset-profile-button"
                                @click="isResetConfirmOpen = true"
                            >
                                <FontAwesomeIcon
                                    :icon="faRotateLeft"
                                    class="size-3.5"
                                />
                                Reset to Defaults
                            </Button>
                        </div>

                        <div class="flex items-center justify-end gap-2">
                            <button
                                type="button"
                                class="flex h-9 items-center gap-1.5 rounded px-2 text-xs font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                :class="
                                    showAdvancedSettings
                                        ? 'bg-warning/15 text-warning hover:bg-warning/20'
                                        : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                                "
                                :aria-pressed="showAdvancedSettings"
                                data-test="profile-modal-advanced-toggle"
                                @click="toggleAdvancedSettings"
                            >
                                <FontAwesomeIcon :icon="faCog" class="size-3" />
                                <span>
                                    {{
                                        showAdvancedSettings
                                            ? 'Hide Advanced'
                                            : 'Show Advanced'
                                    }}
                                </span>
                            </button>

                            <Button
                                type="button"
                                variant="outline"
                                @click="isModalOpen = false"
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                :disabled="form.processing"
                                data-test="save-profile-button"
                            >
                                Save
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isDeleteConfirmOpen"
            :title="`Delete ${editing?.name ?? 'Profile'}`"
            description="Are you sure you want to delete this profile?"
            confirm-label="Delete"
            variant="destructive"
            :loading="deleting"
            @confirm="confirmDelete"
        />

        <ConfirmDialog
            v-model:open="isResetConfirmOpen"
            :title="`Reset ${editing?.name ?? 'Profile'} to Defaults`"
            description="Restore this built-in profile's name and settings back to their default values?"
            confirm-label="Reset to Defaults"
            :loading="resetting"
            @confirm="confirmResetProfile"
        />

        <ConfirmDialog
            v-model:open="isRestoreAllConfirmOpen"
            title="Restore Built-in Profiles"
            description="Recreate any deleted built-in profiles and reset modified built-in profiles back to their defaults. Custom profiles will not be touched."
            confirm-label="Restore Defaults"
            :loading="restoringAll"
            @confirm="confirmRestoreAll"
        />
    </div>
</template>
