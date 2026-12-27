<script setup lang="ts">
import { faFloppyDisk } from '@fortawesome/free-solid-svg-icons';
import { Head, useForm, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, toRaw, watch } from 'vue';
import MediaManagementController from '@/actions/App/Http/Controllers/Settings/MediaManagementController';
import AdvancedSettingsButton from '@/components/AdvancedSettingsButton.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import HoursSelect from '@/components/HoursSelect.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';
import { useDateFormat } from '@/composables/useDateFormat';
import { usePendingChanges } from '@/composables/usePendingChanges';

type QueueOrder = 'new_imports_first' | 'oldest_first';

type Hours = { start: string; end: string };

type Weekday =
    | 'monday'
    | 'tuesday'
    | 'wednesday'
    | 'thursday'
    | 'friday'
    | 'saturday'
    | 'sunday';

type ConversionSchedule = {
    mode: 'always' | 'daily' | 'weekly';
    daily: Hours;
    weekly: Record<Weekday, Hours & { enabled: boolean }>;
};

const props = defineProps<{
    requireApproval: boolean;
    recycleBin: boolean;
    recycleBinCleanupDays: number;
    skipFreeSpaceCheck: boolean;
    minimumFreeSpaceMb: number;
    preserveFileDate: boolean;
    setPermissions: boolean;
    chmodFile: string;
    chownGroup: string;
    allowForceReencode: boolean;
    queueOrder: QueueOrder;
    schedule: ConversionSchedule;
    timezone: string;
    serverTime: string;
}>();

const form = useForm({
    require_approval: props.requireApproval,
    recycle_bin: props.recycleBin,
    recycle_bin_cleanup_days: props.recycleBinCleanupDays,
    skip_free_space_check: props.skipFreeSpaceCheck,
    minimum_free_space_mb: props.minimumFreeSpaceMb,
    preserve_file_date: props.preserveFileDate,
    set_permissions: props.setPermissions,
    chmod_file: props.chmodFile,
    chown_group: props.chownGroup,
    allow_force_reencode: props.allowForceReencode,
    queue_order: props.queueOrder,
    schedule: structuredClone(toRaw(props.schedule)),
});

const queueOrders: { value: QueueOrder; label: string }[] = [
    { value: 'new_imports_first', label: 'New imports first' },
    { value: 'oldest_first', label: 'In the order added' },
];

const scheduleModes: { value: ConversionSchedule['mode']; label: string }[] = [
    { value: 'always', label: 'Always' },
    { value: 'daily', label: 'Same hours every day' },
    { value: 'weekly', label: 'Different hours per weekday' },
];

const weekdays: { key: Weekday; label: string }[] = [
    { key: 'monday', label: 'Monday' },
    { key: 'tuesday', label: 'Tuesday' },
    { key: 'wednesday', label: 'Wednesday' },
    { key: 'thursday', label: 'Thursday' },
    { key: 'friday', label: 'Friday' },
    { key: 'saturday', label: 'Saturday' },
    { key: 'sunday', label: 'Sunday' },
];

const selectedQueueOrder = computed(() =>
    queueOrders.find((order) => order.value === form.queue_order),
);

const selectedScheduleMode = computed(() =>
    scheduleModes.find((mode) => mode.value === form.schedule.mode),
);

const scheduleErrors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function hoursError(key: string): string | undefined {
    return (
        scheduleErrors.value[`schedule.${key}.start`] ??
        scheduleErrors.value[`schedule.${key}.end`]
    );
}

const page = usePage();
const { showAdvancedSettings } = useAdvancedSettings();
const { formatTimeOfDay } = useDateFormat();

usePoll(30_000, { only: ['serverTime'] });

function revealAdvancedFromQuery(): void {
    const queryString = page.url.split('?')[1] ?? '';

    if (new URLSearchParams(queryString).get('advanced') === '1') {
        showAdvancedSettings.value = true;
    }
}

onMounted(() => {
    revealAdvancedFromQuery();
});

watch(
    () => page.url,
    () => {
        revealAdvancedFromQuery();
    },
);
const {
    isModalOpen: isPendingChangesOpen,
    stay: stayOnPage,
    discardAndLeave,
} = usePendingChanges(() => form.isDirty);

const advancedFields = [
    'skip_free_space_check',
    'minimum_free_space_mb',
    'set_permissions',
    'chmod_file',
    'chown_group',
    'allow_force_reencode',
] as const;

function submit(): void {
    form.put(MediaManagementController.update.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults();
        },
        onError: (errors) => {
            if (advancedFields.some((field) => field in errors)) {
                showAdvancedSettings.value = true;
            }
        },
    });
}
</script>

