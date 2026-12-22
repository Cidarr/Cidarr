<script setup lang="ts">
import {
    faClone,
    faPlus,
    faRotateLeft,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import ResetProfileController from '@/actions/App/Http/Controllers/Settings/ResetProfileController';
import RestoreDefaultProfilesController from '@/actions/App/Http/Controllers/Settings/RestoreDefaultProfilesController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import TagInput from '@/components/TagInput.vue';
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

type BitrateLimits = {
    uhd: number;
    fhd: number;
    hd: number;
    sd: number;
};

type ProfileItem = {
    id: number;
    name: string;
    builtinKey: string | null;
    isDefault: boolean;
    isBuiltIn: boolean;
    isCustomized: boolean;
    maxLongSide: number | null;
    maxShortSide: number | null;
    maxFrameRate: number | null;
    maxLevel: number;
    videoPreset: string;
    videoCrf: number;
    limitMaxBitrate: boolean;
    bitrateLimits: BitrateLimits;
    arrTags: string[];
    moviesCount: number;
    seriesCount: number;
};

type ResolutionChoice = '720p' | '1080p' | '4k' | 'unlimited';
type FrameRateChoice = '30' | '60' | 'unlimited';

const props = defineProps<{
    profiles: ProfileItem[];
    presets: string[];
    availableTags: string[];
    defaultBitrateLimits: BitrateLimits;
    hasBuiltInDrift: boolean;
}>();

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

const presetLabels: Record<string, string> = {
    ultrafast: 'Ultrafast (largest files)',
    superfast: 'Superfast',
    veryfast: 'Very fast',
    faster: 'Faster',
    fast: 'Fast',
    medium: 'Medium (balanced)',
    slow: 'Slow (~10% smaller)',
    slower: 'Slower',
    veryslow: 'Very slow (smallest files)',
};

const isModalOpen = ref(false);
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
    max_long_side: 1920 as number | null,
    max_short_side: 1080 as number | null,
    max_frame_rate: 30 as number | null,
    video_preset: 'medium',
    video_crf: 22,
    limit_max_bitrate: true,
    max_bitrate_uhd: props.defaultBitrateLimits.uhd,
    max_bitrate_fhd: props.defaultBitrateLimits.fhd,
    max_bitrate_hd: props.defaultBitrateLimits.hd,
    max_bitrate_sd: props.defaultBitrateLimits.sd,
    arr_tags: [] as string[],
});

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
    form.name = cloned ? `${profile.name} (Copy)` : profile.name;
    form.is_default = cloned ? false : profile.isDefault;
    form.max_long_side = profile.maxLongSide;
    form.max_short_side = profile.maxShortSide;
    form.max_frame_rate = profile.maxFrameRate;
    form.video_preset = profile.videoPreset;
    form.video_crf = profile.videoCrf;
    form.limit_max_bitrate = profile.limitMaxBitrate;
    form.max_bitrate_uhd = profile.bitrateLimits.uhd;
    form.max_bitrate_fhd = profile.bitrateLimits.fhd;
    form.max_bitrate_hd = profile.bitrateLimits.hd;
    form.max_bitrate_sd = profile.bitrateLimits.sd;
    form.arr_tags = cloned ? [] : [...profile.arrTags];
    resolutionChoice.value = resolutionFromProfile(profile);
    frameRateChoice.value = frameRateFromProfile(profile);
}

