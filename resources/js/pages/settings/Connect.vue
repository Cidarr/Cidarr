<script setup lang="ts">
import {
    faCircleCheck,
    faCircleExclamation,
    faCog,
    faPlus,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, router, useForm, useHttp } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import ServiceConnectionController from '@/actions/App/Http/Controllers/Settings/ServiceConnectionController';
import TestServiceConnectionController from '@/actions/App/Http/Controllers/Settings/TestServiceConnectionController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import HoursSelect from '@/components/HoursSelect.vue';
import MediaServerDialog from '@/components/MediaServerDialog.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import SyncStorageDialog from '@/components/SyncStorageDialog.vue';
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
import { Spinner } from '@/components/ui/spinner';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';
import { useDateFormat } from '@/composables/useDateFormat';
import { usePendingChanges } from '@/composables/usePendingChanges';
import type { MediaServerConnection, MediaServerType } from '@/types/connect';

type ProviderKey = 'r2' | 'hetzner' | 'aws' | 'other';

type TriggerKey =
    | 'on_import'
    | 'on_conversion'
    | 'on_upgrade'
    | 'on_rename'
    | 'on_delete';

type S3Settings = {
    provider: ProviderKey;
    endpoint: string;
    region: string;
    bucket: string;
    access_key: string;
    folder: string;
    path_style: boolean;
    profile_ids: number[];
    arr_connection_ids: number[];
    max_resolution: number | null;
    storage_limit_gb: number;
    subtitles: boolean;
    metadata: boolean;
    upload_mode: string;
    upload_hours: { start: string; end: string };
    speed_limit_mb: number;
    parallel_uploads: number;
};

type StorageConnection = Record<TriggerKey, boolean> & {
    id: number;
    type: 's3';
    type_label: string;
    name: string;
    enabled: boolean;
    error: string | null;
    retry_at: string | null;
    stored_files: number;
    settings: S3Settings;
};

type ServiceConnection = StorageConnection | MediaServerConnection;

type TestResult = { successful: boolean; message: string };

const props = defineProps<{
    connections: ServiceConnection[];
    profiles: { id: number; name: string; builtin_key: string | null }[];
    libraries: { id: number; name: string }[];
}>();

const mediaServerTypes: {
    key: MediaServerType;
    name: string;
}[] = [
    {
        key: 'jellyfin',
        name: 'Jellyfin',
    },
    {
        key: 'emby',
        name: 'Emby',
    },
    {
        key: 'plex',
        name: 'Plex',
    },
];

const storageTypes = [
    {
        name: 'S3 Storage',
        summary:
            'Copy files to Cloudflare R2, Hetzner, Amazon S3 or other S3 storage',
    },
];
const providers: {
    key: ProviderKey;
    name: string;
    summary: string;
    keyHelp: string;
}[] = [
    {
        key: 'r2',
        name: 'Cloudflare R2',
        summary: 'No charge for downloads, so streaming costs nothing extra',
        keyHelp:
            'In Cloudflare, open R2 and create an API token with Object Read & Write access to this bucket only.',
    },
    {
        key: 'hetzner',
        name: 'Hetzner Object Storage',
        summary: 'Fixed monthly price with storage and traffic included',
        keyHelp:
            'In the Hetzner Console, open your project and create S3 credentials under Security.',
    },
    {
        key: 'aws',
        name: 'Amazon S3',
        summary: 'You pay for storage and for every download',
        keyHelp:
            'In AWS, create an access key for a user that can only use this bucket.',
    },
    {
        key: 'other',
        name: 'Other S3 storage',
        summary: 'Backblaze B2, MinIO, Garage and anything else that speaks S3',
        keyHelp: 'Use a key that can only reach this bucket.',
    },
];

const triggers: { key: TriggerKey; label: string; help: string }[] = [
    {
        key: 'on_import',
        label: 'On Import',
        help: 'Upload a new file from Sonarr or Radarr that already matches its profile',
    },
    {
        key: 'on_conversion',
        label: 'On Conversion',
        help: 'Upload a file when Cidarr has finished converting it',
    },
    {
        key: 'on_upgrade',
        label: 'On Upgrade',
        help: 'Replace the uploaded copy when the file in your library is replaced',
    },
    {
        key: 'on_rename',
        label: 'On Rename',
        help: 'Rename the uploaded copy when Sonarr or Radarr renames the file',
    },
    {
        key: 'on_delete',
        label: 'On Delete',
        help: 'Delete the uploaded copy when you delete the file in Sonarr or Radarr. A missing drive or folder never deletes anything.',
    },
];

