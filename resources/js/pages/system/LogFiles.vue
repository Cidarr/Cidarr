<script setup lang="ts">
import {
    faArrowsRotate,
    faCheck,
    faCircleInfo,
    faCopy,
    faDownload,
    faEye,
    faFileLines,
    faTrashCan,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, nextTick, ref } from 'vue';
import LogFilesController from '@/actions/App/Http/Controllers/System/LogFilesController';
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
import { Spinner } from '@/components/ui/spinner';
import { useDateFormat } from '@/composables/useDateFormat';
import { edit as editGeneral } from '@/routes/settings/general';

type LogFile = {
    filename: string;
    size: number;
    sizeFormatted: string;
    lastModified: string;
    lastModifiedHuman: string;
};

type LogFileTail = {
    filename: string;
    content: string;
    size: number;
    sizeFormatted: string;
    truncated: boolean;
    shownBytesFormatted: string;
};

const props = defineProps<{
    logDirectory: string;
    logLevel: string;
    files: LogFile[];
}>();

const isRefreshing = ref(false);
const isClearing = ref(false);
const isClearDialogOpen = ref(false);

const viewingFilename = ref<string | null>(null);
const viewingLoading = ref(false);
const viewingError = ref<string | null>(null);
const viewingTail = ref<LogFileTail | null>(null);
const logContainer = ref<HTMLElement | null>(null);

const { copy, copied } = useClipboard({ legacy: true });

const isViewerOpen = computed({
    get: () => viewingFilename.value !== null,
    set: (open: boolean) => {
        if (!open) {
            viewingFilename.value = null;
            viewingTail.value = null;
            viewingError.value = null;
        }
    },
});

