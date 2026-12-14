<script setup lang="ts">
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import FormLabel from '@/components/FormLabel.vue';

withDefaults(
    defineProps<{
        label: string;
        for?: string;
        helpText?: string;
        error?: string;
        isAdvanced?: boolean;
        size?: 'extraSmall' | 'small' | 'medium' | 'large';
        stacked?: boolean;
    }>(),
    {
        size: 'small',
        stacked: false,
    },
);
</script>

<template>
    <div class="@container mb-5">
        <div
            class="flex flex-col"
            :class="[
                !stacked && '@[700px]:flex-row',
                {
                    'max-w-[550px]': size === 'extraSmall',
                    'max-w-[650px]': size === 'small',
                    'max-w-[800px]': size === 'medium',
                    'max-w-[1200px]': size === 'large',
                },
            ]"
        >
            <FormLabel
                :for="$props.for"
                :has-error="Boolean(error)"
                :is-advanced="isAdvanced"
                :stacked="stacked"
            >
                {{ label }}
            </FormLabel>

            <div class="min-w-0 flex-1">
                <slot />
                <FormInputHelpText v-if="helpText">{{
                    helpText
                }}</FormInputHelpText>
                <FormInputHelpText v-if="error" variant="error">
                    {{ error }}
                </FormInputHelpText>
            </div>
        </div>
    </div>
</template>
