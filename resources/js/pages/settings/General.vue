<script setup lang="ts">
import {
    faArrowsRotate,
    faCheck,
    faCircleExclamation,
    faCopy,
    faFloppyDisk,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import GeneralController from '@/actions/App/Http/Controllers/Settings/GeneralController';
import RegenerateApiKeyController from '@/actions/App/Http/Controllers/Settings/RegenerateApiKeyController';
import AdvancedSettingsButton from '@/components/AdvancedSettingsButton.vue';
import AuthenticationRequiredSelect from '@/components/AuthenticationRequiredSelect.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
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
import { usePendingChanges } from '@/composables/usePendingChanges';
import { index as arrIndex } from '@/routes/settings/arr';
import type { SelectOption } from '@/types';

const props = defineProps<{
    instanceName: string;
    applicationUrl: string;
    authenticationRequired: string;
    authenticationRequiredOptions: SelectOption[];
    username: string | null;
    passwordRules: string;
    apiKey: string;
    certificateValidation: string;
    certificateValidationOptions: SelectOption[];
    trustedNetworks: string;
    logLevel: string;
    logLevelOptions: SelectOption[];
    logRetentionDays: number;
    backupIntervalDays: number;
    backupRetentionDays: number;
    proxyEnabled: boolean;
    proxyType: string;
    proxyTypeOptions: SelectOption[];
    proxyHostname: string;
    proxyPort: number;
    proxyUsername: string;
    hasProxyPassword: boolean;
    proxyBypassFilter: string;
    proxyBypassLocalAddresses: boolean;
}>();

const form = useForm({
    instance_name: props.instanceName,
    application_url: props.applicationUrl,
    authentication_required: props.authenticationRequired,
    username: props.username ?? '',
    password: '',
    password_confirmation: '',
    certificate_validation: props.certificateValidation,
    trusted_networks: props.trustedNetworks,
    log_level: props.logLevel,
    log_retention_days: props.logRetentionDays,
    backup_interval_days: props.backupIntervalDays,
    backup_retention_days: props.backupRetentionDays,
    proxy_enabled: props.proxyEnabled,
    proxy_type: props.proxyType,
    proxy_hostname: props.proxyHostname,
    proxy_port: props.proxyPort,
    proxy_username: props.proxyUsername,
    proxy_password: '',
    clear_proxy_password: false,
    proxy_bypass_filter: props.proxyBypassFilter,
    proxy_bypass_local_addresses: props.proxyBypassLocalAddresses,
});

const advancedFields = [
    'instance_name',
    'application_url',
    'certificate_validation',
    'trusted_networks',
    'log_retention_days',
] as const;

const isRegenerateConfirmOpen = ref(false);
const regeneratingApiKey = ref(false);
const apiKeyJustRegenerated = ref(false);
const applicationUrlPlaceholder = 'https://cidarr.example.com';

const { copy, copied } = useClipboard({ legacy: true });
const { showAdvancedSettings } = useAdvancedSettings();
const {
    isModalOpen: isPendingChangesOpen,
    stay: stayOnPage,
    discardAndLeave,
} = usePendingChanges(() => form.isDirty);

const usesCredentials = computed(
    () => form.authentication_required !== 'external',
);

const passwordRequirements = computed<string | null>(() => {
    const minMatch = props.passwordRules.match(/minlength:\s*(\d+)/);
    const requirements: string[] = [];

    const hasLower = props.passwordRules.includes('required: lower');
    const hasUpper = props.passwordRules.includes('required: upper');

    if (hasLower && hasUpper) {
        requirements.push('upper and lowercase letters');
    } else if (hasLower) {
        requirements.push('lowercase letters');
    } else if (hasUpper) {
        requirements.push('uppercase letters');
    }

    if (props.passwordRules.includes('required: digit')) {
        requirements.push('a number');
    }

    if (props.passwordRules.includes('required: special')) {
        requirements.push('a symbol');
    }

    if (!minMatch && requirements.length === 0) {
        return null;
    }

    const minText = minMatch
        ? `At least ${minMatch[1]} characters`
        : 'Must include';

    if (requirements.length === 0) {
        return `${minText}.`;
    }

    const joined =
        requirements.length === 1
            ? requirements[0]
            : `${requirements.slice(0, -1).join(', ')}, and ${requirements[requirements.length - 1]}`;

    return minMatch
        ? `${minText}, including ${joined}.`
        : `${minText} ${joined}.`;
});

const passwordHelpText = computed<string | undefined>(() => {
    if (props.username === null) {
        return passwordRequirements.value ?? undefined;
    }

    return passwordRequirements.value
        ? `Leave empty to keep the current password. ${passwordRequirements.value}`
        : 'Leave empty to keep the current password.';
});

const proxyPasswordHelpText = computed(() => {
    if (form.clear_proxy_password) {
        return 'The saved password will be cleared when you save.';
    }

    if (props.hasProxyPassword) {
        return 'Leave empty to keep the current password.';
    }

    return 'You only need to enter a username and password if one is required. Leave them blank otherwise.';
});

watch(
    () => form.proxy_password,
    (value) => {
        if (value !== '') {
            form.clear_proxy_password = false;
        }
    },
);

function selectAll(event: FocusEvent): void {
    (event.target as HTMLInputElement).select();
}

function submit(): void {
    form.put(GeneralController.update.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset(
                'password',
                'password_confirmation',
                'proxy_password',
                'clear_proxy_password',
            );
            form.defaults();
        },
        onError: (errors) => {
            if (advancedFields.some((field) => field in errors)) {
                showAdvancedSettings.value = true;
            }

            if ('password' in errors || 'password_confirmation' in errors) {
                form.reset('password', 'password_confirmation');
            }

            if ('proxy_password' in errors) {
                form.reset('proxy_password');
            }
        },
    });
}

