<script setup lang="ts">
import {
    faCheck,
    faCircleCheck,
    faCircleExclamation,
    faCircleInfo,
    faCopy,
    faPlus,
    faWrench,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, useForm, useHttp, usePage } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import ArrConnectionController from '@/actions/App/Http/Controllers/Settings/ArrConnectionController';
import ArrPathMappingController from '@/actions/App/Http/Controllers/Settings/ArrPathMappingController';
import SetupArrWebhookController from '@/actions/App/Http/Controllers/Settings/SetupArrWebhookController';
import TestArrConnectionController from '@/actions/App/Http/Controllers/Settings/TestArrConnectionController';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PasswordInput from '@/components/PasswordInput.vue';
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
import { edit as editMediaManagement } from '@/routes/settings/media-management';

type ArrConnection = {
    id: number;
    name: string;
    url: string;
    enabled: boolean;
    apiVersion: string | null;
    cidarrUrl: string;
    webhookPath: string;
};

type WebhookStatus = {
    state:
        | 'configured'
        | 'outdated'
        | 'missing'
        | 'unauthorized'
        | 'unreachable';
    reason: string | null;
};

type ArrPathMapping = {
    id: number;
    arrConnectionId: number;
    connectionName: string;
    remotePath: string;
    localPath: string;
};

type PathMappingStatus = {
    state: 'ok' | 'missing' | 'broken' | 'unused' | 'unknown';
    reason: string | null;
};

type TestResult = {
    successful: boolean;
    message: string;
    instanceName?: string;
    rootFolders?: {
        path: string;
        localPath: string;
        accessible: boolean;
        existsInCidarr: boolean;
    }[];
};

type WebhookSetupResult = {
    successful: boolean;
    message: string;
};

const props = defineProps<{
    type: string;
    label: string;
    defaultUrl: string;
    defaultCidarrUrl: string;
    connections: ArrConnection[];
    pathMappings: ArrPathMapping[];
    webhookStatuses?: Record<number, WebhookStatus>;
    pathMappingStatuses?: Record<number, PathMappingStatus>;
}>();

const page = usePage<{ requireApproval?: boolean }>();
const requireApproval = computed(() => Boolean(page.props.requireApproval));

const mappingStatusBadges: Record<
    PathMappingStatus['state'],
    { label: string; badge: string; text: string }
> = {
    ok: {
        label: 'OK',
        badge: 'border-success/50 text-success',
        text: 'text-success',
    },
    missing: {
        label: 'Not found',
        badge: 'border-destructive/60 text-destructive',
        text: 'text-destructive',
    },
    broken: {
        label: 'Not working',
        badge: 'border-destructive/60 text-destructive',
        text: 'text-destructive',
    },
    unused: {
        label: 'Not used',
        badge: 'border-warning/60 text-warning',
        text: 'text-warning',
    },
    unknown: {
        label: 'Unknown',
        badge: 'text-muted-foreground',
        text: 'text-muted-foreground',
    },
};

function mappingStatus(mapping: ArrPathMapping): PathMappingStatus | null {
    return props.pathMappingStatuses?.[mapping.id] ?? null;
}

watch(
    () => props.pathMappingStatuses,
    (statuses) => {
        if (statuses !== undefined) {
            router.reload({ only: ['systemHealth'] });
        }
    },
);

const isOpen = ref(false);
const editing = ref<ArrConnection | null>(null);
const testResult = ref<TestResult | null>(null);
const webhookResult = ref<WebhookSetupResult | null>(null);

const isMappingOpen = ref(false);
const editingMapping = ref<ArrPathMapping | null>(null);

const mappingForm = useForm({
    arr_connection_id: '',
    remote_path: '',
    local_path: '',
});

const remotePathMappingWikiUrl = computed(
    () =>
        `https://wiki.servarr.com/${props.type}/settings#remote-path-mappings`,
);

const remotePathPlaceholder = computed(() =>
    props.type === 'sonarr' ? '/tv' : '/movies',
);

const localPathPlaceholder = computed(() =>
    props.type === 'sonarr' ? '/data/tv' : '/data/movies',
);

const mappingModalTitle = computed(() =>
    editingMapping.value
        ? 'Edit Remote Path Mapping'
        : 'Add Remote Path Mapping',
);

const remotePathHelpText = computed(
    () => `Root path to the directory as ${props.label} sees it.`,
);