function openAdd(): void {
    editing.value = null;
    form.clearErrors();
    form.name = '';
    form.is_default = false;
    form.max_long_side = 1920;
    form.max_short_side = 1080;
    form.max_frame_rate = 30;
    form.video_preset = 'medium';
    form.video_crf = 22;
    form.limit_max_bitrate = true;
    form.max_bitrate_uhd = props.defaultBitrateLimits.uhd;
    form.max_bitrate_fhd = props.defaultBitrateLimits.fhd;
    form.max_bitrate_hd = props.defaultBitrateLimits.hd;
    form.max_bitrate_sd = props.defaultBitrateLimits.sd;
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
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Profiles" />

        <PageToolbar>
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
                    Profiles define the resolution, frame rate, and quality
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
                                    H.264 L{{
                                        (profile.maxLevel / 10).toFixed(1)
                                    }}
                                    · CRF {{ profile.videoCrf }} ·
                                    {{ profile.videoPreset }}
                                </div>
                            </button>

                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-7 shrink-0 text-muted-foreground hover:text-foreground"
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
                            <Badge variant="secondary">
                                {{ resolutionLabel(profile) }}
                            </Badge>
                            <Badge variant="secondary">
                                {{ frameRateLabel(profile) }}
                            </Badge>
                            <Badge variant="outline">
                                {{
                                    profile.limitMaxBitrate
                                        ? 'Bitrate cap on'
                                        : 'No bitrate cap'
                                }}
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
                class="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-test="profile-modal"
            >
                <DialogHeader>
                    <DialogTitle>
                        {{
                            editing
                                ? `Edit Profile - ${editing.name}`
                                : 'Add Profile'
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        Configure the resolution, frame rate, and video encoding
                        quality used when checking and converting files.
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="save">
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
                        for="profile_is_default"
                        :help-text="
                            editing?.isDefault
                                ? 'This is currently the default profile. Mark another profile as default to switch.'
                                : 'Use this profile when checking and converting library files.'
                        "
                        :error="form.errors.is_default"
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="profile_is_default"
                                v-model="form.is_default"
                                :disabled="Boolean(editing?.isDefault)"
                                data-test="profile-default-checkbox"
                            />
                        </div>
                    </FormGroup>

                    <FormGroup
                        label="Maximum Resolution"
                        for="profile_resolution"
                        :help-text="`Videos above this size are scaled down. Resulting H.264 ceiling: Level ${computedLevel}.`"
                        :error="
                            form.errors.max_long_side ||
                            form.errors.max_short_side
                        "
                    >
                        <Select
                            :model-value="resolutionChoice"
                            @update:model-value="
                                (value) => applyResolutionChoice(String(value))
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
                        help-text="Videos above this frame rate are reduced cleanly by an integer divisor."
                        :error="form.errors.max_frame_rate"
                    >
                        <Select
                            :model-value="frameRateChoice"
                            @update:model-value="
                                (value) => applyFrameRateChoice(String(value))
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
                        label="Quality (CRF)"
                        for="profile_crf"
                        help-text="Constant Rate Factor (14–32). Lower numbers preserve more detail and make larger files; 22 is the default."
                        :error="form.errors.video_crf"
                    >
                        <Input
                            id="profile_crf"
                            v-model.number="form.video_crf"
                            type="number"
                            min="14"
                            max="32"
                            required
                            data-test="profile-crf-input"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Encoding Speed"
                        for="profile_preset"
                        help-text="Slower x264 presets compress better at the same CRF — slow makes files roughly 10% smaller than medium."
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
                                    {{ presetLabels[preset] ?? preset }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        label="Limit Maximum Bitrate"
                        for="profile_limit_max_bitrate"
                        help-text="Caps peak video bitrate per resolution so weak clients and remote streams do not buffer. Turn off to let CRF decide freely."
                        :error="form.errors.limit_max_bitrate"
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="profile_limit_max_bitrate"
                                v-model="form.limit_max_bitrate"
                                data-test="profile-limit-bitrate-checkbox"
                            />
                        </div>
                    </FormGroup>

                    <FormGroup
                        v-if="form.limit_max_bitrate"
                        label="Max Bitrate (kb/s)"
                        help-text="Peak bitrate limit for each resolution tier when re-encoding."
                        :error="
                            form.errors.max_bitrate_uhd ||
                            form.errors.max_bitrate_fhd ||
                            form.errors.max_bitrate_hd ||
                            form.errors.max_bitrate_sd
                        "
                    >
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label
                                    for="profile_bitrate_uhd"
                                    class="mb-1 block text-xs font-medium text-muted-foreground"
                                >
                                    4K (&gt; 1080p)
                                </label>
                                <Input
                                    id="profile_bitrate_uhd"
                                    v-model.number="form.max_bitrate_uhd"
                                    type="number"
                                    min="250"
                                    max="100000"
                                    required
                                    data-test="profile-bitrate-uhd-input"
                                />
                            </div>
                            <div>
                                <label
                                    for="profile_bitrate_fhd"
                                    class="mb-1 block text-xs font-medium text-muted-foreground"
                                >
                                    1080p (&gt; 720p)
                                </label>
                                <Input
                                    id="profile_bitrate_fhd"
                                    v-model.number="form.max_bitrate_fhd"
                                    type="number"
                                    min="250"
                                    max="100000"
                                    required
                                    data-test="profile-bitrate-fhd-input"
                                />
                            </div>
                            <div>
                                <label
                                    for="profile_bitrate_hd"
                                    class="mb-1 block text-xs font-medium text-muted-foreground"
                                >
                                    720p (&gt; 576p)
                                </label>
                                <Input
                                    id="profile_bitrate_hd"
                                    v-model.number="form.max_bitrate_hd"
                                    type="number"
                                    min="250"
                                    max="100000"
                                    required
                                    data-test="profile-bitrate-hd-input"
                                />
                            </div>
                            <div>
                                <label
                                    for="profile_bitrate_sd"
                                    class="mb-1 block text-xs font-medium text-muted-foreground"
                                >
                                    SD (≤ 576p)
                                </label>
                                <Input
                                    id="profile_bitrate_sd"
                                    v-model.number="form.max_bitrate_sd"
                                    type="number"
                                    min="250"
                                    max="100000"
                                    required
                                    data-test="profile-bitrate-sd-input"
                                />
                            </div>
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
                            This is the default profile — it already applies to
                            all movies and series that don't match another
                            profile by tag or manual override.
                        </p>
                        <TagInput
                            v-else
                            id="profile_arr_tags"
                            v-model="form.arr_tags"
                            :suggestions="availableTags"
                            :used-by-other-profile="tagsUsedByOtherProfiles"
                            placeholder="Pick a synced tag or type one and press Enter"
                            data-test="profile-arr-tags-input"
                        />
                    </FormGroup>

                    <DialogFooter
                        class="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:items-center sm:justify-between"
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
