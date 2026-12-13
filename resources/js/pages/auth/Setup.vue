<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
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

defineProps<{
    authenticationRequiredOptions: SelectOption[];
    passwordRules: string;
}>();

const authenticationRequired = ref('enabled');
</script>

<template>
    <Head title="Setup" />

    <Form
        v-bind="store.form()"
        :reset-on-error="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
    >
        <div class="my-5">
            <label for="authentication_required" class="mb-1 block">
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
                <Input
                    id="username"
                    type="text"
                    name="username"
                    required
                    v-focus
                    autocomplete="username"
                    placeholder="Username"
                    aria-label="Username"
                    :aria-invalid="Boolean(errors.username)"
                />
                <FormInputHelpText v-if="errors.username" variant="error">
                    {{ errors.username }}
                </FormInputHelpText>
            </div>

            <div class="my-5">
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    autocomplete="new-password"
                    placeholder="Password"
                    aria-label="Password"
                    :passwordrules="passwordRules"
                    :aria-invalid="Boolean(errors.password)"
                />
                <FormInputHelpText v-if="errors.password" variant="error">
                    {{ errors.password }}
                </FormInputHelpText>
            </div>

            <div class="my-5">
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    required
                    autocomplete="new-password"
                    placeholder="Password Confirmation"
                    aria-label="Password Confirmation"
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
            Save
        </Button>
    </Form>
</template>
