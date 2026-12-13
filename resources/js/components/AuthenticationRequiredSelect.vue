<script setup lang="ts">
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { SelectOption } from '@/types';

defineProps<{
    options: SelectOption[];
    invalid?: boolean;
}>();

const value = defineModel<string>({ required: true });
</script>

<template>
    <Select v-model="value" name="authentication_required">
        <SelectTrigger id="authentication_required" :aria-invalid="invalid">
            <SelectValue />
        </SelectTrigger>
        <SelectContent>
            <SelectItem
                v-for="option in options"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </SelectItem>
        </SelectContent>
    </Select>
    <FormInputHelpText
        v-if="value === 'disabled_for_local_addresses'"
        variant="warning"
        data-test="local-addresses-notice"
    >
        Devices on your own network (such as 192.168.x.x or 10.x.x.x) get in
        without logging in. Everyone else still has to log in, including anyone
        coming through a reverse proxy, so a username and password are still
        needed.
    </FormInputHelpText>
    <FormInputHelpText
        v-else-if="value === 'external'"
        variant="error"
        data-test="external-authentication-warning"
    >
        Cidarr will not ask anyone to log in. Only use this when a reverse proxy
        in front of Cidarr handles authentication, and make sure Cidarr can't be
        reached any other way.
    </FormInputHelpText>
</template>
