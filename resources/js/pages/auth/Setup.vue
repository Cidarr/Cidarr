<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthenticationRequiredSelect from '@/components/AuthenticationRequiredSelect.vue';
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/setup';
import type { SelectOption } from '@/types';

defineOptions({
    layout: {
        title: 'Welcome to Cidarr',
    },
});

const props = defineProps<{
    authenticationRequiredOptions: SelectOption[];
    passwordRules: string;
}>();

const authenticationRequired = ref('enabled');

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

const introText = computed(() =>
    authenticationRequired.value === 'external'
        ? 'Authentication will be handled by your reverse proxy. Cidarr will skip its built-in login screen.'
        : "Choose how you'll sign in to Cidarr and set up your administrator account.",
);

const submitLabel = computed(() =>
    authenticationRequired.value === 'external'
        ? 'Continue without Login'
        : 'Create Account',
);
</script>

<template>
    <div>
        <Head title="Setup" />

        <p
            class="mb-5 text-center text-sm text-muted-foreground"
            data-test="setup-intro"
        >
            {{ introText }}
        </p>

        <Form
            v-bind="store.form()"
            :reset-on-error="['password', 'password_confirmation']"
            v-slot="{ errors, processing }"
        >
            <div class="my-5">
                <label
                    for="authentication_required"
                    class="mb-1 block text-sm font-medium"
                >
                    Authentication Required
                </label>
                <AuthenticationRequiredSelect
                    v-model="authenticationRequired"
                    :options="authenticationRequiredOptions"
                    :invalid="Boolean(errors.authentication_required)"
                />
                <FormInputHelpText
                    v-if="errors.authentication_required"
                    variant="error"
                >
                    {{ errors.authentication_required }}
                </FormInputHelpText>
            </div>

            <template v-if="authenticationRequired !== 'external'">
                <div class="my-5">
                    <label
                        for="username"
                        class="mb-1 block text-sm font-medium"
                    >
                        Username
                    </label>
                    <Input
                        id="username"
                        type="text"
                        name="username"
                        required
                        v-focus
                        autocomplete="username"
                        placeholder="Username"
                        :aria-invalid="Boolean(errors.username)"
                    />
                    <FormInputHelpText v-if="errors.username" variant="error">
                        {{ errors.username }}
                    </FormInputHelpText>
                </div>

                <div class="my-5">
                    <label
                        for="password"
                        class="mb-1 block text-sm font-medium"
                    >
                        Password
                    </label>
                    <PasswordInput
                        id="password"
                        name="password"
                        required
                        autocomplete="new-password"
                        placeholder="Password"
                        :passwordrules="passwordRules"
                        :aria-invalid="Boolean(errors.password)"
                    />
                    <FormInputHelpText v-if="passwordRequirements">
                        {{ passwordRequirements }}
                    </FormInputHelpText>
                    <FormInputHelpText v-if="errors.password" variant="error">
                        {{ errors.password }}
                    </FormInputHelpText>
                </div>

                <div class="my-5">
                    <label
                        for="password_confirmation"
                        class="mb-1 block text-sm font-medium"
                    >
                        Confirm Password
                    </label>
                    <PasswordInput
                        id="password_confirmation"
                        name="password_confirmation"
                        required
                        autocomplete="new-password"
                        placeholder="Confirm Password"
                        :passwordrules="passwordRules"
                        :aria-invalid="Boolean(errors.password_confirmation)"
                    />
                    <FormInputHelpText
                        v-if="errors.password_confirmation"
                        variant="error"
                    >
                        {{ errors.password_confirmation }}
                    </FormInputHelpText>
                </div>
            </template>

            <Button
                type="submit"
                class="mt-5 w-full py-2.5 text-[13px]"
                :disabled="processing"
                data-test="setup-button"
            >
                <Spinner v-if="processing" />
                {{ submitLabel }}
            </Button>
        </Form>
    </div>
</template>
