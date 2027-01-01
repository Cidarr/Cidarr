<script setup lang="ts">
import {
    faCircleExclamation,
    faClock,
    faCloudArrowUp,
    faHardDrive,
    faPause,
    faPlay,
    faPlus,
    faRotateRight,
    faSpinner,
    faTrashCan,
    faTriangleExclamation,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import UploadController from '@/actions/App/Http/Controllers/Activity/UploadController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import SyncStorageDialog from '@/components/SyncStorageDialog.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatBytes } from '@/lib/formatBytes';
import { formatDurationClock } from '@/lib/formatMedia';
import { index as connectIndex } from '@/routes/settings/connect';
import { status as systemStatus } from '@/routes/system';

type Upload = {
    id: number;
    fileName: string;
    directory: string;
    mediaUrl: string | null;
    connection: string | null;
    isRemoval: boolean;
    cancelRequested: boolean;
    size: number | null;
    bytesDone: number;
    speed: number | null;
    error: string | null;
    queuedAt: string | null;
    finishedAt: string | null;
};

type StorageConnection = {
    id: number;
    name: string;
    enabled: boolean;
    storedFiles: number;
    storedSize: number;
    storageLimit: number | null;
    isWaiting: boolean;
    isFull: boolean;
    opensAt: string | null;
    error: string | null;
    retryAt: string | null;
};

const props = defineProps<{
    uploaderRunning: boolean;
    paused: boolean;
    connections: StorageConnection[];
    uploading: Upload[];
    queued: Upload[];
    queuedCount: number;
    queuedSize: number;
    failed: Upload[];
    failedCount: number;
    recent: Upload[];
}>();

const reloadedProps = [
    'uploaderRunning',
    'paused',
    'connections',
    'uploading',
    'queued',
    'queuedCount',
    'queuedSize',
    'failed',
    'failedCount',
    'recent',
    'uploads',
    'systemHealth',
];

usePoll(2000, { only: reloadedProps });

const { formatDateCell, formatDateTime } = useDateFormat();

const isSyncOpen = ref(false);
const isClearOpen = ref(false);
const pendingUrls = ref<string[]>([]);

const enabledConnections = computed(() =>
    props.connections.filter((connection) => connection.enabled),
);

const isIdle = computed(
    () =>
        props.uploading.length === 0 &&
        props.queuedCount === 0 &&
        props.failedCount === 0,
);

const waitingConnections = computed(() =>
    props.connections.filter(
        (connection) => connection.isWaiting && connection.enabled,
    ),
);

const failingConnections = computed(() =>
    enabledConnections.value.filter((connection) => connection.error !== null),
);

const fullConnections = computed(() =>
    waitingConnections.value.filter((connection) => connection.isFull),
);

const closedConnections = computed(() =>
    waitingConnections.value.filter(
        (connection) => connection.opensAt !== null,
    ),
);

const toolbarSummary = computed(() => {
    const parts: string[] = [];

    if (props.uploading.length > 0) {
        parts.push(`${props.uploading.length} active`);
    }

    if (props.queuedCount > 0) {
        parts.push(
            `${props.queuedCount.toLocaleString()} queued, ${formatBytes(props.queuedSize)}`,
        );
    }

    return parts.join(' · ');
});

const clearDescription = computed(() => {
    const files =
        props.queuedCount === 1
            ? 'the 1 waiting file'
            : `all ${props.queuedCount.toLocaleString()} waiting files`;
    const running =
        props.uploading.length > 0
            ? ' Files that are uploading now continue.'
            : '';

    return `This removes ${files} from the uploads. Files that are already stored stay there.${running}`;
});

function post(url: string, onSuccess?: () => void): void {
    if (isPending(url)) {
        return;
    }

    pendingUrls.value = [...pendingUrls.value, url];

    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => onSuccess?.(),
            onFinish: () => {
                pendingUrls.value = pendingUrls.value.filter(
                    (item) => item !== url,
                );
            },
        },
    );
}

function isPending(url: string): boolean {
    return pendingUrls.value.includes(url);
}

function togglePause(): void {
    post(
        props.paused
            ? UploadController.resume.url()
            : UploadController.pause.url(),
    );
}

