<script setup lang="ts">
import { faFloppyDisk } from '@fortawesome/free-solid-svg-icons';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { onMounted, watch } from 'vue';
import MediaManagementController from '@/actions/App/Http/Controllers/Settings/MediaManagementController';
import AdvancedSettingsButton from '@/components/AdvancedSettingsButton.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';
import { usePendingChanges } from '@/composables/usePendingChanges';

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
});

const page = usePage();
const { showAdvancedSettings } = useAdvancedSettings();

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
                    help-text="Existing library files are only analysed until you convert them. When enabled, new files imported by Sonarr or Radarr also wait in Needs Work with their conversion plan instead of converting automatically."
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
