<script setup lang="ts">
import type { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed, useSlots } from 'vue';

const props = withDefaults(
    defineProps<{
        icon?: IconDefinition;
        title: string;
        description?: string;
        variant?: 'default' | 'success' | 'info' | 'warning';
    }>(),
    {
        icon: undefined,
        description: undefined,
        variant: 'default',
    },
);

const slots = useSlots();

const iconWrapperClass = computed(() => {
    switch (props.variant) {
        case 'success':
            return 'bg-success/10 text-success';
        case 'info':
            return 'bg-info/10 text-info';
        case 'warning':
            return 'bg-warning/15 text-warning';
        default:
            return 'bg-muted text-muted-foreground';
    }
});
</script>

<template>
    <div
        class="flex flex-col items-center justify-center rounded-[4px] bg-card px-6 py-12 text-center shadow-[0_0_10px_1px_rgba(0,0,0,0.1)]"
        data-test="empty-state"
    >
        <div
            v-if="icon"
            class="mb-4 flex size-12 items-center justify-center rounded-full"
            :class="iconWrapperClass"
        >
            <FontAwesomeIcon :icon="icon" class="text-xl" />
        </div>

        <h2 class="text-lg font-medium text-foreground">{{ title }}</h2>

        <p
            v-if="description"
            class="mt-1.5 max-w-md text-sm text-muted-foreground"
        >
            {{ description }}
        </p>

        <div
            v-if="slots.actions"
            class="mt-5 flex flex-wrap items-center justify-center gap-2"
        >
            <slot name="actions" />
        </div>
    </div>
</template>
