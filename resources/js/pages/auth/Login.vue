<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/login';

defineOptions({
    layout: {
        title: 'Sign in to continue',
    },
});
</script>

<template>
    <div>
        <Head title="Login" />

        <Form
            v-bind="store.form()"
            :reset-on-success="['password']"
            v-slot="{ errors, processing }"
        >
            <div class="my-5">
                <label for="username" class="mb-1 block text-sm font-medium">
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
            </div>

            <div class="my-5">
                <label for="password" class="mb-1 block text-sm font-medium">
                    Password
                </label>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Password"
                    :aria-invalid="Boolean(errors.username || errors.password)"
                />
            </div>

            <label
                for="remember"
                class="flex items-center gap-2 leading-[25px]"
            >
                <Checkbox id="remember" name="remember" />
                Remember Me
            </label>

            <Button
                type="submit"
                class="mt-5 w-full py-2.5 text-[13px]"
                :disabled="processing"
                data-test="login-button"
            >
                <Spinner v-if="processing" />
                Login
            </Button>

            <p
                v-if="errors.username || errors.password"
                role="alert"
                class="mt-5 text-danger"
                data-test="login-failed"
            >
                {{ errors.username ?? errors.password }}
            </p>
        </Form>
    </div>
</template>