function refresh(): void {
    if (isRefreshing.value) {
        return;
    }

    isRefreshing.value = true;

    router.reload({
        only: ['files', 'logLevel'],
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
}

function requestClearLogs(): void {
    if (isClearing.value || props.files.length === 0) {
        return;
    }

    isClearDialogOpen.value = true;
}

function confirmClearLogs(): void {
    if (isClearing.value) {
        return;
    }

    isClearing.value = true;

    router.delete(LogFilesController.destroy.url(), {
        preserveScroll: true,
        onSuccess: () => {
            isClearDialogOpen.value = false;
        },
        onFinish: () => {
            isClearing.value = false;
        },
    });
}

async function openViewer(filename: string): Promise<void> {
    viewingFilename.value = filename;
    await loadLogTail(filename);
}

async function loadLogTail(filename: string): Promise<void> {
    viewingLoading.value = true;
    viewingError.value = null;

    try {
        const response = await fetch(LogFilesController.show.url(filename), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        const contentType = response.headers.get('content-type') ?? '';

        if (
            response.status === 401 ||
            response.status === 419 ||
            response.redirected ||
            (response.ok && !contentType.includes('application/json'))
        ) {
            throw new Error(
                'Your session may have expired. Reload the page and sign in again to view log files.',
            );
        }

        if (!response.ok) {
            throw new Error(`Could not load log file (${response.status}).`);
        }

        const data = (await response.json()) as LogFileTail;

        if (viewingFilename.value !== filename) {
            return;
        }

        viewingTail.value = data;
        await nextTick();

        if (logContainer.value) {
            logContainer.value.scrollTop = logContainer.value.scrollHeight;
        }
    } catch (error) {
        if (viewingFilename.value === filename) {
            viewingError.value =
                error instanceof Error
                    ? error.message
                    : 'Could not load log file.';
        }
    } finally {
        if (viewingFilename.value === filename) {
            viewingLoading.value = false;
        }
    }
}

const { formatDateCell, formatDateTime } = useDateFormat();
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Log Files" />

        <PageToolbar>
            <PageToolbarButton
                label="Refresh"
                :icon="faArrowsRotate"
                :is-spinning="isRefreshing"
                data-test="refresh-logs"
                @click="refresh"
            />
            <PageToolbarButton
                label="Clear"
                :icon="faTrashCan"
                :is-spinning="isClearing"
                :is-disabled="files.length === 0"
                data-test="clear-logs"
                @click="requestClearLogs"
            />
        </PageToolbar>

        <PageContentBody>
            <Alert class="mb-5 border-info/30 bg-info/10">
                <FontAwesomeIcon :icon="faCircleInfo" class="text-info" />
                <AlertDescription class="space-y-1">
                    <div>
                        Log files are located in:
                        <code class="font-mono text-xs break-all">{{
                            logDirectory
                        }}</code>
                    </div>
                    <div>
                        The log level defaults to 'Debug' (currently
                        <span class="font-medium text-foreground">{{
                            logLevel
                        }}</span
                        >) and can be changed in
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
                v-if="files.length === 0"
                :icon="faFileLines"
                variant="info"
                title="No log files"
                description="Log files will appear here once Cidarr writes entries."
                data-test="no-log-files"
            />

            <div
                v-else
                class="overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <table class="w-full min-w-[540px] text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/60 text-left text-xs text-muted-foreground"
                        >
                            <th class="px-3 py-2.5 font-medium">Filename</th>
                            <th class="w-32 px-3 py-2.5 font-medium">Size</th>
                            <th class="w-48 px-3 py-2.5 font-medium">
                                Last Write Time
                            </th>
                            <th
                                class="w-44 px-3 py-2.5 text-right font-medium"
                            />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="file in files"
                            :key="file.filename"
                            class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                            data-test="log-file-row"
                        >
                            <td class="px-3 py-2.5 break-all">
                                <button
                                    type="button"
                                    class="rounded-sm text-left text-link hover:text-link-hover hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    @click="openViewer(file.filename)"
                                >
                                    {{ file.filename }}
                                </button>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                {{ file.sizeFormatted }}
                            </td>
                            <td
                                class="px-3 py-2.5 text-xs whitespace-nowrap text-muted-foreground"
                                :title="formatDateTime(file.lastModified)"
                            >
                                {{ formatDateCell(file.lastModified) }}
                            </td>
                            <td
                                class="px-3 py-2.5 text-right whitespace-nowrap"
                            >
                                <div class="inline-flex items-center gap-1">
                                    <button
                                        type="button"
                                        class="inline-flex min-h-8 items-center gap-1.5 rounded-[4px] px-2 py-1 text-link hover:bg-accent hover:text-link-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        data-test="view-log-file"
                                        @click="openViewer(file.filename)"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faEye"
                                            class="text-xs"
                                        />
                                        View
                                    </button>
                                    <a
                                        :href="
                                            LogFilesController.download.url(
                                                file.filename,
                                            )
                                        "
                                        download
                                        class="inline-flex min-h-8 items-center gap-1.5 rounded-[4px] px-2 py-1 text-link hover:bg-accent hover:text-link-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        data-test="download-log-file"
                                    >
                                        <FontAwesomeIcon
                                            :icon="faDownload"
                                            class="text-xs"
                                        />
                                        Download
                                    </a>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </PageContentBody>

        <Dialog v-model:open="isViewerOpen">
            <DialogContent
                class="flex flex-col overflow-hidden sm:max-w-[900px]"
                data-test="log-viewer-dialog"
            >
                <DialogHeader class="shrink-0">
                    <DialogTitle class="truncate pr-6">
                        {{ viewingFilename }}
                    </DialogTitle>
                    <DialogDescription v-if="viewingTail">
                        {{ viewingTail.sizeFormatted }}
                    </DialogDescription>
                    <DialogDescription v-else class="sr-only">
                        Log file viewer
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-if="viewingLoading && !viewingTail"
                    class="flex items-center justify-center py-12"
                >
                    <Spinner class="size-6" />
                </div>

                <Alert v-else-if="viewingError" variant="destructive">
                    <AlertDescription>{{ viewingError }}</AlertDescription>
                </Alert>

                <template v-else-if="viewingTail">
                    <Alert
                        v-if="viewingTail.truncated"
                        class="shrink-0 border-info/30 bg-info/10"
                    >
                        <FontAwesomeIcon
                            :icon="faCircleInfo"
                            class="text-info"
                        />
                        <AlertDescription>
                            Showing the last
                            {{ viewingTail.shownBytesFormatted }} of
                            {{ viewingTail.sizeFormatted }}. Download the full
                            file to view earlier entries.
                        </AlertDescription>
                    </Alert>

                    <pre
                        ref="logContainer"
                        class="min-h-24 flex-1 overflow-auto rounded-[4px] bg-muted p-3 font-mono text-xs leading-relaxed break-words whitespace-pre-wrap sm:min-h-48"
                        data-test="log-viewer-content"
                        >{{ viewingTail.content || '(Empty log file)' }}</pre>
                </template>

                <DialogFooter v-if="viewingFilename" class="shrink-0">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="viewingLoading"
                        data-test="refresh-log-viewer"
                        @click="loadLogTail(viewingFilename)"
                    >
                        <FontAwesomeIcon
                            :icon="faArrowsRotate"
                            :spin="viewingLoading"
                        />
                        Refresh
                    </Button>
                    <Button
                        v-if="viewingTail"
                        type="button"
                        variant="outline"
                        @click="copy(viewingTail.content)"
                    >
                        <FontAwesomeIcon :icon="copied ? faCheck : faCopy" />
                        {{ copied ? 'Copied' : 'Copy' }}
                    </Button>
                    <Button as-child>
                        <a
                            :href="
                                LogFilesController.download.url(viewingFilename)
                            "
                            download
                        >
                            <FontAwesomeIcon :icon="faDownload" />
                            Download
                        </a>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isClearDialogOpen"
            title="Delete all log files?"
            description="This permanently removes all log files and cannot be undone."
            confirm-label="Delete All"
            variant="destructive"
            :loading="isClearing"
            @confirm="confirmClearLogs"
        />
    </div>
</template>