function confirmRegenerateApiKey(): void {
    if (regeneratingApiKey.value) {
        return;
    }

    regeneratingApiKey.value = true;

    router.post(
        RegenerateApiKeyController.url(),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                apiKeyJustRegenerated.value = true;
                isRegenerateConfirmOpen.value = false;
            },
            onFinish: () => {
                regeneratingApiKey.value = false;
            },
        },
    );
}
</script>

<template>
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
        <Head title="General Settings" />

        <PageToolbar>
            <AdvancedSettingsButton />
            <PageToolbarButton
                type="submit"
                :label="form.isDirty ? 'Save Changes' : 'No Changes'"
                :icon="faFloppyDisk"
                :is-spinning="form.processing"
                :is-disabled="!form.isDirty"
                data-test="save-settings-button"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet v-if="showAdvancedSettings" legend="Host">
                <FormGroup
                    label="Instance Name"
                    for="instance_name"
                    help-text="Shown in the browser tab title to help tell multiple Cidarr instances apart."
                    :error="form.errors.instance_name"
                    is-advanced
                >
                    <Input
                        id="instance_name"
                        v-model="form.instance_name"
                        required
                        :aria-invalid="Boolean(form.errors.instance_name)"
                        data-test="instance-name-input"
                    />
                </FormGroup>

                <FormGroup
                    label="Application URL"
                    for="application_url"
                    help-text="Optional URL used to reach Cidarr (e.g. from Sonarr or Radarr). Prefilled as the default Cidarr URL when adding connections."
                    :error="form.errors.application_url"
                    is-advanced
                >
                    <Input
                        id="application_url"
                        v-model="form.application_url"
                        type="url"
                        :placeholder="applicationUrlPlaceholder"
                        :aria-invalid="Boolean(form.errors.application_url)"
                        data-test="application-url-input"
                    />
                </FormGroup>
            </FieldSet>

            <FieldSet legend="Security">
                <FormGroup
                    label="Authentication Required"
                    for="authentication_required"
                    help-text="When Cidarr asks people to log in"
                    :error="form.errors.authentication_required"
                >
                    <AuthenticationRequiredSelect
                        v-model="form.authentication_required"
                        :options="authenticationRequiredOptions"
                        :invalid="Boolean(form.errors.authentication_required)"
                    />
                </FormGroup>

                <template v-if="usesCredentials">
                    <FormGroup
                        label="Username"
                        for="username"
                        :error="form.errors.username"
                    >
                        <Input
                            id="username"
                            v-model="form.username"
                            required
                            autocomplete="username"
                            :aria-invalid="Boolean(form.errors.username)"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Password"
                        for="password"
                        :help-text="passwordHelpText"
                        :error="form.errors.password"
                    >
                        <PasswordInput
                            id="password"
                            v-model="form.password"
                            :required="username === null"
                            autocomplete="new-password"
                            :passwordrules="passwordRules"
                            :aria-invalid="Boolean(form.errors.password)"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Password Confirmation"
                        for="password_confirmation"
                        :error="form.errors.password_confirmation"
                    >
                        <PasswordInput
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            :required="username === null"
                            autocomplete="new-password"
                            :passwordrules="passwordRules"
                            :aria-invalid="
                                Boolean(form.errors.password_confirmation)
                            "
                        />
                    </FormGroup>
                </template>

                <FormGroup
                    label="API Key"
                    for="api_key"
                    help-text="Used for automatic Sonarr and Radarr webhooks and external API access (via X-Api-Key header or ?apikey=)."
                >
                    <div class="flex gap-2">
                        <Input
                            id="api_key"
                            :model-value="apiKey"
                            readonly
                            class="font-mono"
                            data-test="api-key-input"
                            @focus="selectAll"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            aria-label="Copy API key"
                            :title="copied ? 'Copied' : 'Copy API key'"
                            data-test="copy-api-key"
                            @click="copy(apiKey)"
                        >
                            <FontAwesomeIcon
                                :icon="copied ? faCheck : faCopy"
                            />
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            aria-label="Regenerate API key"
                            title="Regenerate API key"
                            :disabled="regeneratingApiKey"
                            data-test="regenerate-api-key"
                            @click="isRegenerateConfirmOpen = true"
                        >
                            <FontAwesomeIcon
                                :icon="faArrowsRotate"
                                :spin="regeneratingApiKey"
                            />
                        </Button>
                    </div>

                    <Alert
                        v-if="apiKeyJustRegenerated"
                        class="mt-2 border-warning/50 bg-warning/10"
                        data-test="api-key-regenerated-notice"
                    >
                        <FontAwesomeIcon
                            :icon="faCircleExclamation"
                            class="text-warning"
                        />
                        <AlertDescription class="inline">
                            API key regenerated. Update webhooks in your
                            <Link
                                :href="arrIndex('sonarr')"
                                class="text-link underline underline-offset-2 hover:text-link-hover"
                            >
                                Sonarr
                            </Link>
                            and
                            <Link
                                :href="arrIndex('radarr')"
                                class="text-link underline underline-offset-2 hover:text-link-hover"
                            >
                                Radarr
                            </Link>
                            settings.
                        </AlertDescription>
                    </Alert>
                </FormGroup>

                <template v-if="showAdvancedSettings">
                    <FormGroup
                        label="Certificate Validation"
                        for="certificate_validation"
                        help-text="Change how strict HTTPS certificate validation is when connecting to Sonarr and Radarr."
                        :error="form.errors.certificate_validation"
                        is-advanced
                    >
                        <Select v-model="form.certificate_validation">
                            <SelectTrigger
                                id="certificate_validation"
                                :aria-invalid="
                                    Boolean(form.errors.certificate_validation)
                                "
                                data-test="certificate-validation-select"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in certificateValidationOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        label="Trusted Networks"
                        for="trusted_networks"
                        help-text='Reverse proxy IPs allowed to forward client addresses (used by "Disabled for Local Addresses"). Leave blank to trust private and Docker networks by default, enter a comma-separated list of IPs or CIDR ranges, or use * to trust all proxies.'
                        :error="form.errors.trusted_networks"
                        is-advanced
                    >
                        <Input
                            id="trusted_networks"
                            v-model="form.trusted_networks"
                            placeholder="172.17.0.1, 10.0.0.0/8"
                            :aria-invalid="
                                Boolean(form.errors.trusted_networks)
                            "
                            data-test="trusted-networks-input"
                        />
                    </FormGroup>
                </template>
            </FieldSet>

            <FieldSet legend="Proxy">
                <FormGroup
                    label="Use Proxy"
                    for="proxy_enabled"
                    help-text="Route outbound HTTP requests (such as Sonarr, Radarr, and update checks) through a proxy server."
                    :error="form.errors.proxy_enabled"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="proxy_enabled"
                            v-model="form.proxy_enabled"
                            data-test="proxy-enabled-checkbox"
                        />
                    </div>
                </FormGroup>

                <div v-if="form.proxy_enabled">
                    <FormGroup
                        label="Proxy Type"
                        for="proxy_type"
                        :error="form.errors.proxy_type"
                    >
                        <Select v-model="form.proxy_type">
                            <SelectTrigger
                                id="proxy_type"
                                :aria-invalid="Boolean(form.errors.proxy_type)"
                                data-test="proxy-type-select"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in proxyTypeOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormGroup>

                    <FormGroup
                        label="Hostname"
                        for="proxy_hostname"
                        :error="form.errors.proxy_hostname"
                    >
                        <Input
                            id="proxy_hostname"
                            v-model="form.proxy_hostname"
                            required
                            placeholder="127.0.0.1"
                            :aria-invalid="Boolean(form.errors.proxy_hostname)"
                            data-test="proxy-hostname-input"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Port"
                        for="proxy_port"
                        :error="form.errors.proxy_port"
                    >
                        <Input
                            id="proxy_port"
                            v-model.number="form.proxy_port"
                            type="number"
                            min="1"
                            max="65535"
                            required
                            class="w-32"
                            :aria-invalid="Boolean(form.errors.proxy_port)"
                            data-test="proxy-port-input"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Username"
                        for="proxy_username"
                        help-text="You only need to enter a username and password if one is required. Leave them blank otherwise."
                        :error="form.errors.proxy_username"
                    >
                        <Input
                            id="proxy_username"
                            v-model="form.proxy_username"
                            autocomplete="off"
                            :aria-invalid="Boolean(form.errors.proxy_username)"
                            data-test="proxy-username-input"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Password"
                        for="proxy_password"
                        :help-text="proxyPasswordHelpText"
                        :error="form.errors.proxy_password"
                    >
                        <PasswordInput
                            id="proxy_password"
                            v-model="form.proxy_password"
                            autocomplete="new-password"
                            :aria-invalid="Boolean(form.errors.proxy_password)"
                            data-test="proxy-password-input"
                        />
                        <div
                            v-if="
                                hasProxyPassword && form.proxy_password === ''
                            "
                            class="mt-2 flex items-center gap-2"
                        >
                            <Checkbox
                                id="clear_proxy_password"
                                v-model="form.clear_proxy_password"
                                data-test="clear-proxy-password-checkbox"
                            />
                            <label
                                for="clear_proxy_password"
                                class="cursor-pointer text-xs text-muted-foreground select-none"
                            >
                                Clear saved password when saving
                            </label>
                        </div>
                    </FormGroup>

                    <FormGroup
                        label="Ignored Addresses"
                        for="proxy_bypass_filter"
                        help-text="Use ',' as a separator, and '*.' as a wildcard for subdomains."
                        :error="form.errors.proxy_bypass_filter"
                    >
                        <Input
                            id="proxy_bypass_filter"
                            v-model="form.proxy_bypass_filter"
                            placeholder="*.example.com, 10.0.0.0/8"
                            :aria-invalid="
                                Boolean(form.errors.proxy_bypass_filter)
                            "
                            data-test="proxy-bypass-filter-input"
                        />
                    </FormGroup>

                    <FormGroup
                        label="Bypass Proxy for Local Addresses"
                        for="proxy_bypass_local_addresses"
                        :error="form.errors.proxy_bypass_local_addresses"
                    >
                        <div class="pt-1.5">
                            <Checkbox
                                id="proxy_bypass_local_addresses"
                                v-model="form.proxy_bypass_local_addresses"
                                data-test="proxy-bypass-local-checkbox"
                            />
                        </div>
                    </FormGroup>
                </div>
            </FieldSet>

            <FieldSet legend="Logging">
                <FormGroup
                    label="Log Level"
                    for="log_level"
                    help-text="Controls how much detail Cidarr writes to /config/log and container output."
                    :error="form.errors.log_level"
                >
                    <Select v-model="form.log_level">
                        <SelectTrigger
                            id="log_level"
                            :aria-invalid="Boolean(form.errors.log_level)"
                            data-test="log-level-select"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="option in logLevelOptions"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormGroup>

                <FormGroup
                    v-if="showAdvancedSettings"
                    label="Log Retention"
                    for="log_retention_days"
                    help-text="Number of daily log files kept in /config/log before older files are rotated out."
                    :error="form.errors.log_retention_days"
                    is-advanced
                >
                    <div class="flex items-center gap-2">
                        <Input
                            id="log_retention_days"
                            v-model.number="form.log_retention_days"
                            type="number"
                            min="1"
                            max="365"
                            class="w-32"
                            :aria-invalid="
                                Boolean(form.errors.log_retention_days)
                            "
                            data-test="log-retention-days-input"
                        />
                        <span class="text-sm text-muted-foreground">days</span>
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet legend="Backups">
                <FormGroup
                    label="Interval"
                    for="backup_interval_days"
                    help-text="How often Cidarr creates an automatic backup in /config/backups/scheduled."
                    :error="form.errors.backup_interval_days"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            id="backup_interval_days"
                            v-model.number="form.backup_interval_days"
                            type="number"
                            min="1"
                            max="7"
                            class="w-32"
                            :aria-invalid="
                                Boolean(form.errors.backup_interval_days)
                            "
                            data-test="backup-interval-days-input"
                        />
                        <span class="text-sm text-muted-foreground">days</span>
                    </div>
                </FormGroup>

                <FormGroup
                    label="Retention"
                    for="backup_retention_days"
                    help-text="Scheduled backups older than this are deleted automatically. Manual backups are kept until you delete them."
                    :error="form.errors.backup_retention_days"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            id="backup_retention_days"
                            v-model.number="form.backup_retention_days"
                            type="number"
                            min="1"
                            max="90"
                            class="w-32"
                            :aria-invalid="
                                Boolean(form.errors.backup_retention_days)
                            "
                            data-test="backup-retention-days-input"
                        />
                        <span class="text-sm text-muted-foreground">days</span>
                    </div>
                </FormGroup>
            </FieldSet>
        </PageContentBody>

        <ConfirmDialog
            v-model:open="isRegenerateConfirmOpen"
            title="Regenerate API Key"
            description="Generate a new API key? Existing Sonarr and Radarr webhooks and any external integrations will stop working until you update them with the new key."
            confirm-label="Regenerate API Key"
            variant="destructive"
            :loading="regeneratingApiKey"
            @confirm="confirmRegenerateApiKey"
        />

        <PendingChangesModal
            v-model:open="isPendingChangesOpen"
            @stay="stayOnPage"
            @discard="discardAndLeave"
        />
    </form>
</template>