const localPathHelpText =
    'Path that Cidarr should use to access the same directory.';

function openMapping(mapping: ArrPathMapping | null): void {
    editingMapping.value = mapping;
    mappingForm.clearErrors();
    mappingForm.defaults({
        arr_connection_id: String(
            mapping?.arrConnectionId ?? props.connections[0]?.id ?? '',
        ),
        remote_path: mapping?.remotePath ?? '',
        local_path: mapping?.localPath ?? '',
    });
    mappingForm.reset();
    isMappingOpen.value = true;
}

function saveMapping(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            isMappingOpen.value = false;
        },
    };

    if (editingMapping.value) {
        mappingForm.put(
            ArrPathMappingController.update.url({
                type: props.type,
                arrPathMapping: editingMapping.value.id,
            }),
            options,
        );
    } else {
        mappingForm.post(
            ArrPathMappingController.store.url(props.type),
            options,
        );
    }
}

function destroyMapping(): void {
    if (
        !editingMapping.value ||
        !window.confirm(
            `Delete the remote path mapping "${editingMapping.value.remotePath}" → "${editingMapping.value.localPath}"?`,
        )
    ) {
        return;
    }

    router.delete(
        ArrPathMappingController.destroy.url({
            type: props.type,
            arrPathMapping: editingMapping.value.id,
        }),
        {
            preserveScroll: true,
            onSuccess: () => {
                isMappingOpen.value = false;
            },
        },
    );
}

const { copy: copyWebhookUrl, copied: webhookCopied } = useClipboard({
    legacy: true,
});

const form = useForm({
    name: '',
    url: '',
    cidarr_url: '',
    api_key: '',
    enabled: true,
    setup_webhook: true,
});

const test = useHttp<
    { url: string; api_key: string; connection_id: number | null },
    TestResult
>({ url: '', api_key: '', connection_id: null });

const webhookSetup = useHttp<{ cidarr_url: string }, WebhookSetupResult>({
    cidarr_url: '',
});

const connectionError = computed(
    () => (form.errors as { connection?: string }).connection,
);

const title = computed(() =>
    editing.value
        ? `Edit ${props.label} - ${editing.value.name}`
        : `Add ${props.label}`,
);

const defaultCidarrPlaceholder = 'http://cidarr:5656';

const urlHelpText = computed(
    () =>
        `Including the URL base if ${props.label} uses one, such as ${props.defaultUrl}/${props.type}`,
);

const apiKeyHelpText = computed(() =>
    editing.value
        ? 'Leave empty to keep the current key'
        : `Found in ${props.label} under Settings → General → Security`,
);

const cidarrUrlHelpText = computed(
    () =>
        `How ${props.label} reaches Cidarr (such as ${defaultCidarrPlaceholder} in Docker).`,
);

const addWebhookHelpText = computed(() =>
    form.enabled
        ? `Creates the Cidarr webhook in ${props.label} with all required triggers right after saving.`
        : `Enable this connection first so Cidarr can reach ${props.label}'s API to register the webhook.`,
);

const hasUnsavedConnectionChanges = computed(() => {
    if (!editing.value) {
        return false;
    }

    return (
        form.url !== editing.value.url ||
        form.api_key !== '' ||
        form.enabled !== editing.value.enabled
    );
});

const fullWebhookUrl = computed(() =>
    editing.value
        ? `${form.cidarr_url.replace(/\/+$/, '')}${editing.value.webhookPath}`
        : '',
);

const editingWebhookStatus = computed<WebhookStatus | null>(() => {
    if (!editing.value || !props.webhookStatuses) {
        return null;
    }

    return props.webhookStatuses[editing.value.id] ?? null;
});

const hasExistingWebhook = computed(
    () =>
        editingWebhookStatus.value?.state === 'configured' ||
        editingWebhookStatus.value?.state === 'outdated',
);

const isConnectionFailing = computed(
    () =>
        editingWebhookStatus.value?.state === 'unreachable' ||
        editingWebhookStatus.value?.state === 'unauthorized',
);

const liveConnectionFailure = computed(() => {
    if (
        !editing.value?.enabled ||
        hasUnsavedConnectionChanges.value ||
        !isConnectionFailing.value
    ) {
        return null;
    }

    return (
        editingWebhookStatus.value?.reason ?? `Could not reach ${props.label}.`
    );
});