function clear(): void {
    post(UploadController.clear.url(), () => {
        isClearOpen.value = false;
    });
}

function percent(upload: Upload): number | null {
    return upload.size
        ? Math.min(100, (upload.bytesDone / upload.size) * 100)
        : null;
}

function secondsLeft(upload: Upload): number | null {
    return upload.size && upload.speed
        ? Math.max(0, upload.size - upload.bytesDone) / upload.speed
        : null;
}

function storageSummary(connection: StorageConnection): string {
    const files = `${connection.storedFiles.toLocaleString()} ${connection.storedFiles === 1 ? 'video' : 'videos'}`;
    const size = formatBytes(connection.storedSize);

    return connection.storageLimit !== null
        ? `${files}, ${size} of ${formatBytes(connection.storageLimit)}`
        : `${files}, ${size}`;
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Uploads" />

        <PageToolbar>
            <PageToolbarButton
                label="Upload Missing"
                :icon="faCloudArrowUp"
                :is-disabled="enabledConnections.length === 0"
                data-test="uploads-missing"
                @click="isSyncOpen = true"
            />
            <PageToolbarButton
                :label="paused ? 'Resume Uploads' : 'Pause Uploads'"
                :icon="paused ? faPlay : faPause"
                :is-spinning="
                    isPending(UploadController.pause.url()) ||
                    isPending(UploadController.resume.url())
                "
                :is-disabled="connections.length === 0"
                data-test="uploads-toggle-pause"
                @click="togglePause"
            />
            <PageToolbarButton
                label="Clear Queue"
                :icon="faTrashCan"
                :is-disabled="queuedCount === 0"
                data-test="uploads-clear"
                @click="isClearOpen = true"
            />

            <template #right>
                <span
                    v-if="toolbarSummary"
                    class="hidden items-center text-xs text-toolbar-foreground/80 tabular-nums sm:flex"
                >
                    {{ toolbarSummary }}
                </span>
            </template>
        </PageToolbar>

        <PageContentBody>
            <div class="mb-5 flex flex-col gap-2.5 empty:hidden">
                <Alert
                    v-if="!uploaderRunning && queuedCount > 0"
                    class="border-warning/40 bg-warning/10"
                    data-test="uploader-stopped-warning"
                >
                    <FontAwesomeIcon
                        :icon="faTriangleExclamation"
                        class="text-warning"
                    />
                    <AlertDescription class="inline">
                        The Cidarr uploader service does not appear to be
                        running. Files won't be uploaded until it is running.
                        Check
                        <Link
                            :href="systemStatus()"
                            class="text-link hover:text-link-hover hover:underline"
                            >System Status</Link
                        >
                        for details.
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="paused"
                    class="border-warning/40 bg-warning/10"
                    data-test="uploads-paused-notice"
                >
                    <FontAwesomeIcon :icon="faPause" class="text-warning" />
                    <AlertDescription class="inline">
                        Uploading is paused. New files are still added, but
                        nothing is uploaded until you select Resume Uploads.
                    </AlertDescription>
                </Alert>

                <Alert
                    v-for="connection in failingConnections"
                    :key="`failing-${connection.id}`"
                    class="border-danger/40 bg-danger/10"
                    data-test="uploads-failing-notice"
                >
                    <FontAwesomeIcon
                        :icon="faCircleExclamation"
                        class="text-danger"
                    />
                    <AlertDescription>
                        <p>
                            <strong>{{ connection.name }}:</strong>
                            {{ connection.error }}
                            <template v-if="connection.retryAt">
                                Cidarr tries again at
                                {{ formatDateTime(connection.retryAt) }}.
                            </template>
                        </p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <Button
                                v-if="connection.retryAt"
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="
                                    post(
                                        UploadController.retryConnection.url(
                                            connection.id,
                                        ),
                                    )
                                "
                            >
                                <FontAwesomeIcon :icon="faRotateRight" />
                                Try Now
                            </Button>
                            <Button as-child variant="outline" size="sm">
                                <Link :href="connectIndex()">
                                    Open Connect Settings
                                </Link>
                            </Button>
                        </div>
                    </AlertDescription>
                </Alert>

                <Alert
                    v-for="connection in fullConnections"
                    :key="`full-${connection.id}`"
                    class="border-warning/40 bg-warning/10"
                    data-test="uploads-full-notice"
                >
                    <FontAwesomeIcon :icon="faHardDrive" class="text-warning" />
                    <AlertDescription class="inline">
                        The next file does not fit in the storage limit of
                        {{ formatBytes(connection.storageLimit) }} for
                        {{ connection.name }}, so uploading stopped. Raise the
                        limit in
                        <Link
                            :href="connectIndex()"
                            class="text-link hover:text-link-hover hover:underline"
                            >Connect</Link
                        >
                        to continue.
                    </AlertDescription>
                </Alert>

                <Alert
                    v-for="connection in closedConnections"
                    :key="`closed-${connection.id}`"
                    class="border-info/40 bg-info/10"
                    data-test="uploads-outside-hours-notice"
                >
                    <FontAwesomeIcon :icon="faClock" class="text-info" />
                    <AlertDescription class="inline">
                        {{ connection.name }} is waiting for its upload hours.
                        Uploading continues on
                        {{ formatDateTime(connection.opensAt) }}.
                    </AlertDescription>
                </Alert>
            </div>

            <EmptyState
                v-if="connections.length === 0"
                :icon="faCloudArrowUp"
                variant="info"
                title="No storage connected"
                description="Connect S3 storage to keep a copy of your converted files online, for example to stream them from your own website."
            >
                <template #actions>
                    <Button as-child size="sm">
                        <Link :href="connectIndex()">
                            <FontAwesomeIcon :icon="faPlus" />
                            Add a Connection
                        </Link>
                    </Button>
                </template>
            </EmptyState>

            <div v-else class="space-y-6">
                <section v-if="uploading.length > 0" class="space-y-3">
                    <div
                        v-for="upload in uploading"
                        :key="upload.id"
                        class="rounded-[4px] bg-card p-4 shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                        :data-test="`upload-${upload.id}`"
                    >
                        <div
                            class="mb-2 flex flex-wrap items-center justify-between gap-2"
                        >
                            <div class="flex flex-wrap items-center gap-1.5">
                                <Badge
                                    v-if="upload.cancelRequested"
                                    variant="outline"
                                    class="border-destructive/60 text-destructive"
                                >
                                    <FontAwesomeIcon :icon="faSpinner" spin />
                                    Cancelling
                                </Badge>
                                <Badge
                                    v-else-if="upload.isRemoval"
                                    variant="outline"
                                >
                                    <FontAwesomeIcon :icon="faTrashCan" />
                                    Deleting
                                </Badge>
                                <Badge v-else variant="default">
                                    <FontAwesomeIcon :icon="faCloudArrowUp" />
                                    Uploading
                                </Badge>
                                <Badge variant="outline">
                                    {{ upload.connection }}
                                </Badge>
                            </div>
                            <Button
                                v-if="
                                    !upload.cancelRequested && !upload.isRemoval
                                "
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="text-muted-foreground hover:text-destructive"
                                :aria-label="`Cancel uploading ${upload.fileName}`"
                                @click="
                                    post(UploadController.cancel.url(upload.id))
                                "
                            >
                                <FontAwesomeIcon :icon="faXmark" />
                                Cancel
                            </Button>
                        </div>

                        <div class="mb-3 min-w-0">
                            <div
                                class="truncate text-lg font-normal"
                                :title="upload.fileName"
                            >
                                <Link
                                    v-if="upload.mediaUrl"
                                    :href="upload.mediaUrl"
                                    class="text-link hover:text-link-hover hover:underline"
                                    >{{ upload.fileName }}</Link
                                >
                                <template v-else>{{
                                    upload.fileName
                                }}</template>
                            </div>
                            <div
                                class="truncate text-xs text-muted-foreground"
                                :title="upload.directory"
                            >
                                {{ upload.directory }}
                            </div>
                        </div>

                        <div
                            v-if="percent(upload) !== null && !upload.isRemoval"
                            class="relative mb-2.5 h-5 overflow-hidden rounded-[4px] bg-muted"
                            role="progressbar"
                            :aria-label="`Uploading ${upload.fileName}`"
                            :aria-valuenow="Math.round(percent(upload) ?? 0)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <span
                                class="absolute inset-0 text-center text-xs leading-5 font-medium text-foreground"
                            >
                                {{ percent(upload)?.toFixed(1) }}%
                            </span>
                            <div
                                class="h-full bg-primary transition-[width] duration-500"
                                :style="{ width: `${percent(upload)}%` }"
                            />
                            <span
                                aria-hidden="true"
                                class="absolute inset-0 text-center text-xs leading-5 font-medium text-primary-foreground transition-[clip-path] duration-500"
                                :style="{
                                    clipPath: `inset(0 ${100 - (percent(upload) ?? 0)}% 0 0)`,
                                }"
                            >
                                {{ percent(upload)?.toFixed(1) }}%
                            </span>
                        </div>

                        <div
                            v-if="percent(upload) !== null && !upload.isRemoval"
                            class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-muted-foreground tabular-nums"
                        >
                            <span>
                                {{ formatBytes(upload.bytesDone) }} of
                                {{ formatBytes(upload.size) }}
                            </span>
                            <span v-if="upload.speed !== null">
                                {{ formatBytes(upload.speed) }}/s
                            </span>
                            <span v-if="secondsLeft(upload) !== null">
                                Time left:
                                <strong class="font-medium text-foreground">
                                    {{
                                        formatDurationClock(secondsLeft(upload))
                                    }}
                                </strong>
                            </span>
                        </div>
                    </div>
                </section>

                <section v-if="failedCount > 0">
                    <div
                        class="mb-2 flex flex-wrap items-center justify-between gap-2"
                    >
                        <h2 class="text-sm font-medium text-danger">
                            Failed ({{ failedCount.toLocaleString() }})
                        </h2>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-test="retry-failed-uploads"
                            @click="post(UploadController.retryAll.url())"
                        >
                            <FontAwesomeIcon :icon="faRotateRight" />
                            Try All Again
                        </Button>
                    </div>
                    <ul
                        class="divide-y divide-border/40 rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <li
                            v-for="upload in failed"
                            :key="upload.id"
                            class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 px-3 py-2.5 text-sm"
                        >
                            <div class="min-w-0 flex-1 basis-64">
                                <div class="break-words">
                                    <Link
                                        v-if="upload.mediaUrl"
                                        :href="upload.mediaUrl"
                                        class="text-link hover:text-link-hover hover:underline"
                                        >{{ upload.fileName }}</Link
                                    >
                                    <template v-else>{{
                                        upload.fileName
                                    }}</template>
                                </div>
                                <div
                                    class="text-xs break-words text-muted-foreground"
                                >
                                    {{ upload.error }}
                                </div>
                            </div>
                            <div class="flex shrink-0 gap-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    @click="
                                        post(
                                            UploadController.retry.url(
                                                upload.id,
                                            ),
                                        )
                                    "
                                >
                                    <FontAwesomeIcon :icon="faRotateRight" />
                                    Try Again
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="text-muted-foreground hover:text-destructive"
                                    :aria-label="`Remove ${upload.fileName} from the uploads`"
                                    @click="
                                        post(
                                            UploadController.cancel.url(
                                                upload.id,
                                            ),
                                        )
                                    "
                                >
                                    <FontAwesomeIcon :icon="faXmark" />
                                </Button>
                            </div>
                        </li>
                    </ul>
                </section>

                <section v-if="queued.length > 0">
                    <h2 class="mb-2 text-sm font-medium text-muted-foreground">
                        {{ uploading.length > 0 ? 'Up next' : 'Queued' }}
                        ({{ queuedCount.toLocaleString() }})
                    </h2>
                    <ul
                        class="divide-y divide-border/40 rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <li
                            v-for="upload in queued"
                            :key="upload.id"
                            class="flex items-center gap-3 px-3 py-2 text-sm"
                            :data-test="`upload-${upload.id}`"
                        >
                            <div class="min-w-0 flex-1">
                                <div class="truncate" :title="upload.fileName">
                                    <Link
                                        v-if="upload.mediaUrl"
                                        :href="upload.mediaUrl"
                                        class="text-link hover:text-link-hover hover:underline"
                                        >{{ upload.fileName }}</Link
                                    >
                                    <template v-else>{{
                                        upload.fileName
                                    }}</template>
                                </div>
                                <div
                                    class="truncate text-xs text-muted-foreground"
                                    :title="upload.directory"
                                >
                                    {{ upload.directory }}
                                </div>
                            </div>
                            <Badge
                                v-if="connections.length > 1"
                                variant="outline"
                                class="hidden sm:inline-flex"
                            >
                                {{ upload.connection }}
                            </Badge>
                            <span
                                class="shrink-0 text-xs text-muted-foreground tabular-nums"
                            >
                                <template v-if="upload.cancelRequested"
                                    >Cancelling</template
                                >
                                <template v-else-if="upload.isRemoval"
                                    >Delete</template
                                >
                                <template v-else-if="upload.bytesDone > 0"
                                    >{{ formatBytes(upload.bytesDone) }} of
                                    {{ formatBytes(upload.size) }}</template
                                >
                                <template v-else>{{
                                    formatBytes(upload.size)
                                }}</template>
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="shrink-0 text-muted-foreground hover:text-destructive"
                                :disabled="upload.cancelRequested"
                                :aria-label="`Remove ${upload.fileName} from the uploads`"
                                @click="
                                    post(UploadController.cancel.url(upload.id))
                                "
                            >
                                <FontAwesomeIcon :icon="faXmark" />
                            </Button>
                        </li>
                    </ul>
                    <p
                        v-if="queuedCount > queued.length"
                        class="mt-2 text-xs text-muted-foreground"
                    >
                        Showing the first {{ queued.length }} files.
                    </p>
                </section>

                <section>
                    <h2 class="mb-2 text-sm font-medium text-muted-foreground">
                        Online Storage
                    </h2>
                    <ul
                        class="divide-y divide-border/40 rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <li
                            v-for="connection in connections"
                            :key="connection.id"
                            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2.5 text-sm"
                            :data-test="`storage-${connection.id}`"
                        >
                            <span class="flex items-center gap-2">
                                {{ connection.name }}
                                <Badge
                                    v-if="!connection.enabled"
                                    variant="outline"
                                >
                                    Disabled
                                </Badge>
                            </span>
                            <span class="text-muted-foreground tabular-nums">
                                {{ storageSummary(connection) }}
                            </span>
                        </li>
                    </ul>
                    <p v-if="isIdle" class="mt-2 text-xs text-muted-foreground">
                        Nothing is waiting to be uploaded.
                    </p>
                </section>

                <section v-if="recent.length > 0">
                    <h2 class="mb-2 text-sm font-medium text-muted-foreground">
                        Recently Uploaded
                    </h2>
                    <ul
                        class="divide-y divide-border/40 rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
                    >
                        <li
                            v-for="upload in recent"
                            :key="upload.id"
                            class="flex items-center gap-4 px-3 py-2 text-sm"
                        >
                            <div
                                class="min-w-0 flex-1 truncate"
                                :title="upload.fileName"
                            >
                                <Link
                                    v-if="upload.mediaUrl"
                                    :href="upload.mediaUrl"
                                    class="text-link hover:text-link-hover hover:underline"
                                    >{{ upload.fileName }}</Link
                                >
                                <template v-else>{{
                                    upload.fileName
                                }}</template>
                            </div>
                            <span
                                class="hidden shrink-0 text-xs text-muted-foreground tabular-nums sm:inline"
                            >
                                {{ formatBytes(upload.size) }}
                            </span>
                            <span
                                class="shrink-0 text-xs text-muted-foreground"
                                :title="formatDateTime(upload.finishedAt)"
                            >
                                {{ formatDateCell(upload.finishedAt) }}
                            </span>
                        </li>
                    </ul>
                </section>
            </div>
        </PageContentBody>

        <SyncStorageDialog
            v-model:open="isSyncOpen"
            :connections="enabledConnections"
        />
        <ConfirmDialog
            v-model:open="isClearOpen"
            title="Clear Queue"
            :description="clearDescription"
            :loading="isPending(UploadController.clear.url())"
            confirm-label="Clear Queue"
            variant="destructive"
            @confirm="clear"
        />
    </div>
</template>
