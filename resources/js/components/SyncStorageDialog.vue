<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import SyncStorageController from '@/actions/App/Http/Controllers/Settings/SyncStorageController';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes } from '@/lib/formatBytes';

type SyncScope = 'all' | 'converted';

type SyncPreview = {
    files: number;
    size: number;
    newFiles: number;
    newSize: number;
    removedFiles: number;
    storedSize: number;
    storageLimit: number | null;
};

type SyncPreviews = Record<SyncScope, SyncPreview> & {
    storageError: string | null;
};

const props = defineProps<{
    connections: { id: number; name: string }[];
    isFirstSync?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const connectionId = ref('');
const scope = ref<SyncScope>('all');
const deleteRemoved = ref(false);
const previews = ref<SyncPreviews | null>(null);
const previewFailed = ref(false);
const isSyncing = ref(false);

const http = useHttp<Record<string, never>, SyncPreviews>({});

const connection = computed(() =>
    props.connections.find((item) => String(item.id) === connectionId.value),
);

const preview = computed(() => previews.value?.[scope.value] ?? null);

const exceedsLimit = computed(
    () =>
        preview.value !== null &&
        preview.value.storageLimit !== null &&
        preview.value.newFiles > 0 &&
        preview.value.storedSize + preview.value.newSize >
            preview.value.storageLimit,
);

watch(
    open,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        connectionId.value = String(props.connections[0]?.id ?? '');
        scope.value = 'all';
        deleteRemoved.value = false;
        loadPreview();
    },
    { immediate: true },
);

function changeConnection(id: string): void {
    connectionId.value = id;
    deleteRemoved.value = false;
    loadPreview();
}

function loadPreview(): void {
    previews.value = null;
    previewFailed.value = false;

    if (!connection.value) {
        return;
    }

    const fail = () => {
        previewFailed.value = true;
    };

    http.get(SyncStorageController.show.url(connection.value.id), {
        onSuccess: (response) => {
            previews.value = response;
        },
        onHttpException: fail,
        onNetworkError: fail,
    }).catch(fail);
}

function formatFiles(count: number): string {
    return `${count.toLocaleString()} ${count === 1 ? 'file' : 'files'}`;
}

function sync(): void {
    if (!connection.value || isSyncing.value) {
        return;
    }

    isSyncing.value = true;

    router.post(
        SyncStorageController.store.url(connection.value.id),
        { scope: scope.value, delete_removed: deleteRemoved.value },
        {
            onSuccess: () => {
                open.value = false;
            },
            onFinish: () => {
                isSyncing.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>
                    {{
                        isFirstSync
                            ? 'Upload the Files You Already Have?'
                            : 'Upload Missing'
                    }}
                </DialogTitle>
                <DialogDescription>
                    <template v-if="isFirstSync">
                        The connection is saved. You can upload your current
                        library now, or do it later with Upload Missing in
                        Activity → Uploads.
                    </template>
                    <template v-else>
                        Cidarr checks
                        {{
                            connections.length === 1
                                ? connection?.name
                                : 'your storage'
                        }}
                        and uploads the files that are not there yet.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <div class="flex flex-col gap-4">
                <div
                    v-if="connections.length > 1"
                    class="flex flex-col gap-1.5"
                >
                    <label for="sync_connection" class="font-bold"
                        >Connection</label
                    >
                    <Select
                        :model-value="connectionId"
                        @update:model-value="changeConnection(String($event))"
                    >
                        <SelectTrigger id="sync_connection">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="item in connections"
                                :key="item.id"
                                :value="String(item.id)"
                            >
                                {{ item.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="sync_scope" class="font-bold">Files</label>
                    <Select v-model="scope">
                        <SelectTrigger id="sync_scope">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                All files that match their profile
                            </SelectItem>
                            <SelectItem value="converted">
                                Only files converted by Cidarr
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div
                    class="min-h-[74px] rounded-[4px] border border-border bg-card p-3 tabular-nums"
                    aria-live="polite"
                    data-test="sync-preview"
                >
                    <div v-if="previewFailed" class="text-danger">
                        Cidarr could not count the files. You can still start
                        the upload.
                    </div>
                    <div
                        v-else-if="preview === null"
                        class="flex items-center gap-2 text-muted-foreground"
                    >
                        <Spinner />
                        Checking your storage…
                    </div>
                    <template v-else>
                        <div class="text-lg">
                            <template v-if="preview.newFiles > 0">
                                {{ formatFiles(preview.newFiles) }} to upload,
                                {{ formatBytes(preview.newSize) }}
                            </template>
                            <template v-else>Nothing new to upload</template>
                        </div>
                        <div
                            v-if="preview.files === 0"
                            class="text-muted-foreground"
                        >
                            {{
                                scope === 'converted'
                                    ? 'No converted files'
                                    : 'No files that match their profile'
                            }}
                            were found in the profiles and libraries you chose
                            for this connection.
                        </div>
                        <div v-else class="text-muted-foreground">
                            {{ formatFiles(preview.files) }} in your library
                            {{ preview.files === 1 ? 'matches' : 'match' }} this
                            connection, {{ formatBytes(preview.size) }} in total
                        </div>
                        <div
                            v-if="previews?.storageError"
                            class="mt-2 break-words text-warning"
                            data-test="sync-storage-error"
                        >
                            {{ previews.storageError }} Cidarr could not check
                            which files are still there, so files that were
                            deleted from the storage are not counted.
                        </div>
                        <div v-if="exceedsLimit" class="mt-2 text-warning">
                            This goes over your storage limit of
                            {{ formatBytes(preview.storageLimit) }}. Uploading
                            stops when the limit is reached.
                        </div>
                    </template>
                </div>

                <label
                    v-if="preview !== null && preview.removedFiles > 0"
                    class="flex cursor-pointer items-start gap-2.5"
                >
                    <Checkbox v-model="deleteRemoved" class="mt-0.5" />
                    <span>
                        Also delete
                        {{
                            preview.removedFiles === 1
                                ? 'the uploaded copy of 1 file that is'
                                : `the uploaded copies of ${formatFiles(preview.removedFiles)} that are`
                        }}
                        no longer in your library
                    </span>
                </label>
            </div>

            <DialogFooter>
                <Button type="button" variant="outline" @click="open = false">
                    {{ isFirstSync ? 'Not Now' : 'Cancel' }}
                </Button>
                <Button
                    type="button"
                    :disabled="
                        isSyncing ||
                        (preview === null && !previewFailed) ||
                        (isFirstSync && preview?.newFiles === 0)
                    "
                    data-test="start-sync"
                    @click="sync"
                >
                    <Spinner v-if="isSyncing" />
                    Upload
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