const canSetupWebhook = computed(
    () =>
        editing.value !== null &&
        editing.value.enabled &&
        !hasUnsavedConnectionChanges.value &&
        form.cidarr_url.trim() !== '' &&
        !webhookSetup.processing,
);

const editWebhookHelpText = computed(() => {
    if (!editing.value) {
        return '';
    }

    if (!editing.value.enabled) {
        return `Enable and save this connection first so Cidarr can reach ${props.label}'s API, or copy the URL to add it manually.`;
    }

    if (hasUnsavedConnectionChanges.value) {
        return 'Save your connection changes first before setting up the webhook.';
    }

    if (props.webhookStatuses === undefined) {
        return `Checking webhook status in ${props.label}…`;
    }

    const status = editingWebhookStatus.value;

    if (status?.state === 'configured') {
        return `Webhook is configured in ${props.label}. Update it if you changed Cidarr's URL or regenerated the API key.`;
    }

    if (status?.state === 'outdated') {
        return `${status.reason ?? 'The webhook is out of date.'} Click Update in ${props.label} to fix it automatically.`;
    }

    if (status?.state === 'unreachable' || status?.state === 'unauthorized') {
        return `Fix the connection above so Cidarr can check or set up the webhook, or copy the URL to add it manually.`;
    }

    return `Not set up yet. Click Set up in ${props.label} to register the webhook with all required triggers automatically.`;
});

function webhookStatusFor(connection: ArrConnection): WebhookStatus | null {
    if (!props.webhookStatuses) {
        return null;
    }

    return props.webhookStatuses[connection.id] ?? null;
}

function open(connection: ArrConnection | null): void {
    editing.value = connection;
    testResult.value = null;
    webhookResult.value = null;
    form.clearErrors();
    form.defaults({
        name: connection?.name ?? props.label,
        url: connection?.url ?? props.defaultUrl,
        cidarr_url: connection?.cidarrUrl ?? props.defaultCidarrUrl,
        api_key: '',
        enabled: connection?.enabled ?? true,
        setup_webhook: true,
    });
    form.reset();
    isOpen.value = true;

    if (connection?.enabled && props.webhookStatuses !== undefined) {
        router.reload({ only: ['webhookStatuses'] });
    }
}

function setupWebhook(): void {
    if (!editing.value) {
        return;
    }

    webhookResult.value = null;
    webhookSetup.cidarr_url = form.cidarr_url;
    webhookSetup
        .post(
            SetupArrWebhookController.url({
                type: props.type,
                arrConnection: editing.value.id,
            }),
            {
                onSuccess: (result: WebhookSetupResult) => {
                    webhookResult.value = result;

                    if (result.successful && editing.value) {
                        editing.value = {
                            ...editing.value,
                            cidarrUrl: form.cidarr_url.replace(/\/+$/, ''),
                        };
                        router.reload({
                            only: [
                                'connections',
                                'webhookStatuses',
                                'pathMappingStatuses',
                            ],
                        });
                    }
                },
                onError: (errors: Record<string, string>) => {
                    webhookResult.value = {
                        successful: false,
                        message: Object.values(errors).join(' '),
                    };
                },
                onHttpException: (response: { status: number }) => {
                    webhookResult.value = {
                        successful: false,
                        message: `Could not set up webhook: Cidarr answered with HTTP ${response.status}.`,
                    };
                },
                onNetworkError: (error: Error) => {
                    webhookResult.value = {
                        successful: false,
                        message: `Could not reach Cidarr: ${error.message}`,
                    };
                },
            },
        )
        .catch(() => undefined);
}

function runTest(): void {
    testResult.value = null;
    test.url = form.url;
    test.api_key = form.api_key;
    test.connection_id = editing.value?.id ?? null;
    test.post(TestArrConnectionController.url(props.type), {
        onSuccess: (result: TestResult) => {
            testResult.value = result;
        },
        onError: (errors: Record<string, string>) => {
            testFailed(Object.values(errors).join(' '));
        },
        onHttpException: (response: { status: number }) => {
            testFailed(
                `The test could not run: Cidarr answered with HTTP ${response.status}.`,
            );
        },
        onNetworkError: (error: Error) => {
            testFailed(`The test could not reach Cidarr: ${error.message}`);
        },
    }).catch(() => undefined);
}

function testFailed(message: string): void {
    testResult.value = { successful: false, message };
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            isOpen.value = false;
        },
    };

    if (editing.value) {
        form.put(
            ArrConnectionController.update.url({
                type: props.type,
                arrConnection: editing.value.id,
            }),
            options,
        );
    } else {
        form.post(ArrConnectionController.store.url(props.type), options);
    }
}

