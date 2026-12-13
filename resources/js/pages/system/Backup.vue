<script setup lang="ts">
import {
    faCircleInfo,
    faClock,
    faClockRotateLeft,
    faDownload,
    faFloppyDisk,
    faTrashCan,
    faUpload,
    faUser,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BackupController from '@/actions/App/Http/Controllers/System/BackupController';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useDateFormat } from '@/composables/useDateFormat';

type BackupItem = {
    type: 'manual' | 'scheduled';
    typeLabel: string;
    filename: string;
    size: number;
    sizeFormatted: string;
    createdAt: string;
};

defineProps<{
    backupDirectory: string;
    backups: BackupItem[];
}>();

const isBackingUp = ref(false);
const busyKeys = ref<string[]>([]);
const isUploadModalOpen = ref(false);

const uploadForm = useForm<{ backup: File | null }>({
    backup: null,
});

const { formatDateCell, formatDateTime } = useDateFormat();

function backupKey(backup: BackupItem): string {
    return `${backup.type}/${backup.filename}`;
}

function backupNow(): void {
    if (isBackingUp.value) {
        return;
    }

    isBackingUp.value = true;

    router.post(
        BackupController.store.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isBackingUp.value = false;
            },
        },
    );
}

function restoreBackup(backup: BackupItem): void {
    const key = backupKey(backup);

    if (
        busyKeys.value.includes(key) ||
        !window.confirm(
            `Restore ${backup.filename}? This replaces your current database and application key with the contents of this backup.`,
        )
    ) {
        return;
    }

    busyKeys.value = [...busyKeys.value, key];

    router.post(
        BackupController.restore.url({
            type: backup.type,
            filename: backup.filename,
        }),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busyKeys.value = busyKeys.value.filter((item) => item !== key);
            },
        },
    );
}

function deleteBackup(backup: BackupItem): void {
    const key = backupKey(backup);

    if (
        busyKeys.value.includes(key) ||
        !window.confirm(`Delete backup ${backup.filename}?`)
    ) {
        return;
    }

    busyKeys.value = [...busyKeys.value, key];

    router.delete(
        BackupController.destroy.url({
            type: backup.type,
            filename: backup.filename,
        }),
        {
            preserveScroll: true,
            onFinish: () => {
                busyKeys.value = busyKeys.value.filter((item) => item !== key);
            },
        },
    );
}

function onFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    uploadForm.backup = input.files?.[0] ?? null;
    uploadForm.clearErrors();
}

function submitUpload(): void {
    if (!uploadForm.backup || uploadForm.processing) {
        return;
    }

    uploadForm.post(BackupController.restoreUpload.url(), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            isUploadModalOpen.value = false;
            uploadForm.reset();
        },
    });
}
</script>

