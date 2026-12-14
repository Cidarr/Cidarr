<script setup lang="ts">
import {
    faArrowsRotate,
    faCircleInfo,
    faClock,
    faClockRotateLeft,
    faDownload,
    faFloppyDisk,
    faSpinner,
    faTrashCan,
    faTriangleExclamation,
    faUpload,
    faUser,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import BackupController from '@/actions/App/Http/Controllers/System/BackupController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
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
import { edit as editGeneral } from '@/routes/settings/general';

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
    activeQueueCount: number;
    backups: BackupItem[];
}>();

const isRefreshing = ref(false);
const isBackingUp = ref(false);
const busyKeys = ref<string[]>([]);
const isUploadModalOpen = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);
const confirmRestoreTarget = ref<BackupItem | null>(null);
const confirmDeleteTarget = ref<BackupItem | null>(null);

const uploadForm = useForm<{ backup: File | null }>({
    backup: null,
});

const { formatDateCell, formatDateTime } = useDateFormat();

const isRestoreDialogOpen = computed({
    get: () => confirmRestoreTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            confirmRestoreTarget.value = null;
        }
    },
});

const isDeleteDialogOpen = computed({
    get: () => confirmDeleteTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            confirmDeleteTarget.value = null;
        }
    },
});

const isRestoreLoading = computed(
    () =>
        confirmRestoreTarget.value !== null &&
        busyKeys.value.includes(backupKey(confirmRestoreTarget.value)),
);

const isDeleteLoading = computed(
    () =>
        confirmDeleteTarget.value !== null &&
        busyKeys.value.includes(backupKey(confirmDeleteTarget.value)),
);

watch(isUploadModalOpen, (open) => {
    if (!open) {
        uploadForm.reset();
        uploadForm.clearErrors();

        if (fileInput.value) {
            fileInput.value.value = '';
        }
    }
});

function backupKey(backup: BackupItem): string {
    return `${backup.type}/${backup.filename}`;
}

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['backups', 'activeQueueCount'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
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

function requestRestore(backup: BackupItem): void {
    if (busyKeys.value.includes(backupKey(backup))) {
        return;
    }

    confirmRestoreTarget.value = backup;
}

function confirmRestore(): void {
    const backup = confirmRestoreTarget.value;

    if (!backup) {
        return;
    }

    const key = backupKey(backup);

    if (busyKeys.value.includes(key)) {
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
            onSuccess: () => {
                confirmRestoreTarget.value = null;
            },
            onFinish: () => {
                busyKeys.value = busyKeys.value.filter((item) => item !== key);
            },
        },
    );
}

function requestDelete(backup: BackupItem): void {
    if (busyKeys.value.includes(backupKey(backup))) {
        return;
    }

    confirmDeleteTarget.value = backup;
}

function confirmDelete(): void {
    const backup = confirmDeleteTarget.value;

    if (!backup) {
        return;
    }

    const key = backupKey(backup);

    if (busyKeys.value.includes(key)) {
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
            onSuccess: () => {
                confirmDeleteTarget.value = null;
            },
            onFinish: () => {
                busyKeys.value = busyKeys.value.filter((item) => item !== key);
            },
        },
    );
}