function destroy(): void {
    if (
        !editing.value ||
        !window.confirm(
            `Delete the ${props.label} connection "${editing.value.name}"?`,
        )
    ) {
        return;
    }

    router.delete(
        ArrConnectionController.destroy.url({
            type: props.type,
            arrConnection: editing.value.id,
        }),
        {
            preserveScroll: true,
            onSuccess: () => {
                isOpen.value = false;
            },
        },
    );
}
</script>

<template>
    <Head :title="`${label} settings`" />

    <PageContentBody>
        <FieldSet :legend="label">
            <p class="mb-4 text-sm text-muted-foreground">
                Connect {{ label }} so Cidarr can automatically convert new
                imports and upgrades, trigger rescans after replacing files, and
                sync your library.
            </p>

            <div class="flex flex-wrap gap-2.5">
                <button
                    v-for="connection in connections"
                    :key="connection.id"
                    type="button"
                    class="min-h-[106px] w-[290px] rounded-[4px] bg-card p-2.5 text-left shadow-[0_0_10px_1px_rgba(0,0,0,0.1)] hover:shadow-[0_0_10px_1px_rgba(0,0,0,0.25)]"
                    :data-test="`arr-connection-${connection.id}`"
                    @click="open(connection)"
                >
                    <div class="mb-1 text-2xl font-light">
                        {{ connection.name }}
                    </div>
                    <div class="mb-2.5 truncate text-sm text-muted-foreground">
                        {{ connection.url }}
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <Badge
                            :variant="
                                connection.enabled ? 'default' : 'secondary'
                            "
                        >
                            {{ connection.enabled ? 'Enabled' : 'Disabled' }}
                        </Badge>
                        <Badge v-if="connection.apiVersion" variant="outline">
                            API {{ connection.apiVersion }}
                        </Badge>
                        <template v-if="connection.enabled">
                            <span
                                v-if="webhookStatuses === undefined"
                                class="inline-block h-[22px] w-20 animate-pulse rounded-full bg-muted"
                                aria-label="Checking webhook status"
                            />
                            <Badge
                                v-else-if="
                                    webhookStatusFor(connection)?.state ===
                                    'configured'
                                "
                                variant="outline"
                                class="border-success/50 text-success"
                            >
                                Webhook
                            </Badge>
                            <Badge
                                v-else-if="
                                    webhookStatusFor(connection)?.state ===
                                    'outdated'
                                "
                                variant="outline"
                                class="border-warning/60 text-warning"
                                :title="
                                    webhookStatusFor(connection)?.reason ??
                                    undefined
                                "
                            >
                                Webhook needs update
                            </Badge>
                            <Badge
                                v-else-if="
                                    webhookStatusFor(connection)?.state ===
                                    'unauthorized'
                                "
                                variant="outline"
                                class="border-destructive/60 text-destructive"
                                :title="
                                    webhookStatusFor(connection)?.reason ??
                                    undefined
                                "
                            >
                                Invalid API key
                            </Badge>
                            <Badge
                                v-else-if="
                                    webhookStatusFor(connection)?.state ===
                                    'unreachable'
                                "
                                variant="outline"
                                class="border-destructive/60 text-destructive"
                                :title="
                                    webhookStatusFor(connection)?.reason ??
                                    undefined
                                "
                            >
                                Unreachable
                            </Badge>
                            <Badge
                                v-else
                                variant="outline"
                                class="border-warning/60 text-warning"
                            >
                                Webhook not set up
                            </Badge>
                        </template>
                    </div>
                </button>

                <button
                    type="button"
                    class="flex min-h-[106px] w-[290px] items-center justify-center rounded-[4px] border-2 border-dashed border-border bg-card text-4xl text-muted-foreground hover:text-brand"
                    :aria-label="`Add ${label}`"
                    data-test="add-arr-connection"
                    @click="open(null)"
                >
                    <FontAwesomeIcon :icon="faPlus" />
                </button>
            </div>
        </FieldSet>

        <FieldSet legend="Remote Path Mappings" class="mt-8">
            <Alert
                class="mb-4 border-info/30 bg-info/10"
                data-test="remote-path-mappings-notice"
            >
                <FontAwesomeIcon :icon="faCircleInfo" class="text-info" />
                <AlertDescription class="inline">
                    Remote Path Mappings are very rarely required; if
                    {{ label }} and Cidarr are on the same system, it is better
                    to match your paths. For more information see the
                    <a
                        :href="remotePathMappingWikiUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-link underline underline-offset-2 hover:text-link-hover"
                    >
                        wiki </a
                    >.
                </AlertDescription>
            </Alert>

            <div
                v-if="pathMappings.length > 0"
                class="mb-3 overflow-x-auto rounded-[4px] bg-card shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
            >
                <table class="w-full text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/60 text-left text-xs text-muted-foreground"
                        >
                            <th class="px-3 py-2.5 font-medium">Connection</th>
                            <th class="px-3 py-2.5 font-medium">Remote Path</th>
                            <th class="px-3 py-2.5 font-medium">Local Path</th>
                            <th class="px-3 py-2.5 font-medium">Status</th>
                            <th class="w-10 px-3 py-2.5" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="mapping in pathMappings"
                            :key="mapping.id"
                            class="border-b border-border/40 last:border-b-0 hover:bg-accent/50"
                            :data-test="`path-mapping-row-${mapping.id}`"
                        >
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                {{ mapping.connectionName }}
                            </td>
                            <td class="px-3 py-2.5 font-mono text-xs">
                                {{ mapping.remotePath }}
                            </td>
                            <td class="px-3 py-2.5">
                                <div class="font-mono text-xs">
                                    {{ mapping.localPath }}
                                </div>
                                <div
                                    v-if="mappingStatus(mapping)?.reason"
                                    class="text-xs"
                                    :class="
                                        mappingStatusBadges[
                                            mappingStatus(mapping)!.state
                                        ].text
                                    "
                                    :data-test="`path-mapping-reason-${mapping.id}`"
                                >
                                    {{ mappingStatus(mapping)?.reason }}
                                </div>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <span
                                    v-if="pathMappingStatuses === undefined"
                                    class="inline-block h-[22px] w-16 animate-pulse rounded-full bg-muted"
                                />
                                <Badge
                                    v-else-if="mappingStatus(mapping)"
                                    variant="outline"
                                    :class="
                                        mappingStatusBadges[
                                            mappingStatus(mapping)!.state
                                        ].badge
                                    "
                                    :data-test="`path-mapping-status-${mapping.id}`"
                                >
                                    {{
                                        mappingStatusBadges[
                                            mappingStatus(mapping)!.state
                                        ].label
                                    }}
                                </Badge>
                            </td>
                            <td class="px-3 py-2.5 text-right">
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:text-foreground"
                                    :aria-label="`Edit mapping ${mapping.remotePath}`"
                                    :data-test="`edit-path-mapping-${mapping.id}`"
                                    @click="openMapping(mapping)"
                                >
                                    <FontAwesomeIcon :icon="faWrench" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="connections.length === 0"
                    data-test="add-path-mapping"
                    @click="openMapping(null)"
                >
                    <FontAwesomeIcon :icon="faPlus" />
                    Add Remote Path Mapping
                </Button>
                <span
                    v-if="connections.length === 0"
                    class="text-xs text-muted-foreground"
                >
                    Add a {{ label }} connection first.
                </span>
            </div>
        </FieldSet>
    </PageContentBody>

    <Dialog v-model:open="isOpen">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-[650px]">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription class="sr-only">
                    How Cidarr connects to {{ label }}
                </DialogDescription>
            </DialogHeader>

            <form id="arr-connection-form" @submit.prevent="save">
                <div class="mb-4 border-b border-border/60 pb-2">
                    <h3 class="text-base font-normal">Connection</h3>
                    <p class="text-xs text-muted-foreground">
                        Lets Cidarr trigger rescans in {{ label }} after
                        converting and sync your library.
                    </p>
                </div>

                <Alert
                    v-if="liveConnectionFailure"
                    variant="destructive"
                    class="mb-4"
                    data-test="arr-live-connection-error"
                >
                    <AlertDescription>{{
                        liveConnectionFailure
                    }}</AlertDescription>
                </Alert>

                <FormGroup label="Name" for="name" :error="form.errors.name">
                    <Input
                        id="name"
                        v-model="form.name"
                        required
                        :aria-invalid="Boolean(form.errors.name)"
                    />
                </FormGroup>

                <FormGroup
                    label="Enable"
                    for="enabled"
                    help-text="Disabled connections are kept but not used"
                    :error="form.errors.enabled"
                >
                    <Checkbox id="enabled" v-model="form.enabled" />
                </FormGroup>

                <FormGroup
                    label="URL"
                    for="url"
                    :help-text="urlHelpText"
                    :error="form.errors.url"
                >
                    <Input
                        id="url"
                        v-model="form.url"
                        type="url"
                        required
                        :placeholder="defaultUrl"
                        :aria-invalid="Boolean(form.errors.url)"
                    />
                </FormGroup>

                <FormGroup
                    label="API Key"
                    for="api_key"
                    :help-text="apiKeyHelpText"
                    :error="form.errors.api_key"
                >
                    <PasswordInput
                        id="api_key"
                        v-model="form.api_key"
                        :required="!editing"
                        autocomplete="off"
                        :aria-invalid="Boolean(form.errors.api_key)"
                    />
                </FormGroup>

                <div class="mt-6 mb-4 border-b border-border/60 pb-2">
                    <h3 class="text-base font-normal">
                        Webhook &amp; New Imports
                    </h3>
                    <p class="text-xs text-muted-foreground">
                        Existing library files are only analysed until you
                        convert them.
                        <template v-if="requireApproval">
                            Approval-first mode is enabled in
                            <Link
                                :href="editMediaManagement()"
                                class="text-link hover:underline"
                                >Media Management</Link
                            >, so new {{ label }} imports wait in Needs Work for
                            your click.
                        </template>
                        <template v-else>
                            New {{ label }} imports for managed titles are
                            queued for conversion automatically — you can switch
                            to approval-first mode in
                            <Link
                                :href="editMediaManagement()"
                                class="text-link hover:underline"
                                >Media Management</Link
                            >.
                        </template>
                    </p>
                </div>

                <FormGroup
                    label="Cidarr URL"
                    for="cidarr_url"
                    :help-text="cidarrUrlHelpText"
                    :error="form.errors.cidarr_url"
                >
                    <Input
                        id="cidarr_url"
                        v-model="form.cidarr_url"
                        type="url"
                        :placeholder="defaultCidarrPlaceholder"
                        :aria-invalid="Boolean(form.errors.cidarr_url)"
                        data-test="arr-cidarr-url"
                    />
                </FormGroup>

                <FormGroup
                    v-if="!editing"
                    label="Webhook"
                    for="setup_webhook"
                    :help-text="addWebhookHelpText"
                >
                    <div class="flex items-start gap-2 pt-1.5">
                        <Checkbox
                            id="setup_webhook"
                            v-model="form.setup_webhook"
                            :disabled="!form.enabled"
                            class="mt-0.5"
                            data-test="setup-webhook-on-add"
                        />
                        <label
                            for="setup_webhook"
                            class="cursor-pointer text-sm leading-snug select-none"
                            :class="{
                                'cursor-not-allowed text-muted-foreground':
                                    !form.enabled,
                            }"
                        >
                            Set up the webhook in {{ label }} automatically when
                            saving
                        </label>
                    </div>
                </FormGroup>

                <FormGroup
                    v-else
                    label="Webhook"
                    :help-text="editWebhookHelpText"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="!canSetupWebhook"
                            data-test="setup-arr-webhook"
                            @click="setupWebhook"
                        >
                            <Spinner v-if="webhookSetup.processing" />
                            {{
                                hasExistingWebhook
                                    ? `Update in ${label}`
                                    : `Set up in ${label}`
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            :disabled="form.cidarr_url.trim() === ''"
                            data-test="copy-arr-webhook-url"
                            @click="copyWebhookUrl(fullWebhookUrl)"
                        >
                            <FontAwesomeIcon
                                :icon="webhookCopied ? faCheck : faCopy"
                            />
                            {{ webhookCopied ? 'Copied' : 'Copy URL' }}
                        </Button>
                    </div>
                </FormGroup>

                <Alert
                    v-if="webhookResult"
                    :variant="
                        webhookResult.successful ? 'default' : 'destructive'
                    "
                    class="mb-4"
                    data-test="arr-webhook-result"
                >
                    <AlertDescription>
                        {{ webhookResult.message }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="connectionError"
                    variant="destructive"
                    data-test="arr-connection-error"
                >
                    <AlertDescription>{{ connectionError }}</AlertDescription>
                </Alert>

                <Alert
                    v-if="testResult"
                    :variant="testResult.successful ? 'default' : 'destructive'"
                    data-test="arr-test-result"
                >
                    <AlertDescription>
                        <p>{{ testResult.message }}</p>
                        <ul
                            v-if="testResult.rootFolders?.length"
                            class="mt-2 space-y-1 text-xs"
                        >
                            <li
                                v-for="folder in testResult.rootFolders"
                                :key="folder.path"
                                class="flex items-start gap-1.5"
                            >
                                <FontAwesomeIcon
                                    :icon="
                                        folder.existsInCidarr
                                            ? faCircleCheck
                                            : faCircleExclamation
                                    "
                                    class="mt-0.5 shrink-0"
                                    :class="
                                        folder.existsInCidarr
                                            ? 'text-success'
                                            : 'text-warning'
                                    "
                                />
                                <span class="font-mono break-all">
                                    {{ folder.path }}
                                    <template
                                        v-if="folder.localPath !== folder.path"
                                    >
                                        → {{ folder.localPath }}
                                    </template>
                                </span>
                                <span
                                    v-if="!folder.existsInCidarr"
                                    class="text-warning"
                                >
                                    (not found in Cidarr — add a Remote Path
                                    Mapping if mounted elsewhere)
                                </span>
                            </li>
                        </ul>
                    </AlertDescription>
                </Alert>
            </form>

            <DialogFooter class="sm:justify-between">
                <Button
                    v-if="editing"
                    type="button"
                    variant="destructive"
                    data-test="delete-arr-connection"
                    @click="destroy"
                >
                    Delete
                </Button>
                <span v-else />

                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="test.processing"
                        data-test="test-arr-connection"
                        @click="runTest"
                    >
                        <Spinner v-if="test.processing" />
                        Test
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        @click="isOpen = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="arr-connection-form"
                        :disabled="form.processing"
                        data-test="save-arr-connection"
                    >
                        <Spinner v-if="form.processing" />
                        Save
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="isMappingOpen">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-[600px]">
            <DialogHeader>
                <DialogTitle>{{ mappingModalTitle }}</DialogTitle>
                <DialogDescription class="sr-only">
                    Map a folder path reported by {{ label }} to the path Cidarr
                    sees on disk
                </DialogDescription>
            </DialogHeader>

            <form id="arr-path-mapping-form" @submit.prevent="saveMapping">
                <FormGroup
                    label="Connection"
                    for="mapping_connection"
                    :error="mappingForm.errors.arr_connection_id"
                >
                    <Select v-model="mappingForm.arr_connection_id">
                        <SelectTrigger
                            id="mapping_connection"
                            :aria-invalid="
                                Boolean(mappingForm.errors.arr_connection_id)
                            "
                        >
                            <SelectValue placeholder="Select a connection" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="connection in connections"
                                :key="connection.id"
                                :value="String(connection.id)"
                            >
                                {{ connection.name }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormGroup>

                <FormGroup
                    label="Remote Path"
                    for="remote_path"
                    :help-text="remotePathHelpText"
                    :error="mappingForm.errors.remote_path"
                >
                    <Input
                        id="remote_path"
                        v-model="mappingForm.remote_path"
                        required
                        class="font-mono"
                        :placeholder="remotePathPlaceholder"
                        :aria-invalid="Boolean(mappingForm.errors.remote_path)"
                        data-test="mapping-remote-path"
                    />
                </FormGroup>

                <FormGroup
                    label="Local Path"
                    for="local_path"
                    :help-text="localPathHelpText"
                    :error="mappingForm.errors.local_path"
                >
                    <Input
                        id="local_path"
                        v-model="mappingForm.local_path"
                        required
                        class="font-mono"
                        :placeholder="localPathPlaceholder"
                        :aria-invalid="Boolean(mappingForm.errors.local_path)"
                        data-test="mapping-local-path"
                    />
                </FormGroup>
            </form>

            <DialogFooter class="sm:justify-between">
                <Button
                    v-if="editingMapping"
                    type="button"
                    variant="destructive"
                    data-test="delete-path-mapping"
                    @click="destroyMapping"
                >
                    Delete
                </Button>
                <span v-else />

                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="isMappingOpen = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="arr-path-mapping-form"
                        :disabled="mappingForm.processing"
                        data-test="save-path-mapping"
                    >
                        <Spinner v-if="mappingForm.processing" />
                        Save
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
