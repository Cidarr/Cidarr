<script setup lang="ts">
import {
    faCircleCheck,
    faCircleExclamation,
    faCog,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { router, useForm, useHttp } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import PlexSignInController from '@/actions/App/Http/Controllers/Settings/PlexSignInController';
import ServiceConnectionController from '@/actions/App/Http/Controllers/Settings/ServiceConnectionController';
import TestServiceConnectionController from '@/actions/App/Http/Controllers/Settings/TestServiceConnectionController';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FormGroup from '@/components/FormGroup.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { usePendingChanges } from '@/composables/usePendingChanges';
import type { MediaServerConnection, MediaServerType } from '@/types/connect';

type TestResult = {
    successful: boolean;
    hasWarning?: boolean;
    message: string;
};

type PlexServer = { label: string; url: string };

type PlexPinResponse = { error: string | null; pinId: number; url: string };

type PlexTokenResponse = {
    error: string | null;
    token: string | null;
    servers: PlexServer[];
};

const SIGN_IN_POLL_MS = 2000;

const props = defineProps<{
    type: MediaServerType;
    connection: MediaServerConnection | null;
}>();

const isOpen = defineModel<boolean>('open', { required: true });

const { showAdvancedSettings, toggleAdvancedSettings } = useAdvancedSettings();

const servers: Record<
    MediaServerType,
    { name: string; url: string; keyHelp: string }
> = {
    jellyfin: {
        name: 'Jellyfin',
        url: 'http://jellyfin:8096',
        keyHelp: 'In Jellyfin, open the Dashboard and add a key under API Keys',
    },
    emby: {
        name: 'Emby',
        url: 'http://emby:8096',
        keyHelp: 'In Emby, open the settings and add a key under API Keys',
    },
    plex: {
        name: 'Plex',
        url: 'http://plex:32400',
        keyHelp: 'Filled in when you sign in with Plex',
    },
};

const isDeleteOpen = ref(false);
const isDeleting = ref(false);
const testResult = ref<TestResult | null>(null);
const testResultEl = ref<HTMLElement | null>(null);
const pinId = ref<number | null>(null);
const signInError = ref<string | null>(null);
const plexServers = ref<PlexServer[]>([]);
let plexWindow: Window | null = null;

const form = useForm(formValues());

const test = useHttp<ReturnType<typeof testValues>, TestResult>(testValues());
const startSignIn = useHttp<Record<string, never>, PlexPinResponse>({});
const finishSignIn = useHttp<Record<string, never>, PlexTokenResponse>({});

const {
    isModalOpen: isPendingChangesOpen,
    stay: stayOnPage,
    discardAndLeave,
} = usePendingChanges(() => isOpen.value && form.isDirty);

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const server = computed(() => servers[props.type]);
const isPlex = computed(() => props.type === 'plex');
const isSignedIn = computed(
    () =>
        form.settings.api_key !== '' ||
        (props.connection !== null && props.connection.error === null),
);
const isSigningIn = computed(
    () => startSignIn.processing || pinId.value !== null,
);
const title = computed(() =>
    props.connection
        ? `Edit Connection - ${props.connection.name}`
        : `Add Connection - ${server.value.name}`,
);
const keyHelpText = computed(() => {
    if (!props.connection) {
        return server.value.keyHelp;
    }

    return isPlex.value
        ? 'Leave empty to keep the current sign-in'
        : 'Leave empty to keep the current key';
});

const { pause: stopPolling, resume: startPolling } = useIntervalFn(
    checkSignIn,
    SIGN_IN_POLL_MS,
    { immediate: false },
);

watch(isOpen, (open) => {
    stopSignIn();
    test.cancel();

    if (!open) {
        return;
    }

    testResult.value = null;
    signInError.value = null;
    plexServers.value = [];
    form.clearErrors();
    form.defaults(formValues());
    form.reset();
});

function formValues() {
    return {
        type: props.type as string,
        name: props.connection?.name ?? servers[props.type].name,
        enabled: props.connection?.enabled ?? true,
        settings: {
            url: props.connection?.settings.url ?? '',
            api_key: '',
            map_from: props.connection?.settings.map_from ?? '',
            map_to: props.connection?.settings.map_to ?? '',
        },
    };
}

function testValues() {
    return {
        connection_id: props.connection?.id ?? null,
        type: props.type as string,
        settings: formValues().settings,
    };
}

function stopSignIn(): void {
    stopPolling();
    startSignIn.cancel();
    finishSignIn.cancel();
    plexWindow?.close();
    plexWindow = null;
    pinId.value = null;
}

function failSignIn(message: string): void {
    stopSignIn();
    signInError.value = message;
}

function signIn(): void {
    stopSignIn();
    signInError.value = null;
    plexWindow = window.open('about:blank', '_blank', 'width=600,height=750');

    startSignIn
        .post(PlexSignInController.store.url(), {
            onSuccess: (response: PlexPinResponse) => {
                if (response.error !== null || !plexWindow) {
                    failSignIn(
                        response.error ??
                            'Your browser blocked the Plex window. Allow pop-ups for Cidarr and try again.',
                    );

                    return;
                }

                plexWindow.location.href = response.url;
                pinId.value = response.pinId;
                startPolling();
            },
            onHttpException: (response: { status: number }) => {
                failSignIn(`Cidarr answered with HTTP ${response.status}.`);
            },
            onNetworkError: (error: Error) => {
                failSignIn(`Can't reach Cidarr: ${error.message}`);
            },
        })
        .catch(() => undefined);
}

function checkSignIn(): void {
    const currentPin = pinId.value;

    if (currentPin === null || finishSignIn.processing) {
        return;
    }

    finishSignIn
        .get(PlexSignInController.show.url(currentPin), {
            onSuccess: (response: PlexTokenResponse) => {
                if (pinId.value !== currentPin) {
                    return;
                }

                if (response.error !== null) {
                    failSignIn(response.error);

                    return;
                }

                if (response.token === null) {
                    return;
                }

                stopSignIn();
                form.clearErrors();
                form.settings.api_key = response.token;
                plexServers.value = response.servers;
                form.settings.url ||= response.servers[0]?.url ?? '';
            },
            onHttpException: (response: { status: number }) => {
                failSignIn(`Cidarr answered with HTTP ${response.status}.`);
            },
        })
        .catch(() => undefined);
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
    signInError.value = null;
    testResult.value = null;
    test.connection_id = props.connection?.id ?? null;
    test.type = props.type;
    test.settings = { ...form.settings };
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

function save(): void {
    signInError.value = null;
    testResult.value = null;

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            isOpen.value = false;
        },
        onError: () => {
            void nextTick(() => {
                document
                    .querySelector(
                        '#media-server-form [role="alert"]:not(#media-server-error)',
                    )
                    ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        },
    };

    if (props.connection) {
        form.put(
            ServiceConnectionController.update.url(props.connection.id),
            options,
        );
    } else {
        form.post(ServiceConnectionController.store.url(), options);
    }
}

function destroy(): void {
    if (!props.connection || isDeleting.value) {
        return;
    }

    isDeleting.value = true;

    router.delete(
        ServiceConnectionController.destroy.url(props.connection.id),
        {
            preserveScroll: true,
            onSuccess: () => {
                isDeleteOpen.value = false;
                isOpen.value = false;
            },
            onFinish: () => {
                isDeleting.value = false;
            },
        },
    );
}
</script>

<template>
    <div>
        <Dialog v-model:open="isOpen">
            <DialogContent class="overflow-y-auto sm:max-w-[650px]">
                <DialogHeader>
                    <DialogTitle>{{ title }}</DialogTitle>
                    <DialogDescription>
                        Cidarr tells {{ server.name }} to update its library
                        after it replaces or restores a file.
                    </DialogDescription>
                </DialogHeader>

                <form id="media-server-form" @submit.prevent="save">
                    <Alert
                        v-if="connection?.enabled && connection.error"
                        id="media-server-error"
                        variant="destructive"
                        class="mb-4"
                        data-test="media-server-error"
                    >
                        <FontAwesomeIcon :icon="faCircleExclamation" />
                        <AlertDescription class="break-words">{{
                            connection.error
                        }}</AlertDescription>
                    </Alert>

                    <FormGroup label="Name" for="name" :error="errors['name']">
                        <Input
                            id="name"
                            v-model="form.name"
                            :aria-invalid="Boolean(errors['name'])"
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

                    <FormGroup
                        v-if="isPlex"
                        label="Plex Account"
                        :error="
                            signInError ??
                            (showAdvancedSettings
                                ? undefined
                                : errors['settings.api_key'])
                        "
                        help-text="Cidarr will show up in your Plex account under Authorized Devices"
                    >
                        <div class="flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="startSignIn.processing"
                                data-test="plex-sign-in"
                                @click="signIn"
                            >
                                <Spinner v-if="isSigningIn" />
                                {{
                                    isSigningIn
                                        ? 'Waiting for Plex…'
                                        : connection || isSignedIn
                                          ? 'Sign In Again'
                                          : 'Sign In With Plex'
                                }}
                            </Button>
                            <span
                                v-if="isSignedIn && !isSigningIn"
                                class="text-sm"
                            >
                                <FontAwesomeIcon
                                    :icon="faCircleCheck"
                                    class="mr-1 text-success"
                                />
                                Signed in
                            </span>
                        </div>
                    </FormGroup>

                    <FormGroup
                        v-if="plexServers.length > 0"
                        label="Server"
                        for="plex_server"
                        help-text="Choose an address that Cidarr can reach"
                    >
                        <Select v-model="form.settings.url">
                            <SelectTrigger id="plex_server">
                                <SelectValue placeholder="Other address" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="item in plexServers"
                                    :key="item.url"
                                    :value="item.url"
                                >
                                    {{ item.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        label="URL"
                        for="url"
                        :error="errors['settings.url']"
                        :help-text="`The address of ${server.name}, with the port`"
                    >
                        <Input
                            id="url"
                            v-model="form.settings.url"
                            type="url"
                            required
                            :placeholder="server.url"
                            :aria-invalid="Boolean(errors['settings.url'])"
                        />
                    </FormGroup>

                    <FormGroup
                        v-if="!isPlex || showAdvancedSettings"
                        :label="isPlex ? 'Authentication Token' : 'API Key'"
                        for="api_key"
                        :error="errors['settings.api_key']"
                        :help-text="keyHelpText"
                        :is-advanced="isPlex"
                    >
                        <PasswordInput
                            id="api_key"
                            v-model="form.settings.api_key"
                            :required="!connection && !isPlex"
                            autocomplete="off"
                            :aria-invalid="Boolean(errors['settings.api_key'])"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Map Paths From"
                        for="map_from"
                        :error="errors['settings.map_from']"
                        :help-text="`Only needed if ${server.name} uses another path. The path in Cidarr, such as /media`"
                    >
                        <Input
                            id="map_from"
                            v-model="form.settings.map_from"
                            class="font-mono"
                            :aria-invalid="Boolean(errors['settings.map_from'])"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Map Paths To"
                        for="map_to"
                        :error="errors['settings.map_to']"
                        :help-text="`The path of the same folder in ${server.name}, such as /data/media`"
                    >
                        <Input
                            id="map_to"
                            v-model="form.settings.map_to"
                            class="font-mono"
                            :aria-invalid="Boolean(errors['settings.map_to'])"
                        />
                    </FormGroup>

                    <Alert
                        v-if="errors['connection']"
                        variant="destructive"
                        class="mb-4"
                        data-test="media-server-save-error"
                    >
                        <FontAwesomeIcon :icon="faCircleExclamation" />
                        <AlertDescription class="break-words">{{
                            errors['connection']
                        }}</AlertDescription>
                    </Alert>
                    <div ref="testResultEl">
                        <Alert
                            v-if="testResult"
                            data-test="media-server-test-result"
                            :variant="
                                testResult.successful
                                    ? 'default'
                                    : 'destructive'
                            "
                            :class="{
                                'border-warning/40 bg-warning/10':
                                    testResult.hasWarning,
                                'border-success/50 bg-success/10':
                                    testResult.successful &&
                                    !testResult.hasWarning,
                            }"
                        >
                            <FontAwesomeIcon
                                :icon="
                                    testResult.hasWarning
                                        ? faTriangleExclamation
                                        : testResult.successful
                                          ? faCircleCheck
                                          : faCircleExclamation
                                "
                            />
                            <AlertDescription
                                class="break-words"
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

                <DialogFooter
                    :class="
                        connection || isPlex
                            ? 'sm:justify-between'
                            : 'sm:justify-end'
                    "
                >
                    <div
                        v-if="connection || isPlex"
                        class="flex flex-col-reverse gap-2 sm:flex-row"
                    >
                        <Button
                            v-if="connection"
                            type="button"
                            variant="destructive"
                            @click="isDeleteOpen = true"
                        >
                            Delete
                        </Button>
                        <Button
                            v-if="isPlex"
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
                            data-test="test-media-server"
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
                            form="media-server-form"
                            :disabled="form.processing"
                            data-test="save-media-server"
                        >
                            <Spinner v-if="form.processing" />
                            Save
                        </Button>
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <ConfirmDialog
            v-model:open="isDeleteOpen"
            title="Delete Connection"
            :description="`Delete ${connection?.name}? Cidarr will no longer tell it when files are replaced or restored.`"
            :loading="isDeleting"
            confirm-label="Delete"
            variant="destructive"
            @confirm="destroy"
        />
        <PendingChangesModal
            v-model:open="isPendingChangesOpen"
            @stay="stayOnPage"
            @discard="discardAndLeave"
        />
    </div>
</template>