const hetznerLocations = [
    { value: 'fsn1', label: 'Falkenstein (fsn1)' },
    { value: 'nbg1', label: 'Nuremberg (nbg1)' },
    { value: 'hel1', label: 'Helsinki (hel1)' },
];

const resolutions = [
    { value: 'any', label: 'Any' },
    { value: '1080', label: '1080p' },
    { value: '720', label: '720p' },
];

const hourModes = [
    { value: 'always', label: 'At any time' },
    { value: 'daily', label: 'Only during set hours' },
];

const { showAdvancedSettings, toggleAdvancedSettings } = useAdvancedSettings();
const { formatDateTime } = useDateFormat();

const isChooserOpen = ref(false);
const isFormOpen = ref(false);
const isDeleteOpen = ref(false);
const isMoveOpen = ref(false);
const deleting = ref(false);
const isFirstSyncOpen = ref(false);
const firstSync = ref<{ id: number; name: string } | null>(null);
const editing = ref<StorageConnection | null>(null);
const isMediaServerOpen = ref(false);
const mediaServerType = ref<MediaServerType>('jellyfin');
const editingMediaServer = ref<MediaServerConnection | null>(null);
const testResult = ref<TestResult | null>(null);
const testResultEl = ref<HTMLElement | null>(null);

const form = useForm(formValues(null));

const test = useHttp<
    {
        connection_id: number | null;
        type: string;
        settings: S3Settings & { secret_key: string };
    },
    TestResult
>({ connection_id: null, type: 's3', settings: formValues(null).settings });

const {
    isModalOpen: isPendingChangesOpen,
    stay: stayOnPage,
    discardAndLeave,
} = usePendingChanges(() => isFormOpen.value && form.isDirty);

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const connectionError = computed(() => errors.value.connection);

const provider = computed(
    () =>
        providers.find((item) => item.key === form.settings.provider) ??
        providers[0],
);

const endpointPlaceholder = computed(() =>
    form.settings.provider === 'r2'
        ? 'https://<account id>.r2.cloudflarestorage.com'
        : 'https://s3.example.com',
);

const formTitle = computed(() =>
    editing.value
        ? `Edit Connection - ${editing.value.name}`
        : 'Add Connection - S3 Storage',
);

const storesSomewhereElse = computed(() => {
    const saved = editing.value?.settings;

    if (!saved) {
        return false;
    }

    const { provider: key, endpoint, region, bucket } = form.settings;
    const usesRegion = key === 'hetzner' || key === 'aws';

    return (
        key !== saved.provider ||
        endpoint.replace(/\/+$/, '') !== saved.endpoint ||
        (usesRegion && region !== saved.region) ||
        bucket !== saved.bucket ||
        trimmedFolder.value !== saved.folder
    );
});

const moveDescription = computed(() => {
    const count = editing.value?.stored_files ?? 0;
    const files = `${count.toLocaleString()} uploaded ${count === 1 ? 'file' : 'files'}`;

    return `Cidarr will no longer keep track of the ${files} at the old location. They stay there until you delete them yourself. After saving, you can upload your library to the new location.`;
});

const isManualOnly = computed(() =>
    triggers.every((trigger) => !form[trigger.key]),
);

const maxResolution = computed({
    get: () => String(form.settings.max_resolution ?? 'any'),
    set: (value: string) => {
        form.settings.max_resolution = value === 'any' ? null : Number(value);
    },
});

const trimmedFolder = computed(() =>
    form.settings.folder.replace(/^[/ ]+|[/ ]+$/g, ''),
);

const examplePath = computed(() => {
    const file = 'The General (1926)/The General (1926) Bluray-1080p.mp4';

    return [trimmedFolder.value, file].filter(Boolean).join('/');
});

const deleteDescription = computed(() =>
    editing.value
        ? `Delete ${editing.value.name}? The files that are already in the bucket stay there.`
        : undefined,
);