function handleUploadModalOpenChange(open: boolean): void {
    if (!open && uploadForm.processing) {
        return;
    }

    isUploadModalOpen.value = open;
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
        },
    });
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Backup" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                data-test="refresh-backups"
                @click="refresh"
            />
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
                <AlertDescription class="space-y-1">
                    <div>
                        Backups are stored in
                        <code class="font-mono text-xs break-all">{{
                            backupDirectory
                        }}</code>
                        and include both <code>database.sqlite</code> and
                        <code>app.key</code>.
                    </div>
                    <div>
                        Backup schedule and retention can be configured in
                        <Link
                            :href="editGeneral()"
                            class="text-link hover:text-link-hover hover:underline"
                        >
                            General Settings </Link
                        >.
                    </div>
                </AlertDescription>
            </Alert>

            <EmptyState
                v-if="backups.length === 0"
                :icon="faFloppyDisk"
                title="No backups available"
                description="Create a manual backup now or configure automatic backups in General Settings."
                data-test="backups-empty"
            >
                <template #actions>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="isBackingUp"
                        @click="backupNow"
                    >
                        <FontAwesomeIcon
                            :icon="isBackingUp ? faSpinner : faFloppyDisk"
                            :spin="isBackingUp"
                        />
                        Backup Now
                    </Button>
                </template>
            </EmptyState>

            <div
                v-else
                class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <table class="w-full min-w-[540px] text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/60 text-left text-xs text-muted-foreground"
                        >
                            <th class="w-10 px-3 py-2.5" />
                            <th class="px-3 py-2.5 font-medium">Name</th>
                            <th class="w-28 px-3 py-2.5 font-medium">Size</th>
                            <th class="w-40 px-3 py-2.5 font-medium">Time</th>
                            <th class="w-32 px-3 py-2.5" />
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
                                        backup.type === 'manual'
                                            ? faUser
                                            : faClock
                                    "
                                    class="text-xs"
                                />
                            </td>
                            <td class="px-3 py-2.5 break-all">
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
                            <td
                                class="px-3 py-2.5 text-right whitespace-nowrap"
                            >
                                <div class="inline-flex items-center gap-1">
                                    <a
                                        :href="
                                            BackupController.download.url({
                                                type: backup.type,
                                                filename: backup.filename,
                                            })
                                        "
                                        download
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :title="`Download ${backup.filename}`"
                                        :aria-label="`Download ${backup.filename}`"
                                    >
                                        <FontAwesomeIcon :icon="faDownload" />
                                    </a>
                                    <button
                                        type="button"
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                        :disabled="
                                            busyKeys.includes(backupKey(backup))
                                        "
                                        :title="`Restore ${backup.filename}`"
                                        :aria-label="`Restore ${backup.filename}`"
                                        data-test="restore-backup"
                                        @click="requestRestore(backup)"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faClockRotateLeft"
                                        />
                                    </button>
                                    <button
                                        type="button"
                                        class="inline-flex size-8 items-center justify-center rounded-[4px] text-muted-foreground hover:bg-accent hover:text-destructive focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                                        :disabled="
                                            busyKeys.includes(backupKey(backup))
                                        "
                                        :title="`Delete ${backup.filename}`"
                                        :aria-label="`Delete ${backup.filename}`"
                                        data-test="delete-backup"
                                        @click="requestDelete(backup)"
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

        <ConfirmDialog
            v-model:open="isRestoreDialogOpen"
            title="Restore backup?"
            :description="
                confirmRestoreTarget
                    ? `Restore ${confirmRestoreTarget.filename}? This replaces your current database and encryption key.`
                    : ''
            "
            confirm-label="Restore Backup"
            variant="destructive"
            :loading="isRestoreLoading"
            @confirm="confirmRestore"
        >
            <div class="space-y-2.5">
                <Alert
                    v-if="activeQueueCount > 0"
                    class="border-destructive/40 bg-destructive/10 text-destructive"
                    data-test="restore-active-queue-warning"
                >
                    <FontAwesomeIcon :icon="faTriangleExclamation" />
                    <AlertDescription>
                        {{
                            activeQueueCount === 1
                                ? '1 active conversion is currently in the queue.'
                                : `${activeQueueCount} active conversions are currently in the queue.`
                        }}
                        Restoring a backup will disrupt active jobs.
                    </AlertDescription>
                </Alert>
                <Alert class="border-warning/40 bg-warning/10">
                    <FontAwesomeIcon
                        :icon="faTriangleExclamation"
                        class="text-warning"
                    />
                    <AlertDescription>
                        Replacing <code>app.key</code> and
                        <code>database.sqlite</code> may sign you out. You may
                        need to sign back in after restoring.
                    </AlertDescription>
                </Alert>
            </div>
        </ConfirmDialog>

        <ConfirmDialog
            v-model:open="isDeleteDialogOpen"
            title="Delete backup?"
            :description="
                confirmDeleteTarget
                    ? `Delete ${confirmDeleteTarget.filename}? This cannot be undone.`
                    : ''
            "
            confirm-label="Delete"
            variant="destructive"
            :loading="isDeleteLoading"
            @confirm="confirmDelete"
        />

        <Dialog
            :open="isUploadModalOpen"
            @update:open="handleUploadModalOpenChange"
        >
            <DialogContent
                class="sm:max-w-[500px]"
                :show-close-button="!uploadForm.processing"
                data-test="restore-modal"
                @escape-key-down="
                    (event) => {
                        if (uploadForm.processing) {
                            event.preventDefault();
                        }
                    }
                "
                @interact-outside="
                    (event) => {
                        if (uploadForm.processing) {
                            event.preventDefault();
                        }
                    }
                "
            >
                <DialogHeader>
                    <DialogTitle>Restore Backup</DialogTitle>
                    <DialogDescription>
                        Upload a Cidarr backup <code>.zip</code> archive
                        containing <code>database.sqlite</code> and
                        <code>app.key</code>. This replaces your current
                        database and encryption key.
                    </DialogDescription>
                </DialogHeader>

                <div class="space-y-2.5">
                    <Alert
                        v-if="activeQueueCount > 0"
                        class="border-destructive/40 bg-destructive/10 text-destructive"
                    >
                        <FontAwesomeIcon :icon="faTriangleExclamation" />
                        <AlertDescription>
                            {{
                                activeQueueCount === 1
                                    ? '1 active conversion is currently in the queue.'
                                    : `${activeQueueCount} active conversions are currently in the queue.`
                            }}
                            Restoring a backup will disrupt active jobs.
                        </AlertDescription>
                    </Alert>
                    <Alert class="border-warning/40 bg-warning/10">
                        <FontAwesomeIcon
                            :icon="faTriangleExclamation"
                            class="text-warning"
                        />
                        <AlertDescription>
                            Restoring replaces <code>app.key</code> and may sign
                            you out.
                        </AlertDescription>
                    </Alert>
                </div>

                <form class="space-y-4" @submit.prevent="submitUpload">
                    <div>
                        <input
                            ref="fileInput"
                            type="file"
                            accept=".zip,application/zip"
                            :disabled="uploadForm.processing"
                            class="block w-full cursor-pointer rounded-[4px] border border-input bg-input-background px-3 py-2 text-sm file:mr-3 file:rounded file:border-0 file:bg-muted file:px-2.5 file:py-1 file:text-xs file:font-medium disabled:opacity-50"
                            data-test="restore-file-input"
                            @change="onFileSelected"
                        />
                        <p
                            v-if="uploadForm.errors.backup"
                            role="alert"
                            class="mt-1.5 text-xs text-destructive"
                        >
                            {{ uploadForm.errors.backup }}
                        </p>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="uploadForm.processing"
                            @click="handleUploadModalOpenChange(false)"
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="
                                !uploadForm.backup || uploadForm.processing
                            "
                            data-test="confirm-restore-upload"
                        >
                            <FontAwesomeIcon
                                v-if="uploadForm.processing"
                                :icon="faSpinner"
                                spin
                            />
                            {{
                                uploadForm.processing ? 'Restoring…' : 'Restore'
                            }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