<template>
    <Head title="Backup" />

    <PageToolbar>
        <PageToolbarButton
            label="Backup Now"
            :icon="faFloppyDisk"
            :is-spinning="isBackingUp"
            data-test="backup-now"
            @click="backupNow"
        />
        <PageToolbarButton
            label="Restore Backup"
            :icon="faUpload"
            data-test="restore-upload-button"
            @click="isUploadModalOpen = true"
        />
    </PageToolbar>

    <PageContentBody>
        <Alert class="mb-5 border-info/30 bg-info/10">
            <FontAwesomeIcon :icon="faCircleInfo" class="text-info" />
            <AlertDescription>
                Backups are stored in
                <code class="font-mono text-xs">{{ backupDirectory }}</code> and
                include both <code>database.sqlite</code> and
                <code>app.key</code>.
            </AlertDescription>
        </Alert>

        <Alert
            v-if="backups.length === 0"
            class="border-info/30 bg-info/10"
            data-test="backups-empty"
        >
            <FontAwesomeIcon :icon="faCircleInfo" class="text-info" />
            <AlertDescription>No backups are available.</AlertDescription>
        </Alert>

        <div
            v-else
            class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
        >
            <table class="w-full text-sm">
                <thead>
                    <tr
                        class="border-b border-border/60 text-left text-xs text-muted-foreground"
                    >
                        <th class="w-10 px-3 py-2.5" />
                        <th class="px-3 py-2.5 font-medium">Name</th>
                        <th class="w-28 px-3 py-2.5 font-medium">Size</th>
                        <th class="w-40 px-3 py-2.5 font-medium">Time</th>
                        <th class="w-28 px-3 py-2.5" />
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="backup in backups"
                        :key="backupKey(backup)"
                        class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                        data-test="backup-row"
                    >
                        <td
                            class="px-3 py-2.5 text-center text-muted-foreground"
                            :title="backup.typeLabel"
                        >
                            <FontAwesomeIcon
                                :icon="
                                    backup.type === 'manual' ? faUser : faClock
                                "
                                class="text-xs"
                            />
                        </td>
                        <td class="px-3 py-2.5">
                            <a
                                :href="
                                    BackupController.download.url({
                                        type: backup.type,
                                        filename: backup.filename,
                                    })
                                "
                                download
                                class="text-link hover:text-link-hover hover:underline"
                                data-test="download-backup"
                            >
                                {{ backup.filename }}
                            </a>
                        </td>
                        <td class="px-3 py-2.5 whitespace-nowrap">
                            {{ backup.sizeFormatted }}
                        </td>
                        <td
                            class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                            :title="formatDateTime(backup.createdAt)"
                        >
                            {{ formatDateCell(backup.createdAt) }}
                        </td>
                        <td class="px-3 py-2.5 text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-3">
                                <a
                                    :href="
                                        BackupController.download.url({
                                            type: backup.type,
                                            filename: backup.filename,
                                        })
                                    "
                                    download
                                    class="text-muted-foreground hover:text-foreground"
                                    :title="`Download ${backup.filename}`"
                                    :aria-label="`Download ${backup.filename}`"
                                >
                                    <FontAwesomeIcon :icon="faDownload" />
                                </a>
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:text-primary disabled:opacity-50"
                                    :disabled="
                                        busyKeys.includes(backupKey(backup))
                                    "
                                    :title="`Restore ${backup.filename}`"
                                    :aria-label="`Restore ${backup.filename}`"
                                    data-test="restore-backup"
                                    @click="restoreBackup(backup)"
                                >
                                    <FontAwesomeIcon
                                        :icon="faClockRotateLeft"
                                    />
                                </button>
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:text-destructive disabled:opacity-50"
                                    :disabled="
                                        busyKeys.includes(backupKey(backup))
                                    "
                                    :title="`Delete ${backup.filename}`"
                                    :aria-label="`Delete ${backup.filename}`"
                                    data-test="delete-backup"
                                    @click="deleteBackup(backup)"
                                >
                                    <FontAwesomeIcon :icon="faTrashCan" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </PageContentBody>

    <Dialog v-model:open="isUploadModalOpen">
        <DialogContent class="sm:max-w-[500px]" data-test="restore-modal">
            <DialogHeader>
                <DialogTitle>Restore Backup</DialogTitle>
                <DialogDescription>
                    Upload a Cidarr backup <code>.zip</code> archive containing
                    <code>database.sqlite</code> and <code>app.key</code>. This
                    replaces your current database and encryption key.
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-4" @submit.prevent="submitUpload">
                <div>
                    <input
                        type="file"
                        accept=".zip,application/zip"
                        class="block w-full cursor-pointer rounded-[4px] border border-input bg-input-background px-3 py-2 text-sm file:mr-3 file:rounded file:border-0 file:bg-muted file:px-2.5 file:py-1 file:text-xs file:font-medium"
                        data-test="restore-file-input"
                        @change="onFileSelected"
                    />
                    <p
                        v-if="uploadForm.errors.backup"
                        class="mt-1.5 text-xs text-danger"
                    >
                        {{ uploadForm.errors.backup }}
                    </p>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="isUploadModalOpen = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="!uploadForm.backup || uploadForm.processing"
                        data-test="confirm-restore-upload"
                    >
                        Restore
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