function formValues(connection: StorageConnection | null) {
    const universal =
        props.profiles.find((profile) => profile.builtin_key === 'universal') ??
        props.profiles[0];
    const settings: S3Settings = connection?.settings ?? {
        provider: 'r2',
        endpoint: '',
        region: '',
        bucket: '',
        access_key: '',
        folder: '',
        path_style: false,
        profile_ids: universal ? [universal.id] : [],
        arr_connection_ids: props.libraries.map((library) => library.id),
        max_resolution: null,
        storage_limit_gb: 0,
        subtitles: true,
        metadata: true,
        upload_mode: 'always',
        upload_hours: { start: '01:00', end: '08:00' },
        speed_limit_mb: 0,
        parallel_uploads: 2,
    };

    return {
        type: connection?.type ?? 's3',
        name: connection?.name ?? 'S3 Storage',
        enabled: connection?.enabled ?? true,
        on_import: connection?.on_import ?? true,
        on_conversion: connection?.on_conversion ?? true,
        on_upgrade: connection?.on_upgrade ?? true,
        on_rename: connection?.on_rename ?? true,
        on_delete: connection?.on_delete ?? false,
        settings: {
            ...settings,
            profile_ids: settings.profile_ids.filter((id) =>
                props.profiles.some((profile) => profile.id === id),
            ),
            arr_connection_ids: settings.arr_connection_ids.filter((id) =>
                props.libraries.some((library) => library.id === id),
            ),
            upload_hours: { ...settings.upload_hours },
            secret_key: '',
        },
    };
}

function activeTriggers(connection: StorageConnection) {
    return triggers.filter((trigger) => connection[trigger.key]);
}

function toggleListed(list: number[], id: number): void {
    const position = list.indexOf(id);

    if (position === -1) {
        list.push(id);

        return;
    }

    list.splice(position, 1);
}

function changeProvider(key: ProviderKey): void {
    form.settings.provider = key;
    form.settings.endpoint = '';
    form.settings.region = key === 'hetzner' ? 'fsn1' : '';
    form.settings.path_style = false;
}