<template>
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
        <Head title="Media Management" />

        <PageToolbar>
            <AdvancedSettingsButton />
            <PageToolbarButton
                type="submit"
                :label="form.isDirty ? 'Save Changes' : 'No Changes'"
                :icon="faFloppyDisk"
                :is-spinning="form.processing"
                :is-disabled="!form.isDirty"
                data-test="save-media-management-button"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet legend="New Imports">
                <FormGroup
                    label="Approve Before Converting"
                    for="require_approval"
                    help-text="When on, new imports from Sonarr and Radarr wait in Needs Work, where you can see what Cidarr will change and start the conversion yourself. When off, they are converted automatically. Files that were already in your library are only converted when you choose to."
                    :error="form.errors.require_approval"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="require_approval"
                            v-model="form.require_approval"
                            data-test="require-approval-checkbox"
                        />
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet legend="Queue">
                <FormGroup
                    label="Queue Order"
                    for="queue_order"
                    help-text="Choose New imports first to watch new downloads sooner: they go before files you queued from your library, newest first. Choose In the order added to convert every file in turn. Either way, you can move a file to the top on the Queue page."
                    :error="form.errors.queue_order"
                >
                    <Select v-model="form.queue_order">
                        <SelectTrigger
                            id="queue_order"
                            data-test="queue-order-select"
                        >
                            <SelectValue>
                                {{ selectedQueueOrder?.label }}
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="order in queueOrders"
                                :key="order.value"
                                :value="order.value"
                            >
                                {{ order.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormGroup>
            </FieldSet>

            <FieldSet legend="Conversion Hours">
                <FormGroup
                    label="Convert"
                    for="schedule_mode"
                    help-text="Converting uses a lot of processing power. Set hours to keep your server free at busy times. Outside these hours, new files wait in the queue and a running conversion pauses until the hours start again. Use Convert Now on the Queue page for a file that can't wait."
                    :error="scheduleErrors['schedule.mode']"
                >
                    <Select v-model="form.schedule.mode">
                        <SelectTrigger
                            id="schedule_mode"
                            data-test="schedule-mode-select"
                        >
                            <SelectValue>
                                {{ selectedScheduleMode?.label }}
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="mode in scheduleModes"
                                :key="mode.value"
                                :value="mode.value"
                            >
                                {{ mode.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormGroup>

                <FormGroup
                    v-if="form.schedule.mode !== 'always'"
                    label="Hours"
                    size="medium"
                    :error="
                        form.schedule.mode === 'daily'
                            ? hoursError('daily')
                            : scheduleErrors['schedule.weekly']
                    "
                >
                    <HoursSelect
                        v-if="form.schedule.mode === 'daily'"
                        v-model:start="form.schedule.daily.start"
                        v-model:end="form.schedule.daily.end"
                        label="Daily"
                        :has-error="Boolean(hoursError('daily'))"
                        data-test="schedule-daily"
                    />

                    <div v-else class="flex flex-col gap-2">
                        <div v-for="day in weekdays" :key="day.key">
                            <div
                                class="flex min-h-[35px] flex-wrap items-center gap-2"
                                :data-test="`schedule-${day.key}`"
                            >
                                <label
                                    class="flex w-28 items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        v-model="
                                            form.schedule.weekly[day.key]
                                                .enabled
                                        "
                                    />
                                    {{ day.label }}
                                </label>
                                <HoursSelect
                                    v-if="form.schedule.weekly[day.key].enabled"
                                    v-model:start="
                                        form.schedule.weekly[day.key].start
                                    "
                                    v-model:end="
                                        form.schedule.weekly[day.key].end
                                    "
                                    :label="day.label"
                                    :has-error="
                                        Boolean(hoursError(`weekly.${day.key}`))
                                    "
                                />
                                <span
                                    v-else
                                    class="text-sm text-muted-foreground"
                                >
                                    Off
                                </span>
                            </div>
                            <FormInputHelpText
                                v-if="hoursError(`weekly.${day.key}`)"
                                variant="error"
                            >
                                {{ hoursError(`weekly.${day.key}`) }}
                            </FormInputHelpText>
                        </div>
                    </div>

                    <FormInputHelpText>
                        Hours use the server's clock, now
                        {{ formatTimeOfDay(serverTime) }} ({{ timezone }}). Is
                        that wrong? Set TZ on the Cidarr container.
                    </FormInputHelpText>
                </FormGroup>
            </FieldSet>

            <FieldSet legend="File Management">
                <FormGroup
                    label="Recycle Bin"
                    for="recycle_bin"
                    help-text="Move original files into a hidden .cidarr-recycle folder on the same volume instead of deleting them, so they stay out of your media library and can be restored from Activity → History."
                    :error="form.errors.recycle_bin"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="recycle_bin"
                            v-model="form.recycle_bin"
                            data-test="recycle-bin-checkbox"
                        />
                    </div>
                </FormGroup>

                <FormGroup
                    v-if="form.recycle_bin"
                    label="Recycle Bin Cleanup"
                    for="recycle_bin_cleanup_days"
                    help-text="Files in the recycle bin older than the selected number of days will be cleaned up automatically. Set to 0 to disable automatic cleanup."
                    :error="form.errors.recycle_bin_cleanup_days"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            id="recycle_bin_cleanup_days"
                            v-model.number="form.recycle_bin_cleanup_days"
                            type="number"
                            min="0"
                            max="3650"
                            class="w-32"
                            :aria-invalid="
                                Boolean(form.errors.recycle_bin_cleanup_days)
                            "
                            data-test="recycle-bin-cleanup-days-input"
                        />
                        <span class="text-sm text-muted-foreground">days</span>
                    </div>
                </FormGroup>

                <FormGroup
                    label="Preserve File Date"
                    for="preserve_file_date"
                    help-text="Keep the original file's modification date on converted files so Plex and Jellyfin don't flood Recently Added with older titles."
                    :error="form.errors.preserve_file_date"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="preserve_file_date"
                            v-model="form.preserve_file_date"
                            data-test="preserve-file-date-checkbox"
                        />
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet v-if="showAdvancedSettings" legend="Converting">
                <FormGroup
                    label="Force Re-encode"
                    for="allow_force_reencode"
                    help-text="Show a Force Re-encode button on movie and episode pages. It encodes the video again even when the file already matches its profile. Every re-encode loses some quality."
                    :error="form.errors.allow_force_reencode"
                    is-advanced
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="allow_force_reencode"
                            v-model="form.allow_force_reencode"
                            data-test="allow-force-reencode-checkbox"
                        />
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet v-if="showAdvancedSettings" legend="Disk Space">
                <FormGroup
                    label="Skip Free Space Check"
                    for="skip_free_space_check"
                    help-text="Use when Cidarr is unable to detect free space from your media volumes."
                    :error="form.errors.skip_free_space_check"
                    is-advanced
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="skip_free_space_check"
                            v-model="form.skip_free_space_check"
                            data-test="skip-free-space-check-checkbox"
                        />
                    </div>
                </FormGroup>

                <FormGroup
                    v-if="!form.skip_free_space_check"
                    label="Minimum Free Space"
                    for="minimum_free_space_mb"
                    help-text="Conversion will fail before starting if less than the source file size plus this buffer is available on disk."
                    :error="form.errors.minimum_free_space_mb"
                    is-advanced
                >
                    <div class="flex items-center gap-2">
                        <Input
                            id="minimum_free_space_mb"
                            v-model.number="form.minimum_free_space_mb"
                            type="number"
                            min="0"
                            max="1048576"
                            class="w-32"
                            :aria-invalid="
                                Boolean(form.errors.minimum_free_space_mb)
                            "
                            data-test="minimum-free-space-input"
                        />
                        <span class="text-sm text-muted-foreground">MB</span>
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet v-if="showAdvancedSettings" legend="Permissions">
                <FormGroup
                    label="Set Permissions"
                    for="set_permissions"
                    help-text="Apply chmod and optional group ownership to converted files after replacing the original."
                    :error="form.errors.set_permissions"
                    is-advanced
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="set_permissions"
                            v-model="form.set_permissions"
                            data-test="set-permissions-checkbox"
                        />
                    </div>
                </FormGroup>

                <FormGroup
                    v-if="form.set_permissions"
                    label="chmod File"
                    for="chmod_file"
                    help-text="Octal permissions applied to converted files (e.g. 0664 for rw-rw-r--)."
                    :error="form.errors.chmod_file"
                    is-advanced
                >
                    <Input
                        id="chmod_file"
                        v-model="form.chmod_file"
                        class="w-32 font-mono"
                        placeholder="0664"
                        :aria-invalid="Boolean(form.errors.chmod_file)"
                        data-test="chmod-file-input"
                    />
                </FormGroup>

                <FormGroup
                    v-if="form.set_permissions"
                    label="chown Group"
                    for="chown_group"
                    help-text="Optional group name or numeric GID to assign to converted files. Leave empty to keep the default group."
                    :error="form.errors.chown_group"
                    is-advanced
                >
                    <Input
                        id="chown_group"
                        v-model="form.chown_group"
                        class="w-48"
                        placeholder="media"
                        :aria-invalid="Boolean(form.errors.chown_group)"
                        data-test="chown-group-input"
                    />
                </FormGroup>
            </FieldSet>
        </PageContentBody>

        <PendingChangesModal
            v-model:open="isPendingChangesOpen"
            @stay="stayOnPage"
            @discard="discardAndLeave"
        />
    </form>
</template>