function subtitle(connection: ServiceConnection): string {
    const address =
        connection.type === 's3'
            ? connection.settings.bucket
            : connection.settings.url.replace(/^https?:\/\//, '');

    return connection.name === connection.type_label
        ? address
        : `${connection.type_label} · ${address}`;
}

function open(connection: ServiceConnection): void {
    if (connection.type === 's3') {
        openStorage(connection);

        return;
    }

    openMediaServer(connection.type, connection);
}

function openMediaServer(
    type: MediaServerType,
    connection: MediaServerConnection | null,
): void {
    mediaServerType.value = type;
    editingMediaServer.value = connection;
    isChooserOpen.value = false;
    void nextTick(() => {
        isMediaServerOpen.value = true;
    });
}

function openStorage(connection: StorageConnection | null): void {
    editing.value = connection;
    testResult.value = null;
    form.clearErrors();
    form.defaults(formValues(connection));
    form.reset();
    isChooserOpen.value = false;
    isFormOpen.value = true;
}

function showTestResult(result: TestResult): void {
    testResult.value = result;
    void nextTick(() => {
        testResultEl.value?.scrollIntoView({
            behavior: 'smooth',
            block: 'nearest',
        });
    });
}

function runTest(): void {
    form.clearErrors();
    testResult.value = null;
    test.connection_id = editing.value?.id ?? null;
    test.settings = form.settings;
    test.post(TestServiceConnectionController.url(), {
        onSuccess: showTestResult,
        onError: (testErrors: Record<string, string>) => {
            showTestResult({
                successful: false,
                message: Object.values(testErrors).join(' '),
            });
        },
        onHttpException: (response: { status: number }) => {
            showTestResult({
                successful: false,
                message: `The test could not run: Cidarr answered with HTTP ${response.status}.`,
            });
        },
        onNetworkError: (error: Error) => {
            showTestResult({
                successful: false,
                message: `The test could not reach Cidarr: ${error.message}`,
            });
        },
    }).catch(() => undefined);
}

function scrollToFirstError(): void {
    void nextTick(() => {
        document
            .querySelector('#connect-form [role="alert"]')
            ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
}

function confirmSave(): void {
    if (storesSomewhereElse.value && (editing.value?.stored_files ?? 0) > 0) {
        isMoveOpen.value = true;

        return;
    }

    save();
}

function save(): void {
    isMoveOpen.value = false;
    testResult.value = null;

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            isFormOpen.value = false;
        },
        onFlash: (flash: { firstSync?: { id: number; name: string } }) => {
            if (flash.firstSync) {
                firstSync.value = flash.firstSync;
                isFirstSyncOpen.value = true;
            }
        },
        onError: scrollToFirstError,
    };

    if (editing.value) {
        form.put(
            ServiceConnectionController.update.url(editing.value.id),
            options,
        );
    } else {
        form.post(ServiceConnectionController.store.url(), options);
    }
}

function destroy(): void {
    if (!editing.value || deleting.value) {
        return;
    }

    deleting.value = true;

    router.delete(ServiceConnectionController.destroy.url(editing.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            isDeleteOpen.value = false;
            isFormOpen.value = false;
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <Head title="Connect settings" />

        <PageContentBody>
            <FieldSet legend="Connections">
                <p class="mb-4 text-sm text-muted-foreground">
                    Connect Cidarr to your media servers and online storage.
                </p>

                <div class="flex flex-wrap gap-2.5">
                    <button
                        v-for="connection in connections"
                        :key="connection.id"
                        type="button"
                        class="flex min-h-[106px] w-full flex-col rounded-[4px] bg-card p-2.5 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] hover:shadow-[0_0_10px_1px_rgba(0,0,0,0.25)] focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none sm:w-[290px]"
                        :data-test="`service-connection-${connection.id}`"
                        @click="open(connection)"
                    >
                        <div class="mb-1 w-full truncate text-2xl font-light">
                            {{ connection.name }}
                        </div>
                        <div
                            class="mb-2.5 w-full truncate text-sm text-muted-foreground"
                        >
                            {{ subtitle(connection) }}
                        </div>
                        <div class="flex flex-wrap gap-1">
                            <Badge v-if="!connection.enabled" variant="outline">
                                Disabled
                            </Badge>
                            <template v-else>
                                <Badge
                                    v-if="connection.error"
                                    variant="outline"
                                    class="border-destructive/60 text-destructive"
                                    :title="connection.error"
                                >
                                    Not working
                                </Badge>
                                <template v-if="connection.type === 's3'">
                                    <Badge
                                        v-for="trigger in activeTriggers(
                                            connection,
                                        )"
                                        :key="trigger.key"
                                        variant="outline"
                                        class="border-success/50 text-success"
                                    >
                                        {{ trigger.label }}
                                    </Badge>
                                    <Badge
                                        v-if="
                                            activeTriggers(connection)
                                                .length === 0
                                        "
                                        variant="outline"
                                    >
                                        Manual uploads only
                                    </Badge>
                                </template>
                            </template>
                        </div>
                    </button>
                    <button
                        type="button"
                        class="flex min-h-[106px] w-full items-center justify-center rounded-[4px] border-2 border-dashed border-border bg-card text-4xl text-muted-foreground hover:text-emerald-700 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none sm:w-[290px] dark:hover:text-brand"
                        aria-label="Add connection"
                        data-test="add-service-connection"
                        @click="isChooserOpen = true"
                    >
                        <FontAwesomeIcon :icon="faPlus" />
                    </button>
                </div>
            </FieldSet>
        </PageContentBody>

        <Dialog v-model:open="isChooserOpen">
            <DialogContent class="sm:max-w-[650px]">
                <DialogHeader>
                    <DialogTitle>Add Connection</DialogTitle>
                    <DialogDescription>
                        Choose what you want to connect Cidarr to.
                    </DialogDescription>
                </DialogHeader>

                <div class="flex flex-col gap-4">
                    <div>
                        <h3 class="text-base font-normal">Media Servers</h3>
                        <p class="mb-2 text-sm text-muted-foreground">
                            Update the library when Cidarr replaces or restores
                            a file
                        </p>
                        <div class="grid gap-2.5 sm:grid-cols-3">
                            <button
                                v-for="item in mediaServerTypes"
                                :key="item.key"
                                type="button"
                                class="flex flex-col rounded-[4px] bg-card p-3 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] hover:shadow-[0_0_10px_1px_rgba(0,0,0,0.25)] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                :data-test="`add-${item.key}`"
                                @click="openMediaServer(item.key, null)"
                            >
                                <span class="text-lg font-light">{{
                                    item.name
                                }}</span>
                            </button>
                        </div>
                    </div>
                    <div>
                        <h3 class="mb-2 text-base font-normal">
                            Online Storage
                        </h3>
                        <div class="grid gap-2.5 sm:grid-cols-2">
                            <button
                                v-for="item in storageTypes"
                                :key="item.name"
                                type="button"
                                class="flex flex-col rounded-[4px] bg-card p-3 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] hover:shadow-[0_0_10px_1px_rgba(0,0,0,0.25)] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                @click="openStorage(null)"
                            >
                                <span class="mb-1 text-lg font-light">{{
                                    item.name
                                }}</span>
                                <span class="text-sm text-muted-foreground">{{
                                    item.summary
                                }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isFormOpen">
            <DialogContent class="overflow-y-auto sm:max-w-[650px]">
                <DialogHeader>
                    <DialogTitle>{{ formTitle }}</DialogTitle>
                    <DialogDescription class="sr-only">
                        What Cidarr uploads to this storage and when
                    </DialogDescription>
                </DialogHeader>

                <form id="connect-form" @submit.prevent="confirmSave">
                    <Alert
                        v-if="editing?.enabled && editing.error"
                        variant="destructive"
                        class="mb-4"
                        data-test="service-connection-error"
                    >
                        <FontAwesomeIcon :icon="faCircleExclamation" />
                        <AlertDescription>
                            <p class="break-words">
                                {{ editing.error }}
                                <template v-if="editing.retry_at">
                                    Cidarr tries again at
                                    {{ formatDateTime(editing.retry_at) }}, or
                                    right after you save.
                                </template>
                            </p>
                        </AlertDescription>
                    </Alert>

                    <FormGroup label="Name" for="name" :error="errors['name']">
                        <Input
                            id="name"
                            :aria-invalid="Boolean(errors['name'])"
                            v-model="form.name"
                            required
                        />
                    </FormGroup>

                    <FormGroup
                        label="Enable"
                        for="enabled"
                        help-text="Disabled connections are kept but not used"
                    >
                        <div class="pt-1.5">
                            <Checkbox id="enabled" v-model="form.enabled" />
                        </div>
                    </FormGroup>

                    <div class="mt-6 mb-4 border-b border-border/60 pb-2">
                        <h3 class="text-base font-normal">Storage</h3>
                        <p class="text-xs text-muted-foreground">
                            Cidarr puts copies of your files here. Your library
                            itself is never changed.
                        </p>
                    </div>

                    <FormGroup
                        label="Provider"
                        for="provider"
                        :help-text="provider.summary"
                    >
                        <Select
                            :model-value="form.settings.provider"
                            @update:model-value="
                                changeProvider($event as ProviderKey)
                            "
                        >
                            <SelectTrigger id="provider"
                                ><SelectValue
                            /></SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="item in providers"
                                    :key="item.key"
                                    :value="item.key"
                                    >{{ item.name }}</SelectItem
                                >
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        v-if="
                            form.settings.provider === 'r2' ||
                            form.settings.provider === 'other'
                        "
                        label="Endpoint"
                        for="endpoint"
                        :error="errors['settings.endpoint']"
                        :help-text="
                            form.settings.provider === 'r2'
                                ? 'Shown as S3 API in the settings of your bucket, without the bucket name'
                                : 'The S3 address of your storage'
                        "
                    >
                        <Input
                            id="endpoint"
                            :aria-invalid="Boolean(errors['settings.endpoint'])"
                            v-model="form.settings.endpoint"
                            type="url"
                            required
                            :placeholder="endpointPlaceholder"
                        />
                    </FormGroup>

                    <FormGroup
                        v-if="form.settings.provider === 'hetzner'"
                        label="Location"
                        for="location"
                        :error="errors['settings.region']"
                        help-text="The location you chose when you created the bucket"
                    >
                        <Select v-model="form.settings.region">
                            <SelectTrigger
                                id="location"
                                :aria-invalid="
                                    Boolean(errors['settings.region'])
                                "
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="location in hetznerLocations"
                                    :key="location.value"
                                    :value="location.value"
                                >
                                    {{ location.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        v-if="
                            form.settings.provider === 'aws' ||
                            form.settings.provider === 'other'
                        "
                        label="Region"
                        for="region"
                        :error="errors['settings.region']"
                        :help-text="
                            form.settings.provider === 'other'
                                ? 'Leave empty if your storage has no regions'
                                : undefined
                        "
                    >
                        <Input
                            id="region"
                            :aria-invalid="Boolean(errors['settings.region'])"
                            v-model="form.settings.region"
                            :required="form.settings.provider === 'aws'"
                            placeholder="eu-central-1"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Bucket"
                        for="bucket"
                        :error="errors['settings.bucket']"
                        help-text="Use a private bucket, so only people you give access can open the files"
                    >
                        <Input
                            id="bucket"
                            :aria-invalid="Boolean(errors['settings.bucket'])"
                            v-model="form.settings.bucket"
                            required
                            placeholder="my-library"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Access Key ID"
                        for="access_key"
                        :error="errors['settings.access_key']"
                        :help-text="provider.keyHelp"
                    >
                        <Input
                            id="access_key"
                            :aria-invalid="
                                Boolean(errors['settings.access_key'])
                            "
                            v-model="form.settings.access_key"
                            required
                            autocomplete="off"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Secret Access Key"
                        for="secret_key"
                        :error="errors['settings.secret_key']"
                        :help-text="
                            editing
                                ? 'Leave empty to keep the current key'
                                : undefined
                        "
                    >
                        <PasswordInput
                            id="secret_key"
                            :aria-invalid="
                                Boolean(errors['settings.secret_key'])
                            "
                            v-model="form.settings.secret_key"
                            :required="!editing"
                            autocomplete="off"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Folder"
                        for="folder"
                        :error="errors['settings.folder']"
                    >
                        <Input
                            id="folder"
                            :aria-invalid="Boolean(errors['settings.folder'])"
                            v-model="form.settings.folder"
                            placeholder="Optional"
                        />
                        <p class="mt-[5px] leading-5 text-muted-foreground">
                            Files are stored like this:
                            <span class="break-words text-foreground">{{
                                examplePath
                            }}</span>
                        </p>
                    </FormGroup>

                    <FormGroup
                        v-if="
                            showAdvancedSettings &&
                            form.settings.provider === 'other'
                        "
                        label="Path-Style URLs"
                        for="path_style"
                        help-text="Turn on if your storage puts the bucket name after the address, like MinIO"
                        is-advanced
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="path_style"
                                v-model="form.settings.path_style"
                            />
                        </div>
                    </FormGroup>

                    <div class="mt-6 mb-4 border-b border-border/60 pb-2">
                        <h3 class="text-base font-normal">Automatic Sync</h3>
                        <p class="text-xs text-muted-foreground">
                            <template v-if="isManualOnly">
                                Everything is off, so Cidarr only uploads when
                                you use Upload Missing in Activity → Uploads.
                            </template>
                            <template v-else>
                                Choose what Cidarr does on its own. Turn
                                everything off to only upload when you use
                                Upload Missing in Activity → Uploads.
                            </template>
                        </p>
                    </div>

                    <div class="mb-5 flex flex-col gap-3">
                        <div
                            v-for="trigger in triggers"
                            :key="trigger.key"
                            class="flex items-start gap-2.5"
                        >
                            <Checkbox
                                :id="trigger.key"
                                v-model="form[trigger.key]"
                                class="mt-0.5"
                            />
                            <div class="min-w-0 flex-1">
                                <label
                                    :for="trigger.key"
                                    class="block cursor-pointer select-none"
                                >
                                    <span class="block font-bold">
                                        {{ trigger.label }}
                                    </span>
                                    <span class="block text-muted-foreground">
                                        {{ trigger.help }}
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="mt-6 mb-4 border-b border-border/60 pb-2">
                        <h3 class="text-base font-normal">Files</h3>
                        <p class="text-xs text-muted-foreground">
                            Only files that match their profile are uploaded.
                            Files that need work are skipped until they are
                            converted.
                        </p>
                    </div>

                    <FormGroup
                        label="Profiles"
                        :error="errors['settings.profile_ids']"
                        help-text="Choose the profiles that suit the devices you stream to. Universal is the safest choice for a website."
                    >
                        <div class="flex flex-wrap gap-x-5 gap-y-2 pt-1.5">
                            <label
                                v-for="profile in profiles"
                                :key="profile.id"
                                class="flex cursor-pointer items-center gap-2"
                            >
                                <Checkbox
                                    :model-value="
                                        form.settings.profile_ids.includes(
                                            profile.id,
                                        )
                                    "
                                    @update:model-value="
                                        toggleListed(
                                            form.settings.profile_ids,
                                            profile.id,
                                        )
                                    "
                                />
                                {{ profile.name }}
                            </label>
                        </div>
                    </FormGroup>

                    <FormGroup
                        v-if="libraries.length > 0"
                        label="Libraries"
                        :error="errors['settings.arr_connection_ids']"
                    >
                        <div class="flex flex-wrap gap-x-5 gap-y-2 pt-1.5">
                            <label
                                v-for="library in libraries"
                                :key="library.id"
                                class="flex cursor-pointer items-center gap-2"
                            >
                                <Checkbox
                                    :model-value="
                                        form.settings.arr_connection_ids.includes(
                                            library.id,
                                        )
                                    "
                                    @update:model-value="
                                        toggleListed(
                                            form.settings.arr_connection_ids,
                                            library.id,
                                        )
                                    "
                                />
                                {{ library.name }}
                            </label>
                        </div>
                    </FormGroup>

                    <FormGroup
                        label="Storage Limit"
                        for="storage_limit"
                        :error="errors['settings.storage_limit_gb']"
                        help-text="Stop uploading when the copies reach this size, to keep the costs predictable. Set to 0 for no limit."
                    >
                        <div class="flex items-center gap-2">
                            <Input
                                id="storage_limit"
                                :aria-invalid="
                                    Boolean(errors['settings.storage_limit_gb'])
                                "
                                v-model.number="form.settings.storage_limit_gb"
                                type="number"
                                min="0"
                                class="w-32"
                            />
                            <span class="text-sm text-muted-foreground">
                                GB
                            </span>
                        </div>
                    </FormGroup>

                    <FormGroup
                        v-if="showAdvancedSettings"
                        label="Maximum Resolution"
                        for="max_resolution"
                        help-text="Skip files with a higher resolution"
                        is-advanced
                    >
                        <Select v-model="maxResolution">
                            <SelectTrigger id="max_resolution">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="resolution in resolutions"
                                    :key="resolution.value"
                                    :value="resolution.value"
                                >
                                    {{ resolution.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        label="Subtitles"
                        for="subtitles"
                        help-text="Also upload the subtitle files next to a video (.srt, .ass, .ssa and .vtt)"
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="subtitles"
                                v-model="form.settings.subtitles"
                            />
                        </div>
                    </FormGroup>

                    <FormGroup
                        label="Metadata"
                        for="metadata"
                        help-text="Also upload a .json file next to each video with its title, description, poster and tracks, so a website or app can show it"
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="metadata"
                                v-model="form.settings.metadata"
                            />
                        </div>
                    </FormGroup>

                    <template v-if="showAdvancedSettings">
                        <div class="mt-6 mb-4 border-b border-border/60 pb-2">
                            <h3 class="text-base font-normal">Uploading</h3>
                            <p class="text-xs text-muted-foreground">
                                Keep your internet connection free when you need
                                it.
                            </p>
                        </div>

                        <FormGroup
                            label="Upload"
                            for="upload_hours"
                            :error="
                                errors['settings.upload_hours.start'] ??
                                errors['settings.upload_hours.end']
                            "
                            is-advanced
                        >
                            <Select v-model="form.settings.upload_mode">
                                <SelectTrigger id="upload_hours">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="mode in hourModes"
                                        :key="mode.value"
                                        :value="mode.value"
                                    >
                                        {{ mode.label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <HoursSelect
                                v-if="form.settings.upload_mode === 'daily'"
                                v-model:start="form.settings.upload_hours.start"
                                v-model:end="form.settings.upload_hours.end"
                                label="Upload"
                                class="mt-2"
                            />
                        </FormGroup>

                        <FormGroup
                            label="Speed Limit"
                            for="speed_limit"
                            :error="errors['settings.speed_limit_mb']"
                            help-text="Set to 0 for no limit"
                            is-advanced
                        >
                            <div class="flex items-center gap-2">
                                <Input
                                    id="speed_limit"
                                    :aria-invalid="
                                        Boolean(
                                            errors['settings.speed_limit_mb'],
                                        )
                                    "
                                    v-model.number="
                                        form.settings.speed_limit_mb
                                    "
                                    type="number"
                                    min="0"
                                    class="w-32"
                                />
                                <span class="text-sm text-muted-foreground">
                                    MB/s
                                </span>
                            </div>
                        </FormGroup>

                        <FormGroup
                            label="Uploads at Once"
                            for="parallel_uploads"
                            :error="errors['settings.parallel_uploads']"
                            is-advanced
                        >
                            <Input
                                id="parallel_uploads"
                                :aria-invalid="
                                    Boolean(errors['settings.parallel_uploads'])
                                "
                                v-model.number="form.settings.parallel_uploads"
                                type="number"
                                min="1"
                                max="8"
                                class="w-32"
                            />
                        </FormGroup>
                    </template>

                    <Alert
                        v-if="connectionError"
                        variant="destructive"
                        class="mb-4"
                        data-test="service-connection-error"
                        ><FontAwesomeIcon
                            :icon="faCircleExclamation"
                        /><AlertDescription>{{
                            connectionError
                        }}</AlertDescription></Alert
                    >
                    <div ref="testResultEl">
                        <Alert
                            v-if="testResult"
                            data-test="service-test-result"
                            :variant="
                                testResult.successful
                                    ? 'default'
                                    : 'destructive'
                            "
                            :class="
                                testResult.successful
                                    ? 'border-success/50 bg-success/10'
                                    : undefined
                            "
                        >
                            <FontAwesomeIcon
                                :icon="
                                    testResult.successful
                                        ? faCircleCheck
                                        : faCircleExclamation
                                "
                                :class="
                                    testResult.successful
                                        ? 'text-success'
                                        : undefined
                                "
                            />
                            <AlertDescription
                                :class="
                                    testResult.successful
                                        ? 'text-foreground'
                                        : undefined
                                "
                            >
                                {{ testResult.message }}
                            </AlertDescription>
                        </Alert>
                    </div>
                </form>

                <DialogFooter class="sm:justify-between">
                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <Button
                            v-if="editing"
                            type="button"
                            variant="destructive"
                            @click="isDeleteOpen = true"
                        >
                            Delete
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            :aria-pressed="showAdvancedSettings"
                            @click="toggleAdvancedSettings"
                        >
                            <FontAwesomeIcon :icon="faCog" />
                            {{
                                showAdvancedSettings
                                    ? 'Hide Advanced'
                                    : 'Show Advanced'
                            }}
                        </Button>
                    </div>

                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="test.processing"
                            data-test="test-service-connection"
                            @click="runTest"
                        >
                            <Spinner v-if="test.processing" />
                            Test
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="isFormOpen = false"
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            form="connect-form"
                            :disabled="form.processing"
                            data-test="save-service-connection"
                            ><Spinner v-if="form.processing" />Save</Button
                        >
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <MediaServerDialog
            v-model:open="isMediaServerOpen"
            :type="mediaServerType"
            :connection="editingMediaServer"
        />
        <ConfirmDialog
            v-model:open="isDeleteOpen"
            title="Delete Connection"
            :description="deleteDescription"
            :loading="deleting"
            confirm-label="Delete"
            variant="destructive"
            @confirm="destroy"
        />
        <ConfirmDialog
            v-model:open="isMoveOpen"
            title="Change Where Files Are Stored"
            :description="moveDescription"
            confirm-label="Save"
            @confirm="save"
        />
        <SyncStorageDialog
            v-model:open="isFirstSyncOpen"
            :connections="firstSync ? [firstSync] : []"
            is-first-sync
        />
        <PendingChangesModal
            v-model:open="isPendingChangesOpen"
            @stay="stayOnPage"
            @discard="discardAndLeave"
        />
    </div>
</template>
