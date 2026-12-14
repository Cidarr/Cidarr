<script setup lang="ts">
import type { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import { faSpinner } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';

withDefaults(
    defineProps<{
        label: string;
        icon: IconDefinition;
        type?: 'button' | 'submit';
        isSpinning?: boolean;
        isDisabled?: boolean;
        isActive?: boolean;
    }>(),
    {
        type: 'button',
        isSpinning: false,
        isDisabled: false,
        isActive: false,
    },
);
</script>

<template>
    <button
        :type="type"
        :disabled="isDisabled || isSpinning"
        class="group relative flex max-w-28 min-w-15 shrink-0 flex-col items-center justify-center rounded-[3px] px-1.5 pt-1.5 pb-1 text-center transition-colors focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none focus-visible:ring-inset enabled:hover:bg-black/15 enabled:hover:text-white disabled:opacity-45 data-[state=open]:bg-black/20 data-[state=open]:text-white dark:focus-visible:ring-brand/80 dark:enabled:hover:bg-white/5 dark:enabled:hover:text-brand dark:data-[state=open]:bg-white/10 dark:data-[state=open]:text-brand"
        :class="
            isActive && !isDisabled && !isSpinning
                ? 'bg-black/20 text-white shadow-[inset_0_-2px_0_0_var(--brand)] dark:bg-brand/15 dark:text-brand'
                : ''
        "
    >
        <FontAwesomeIcon
            :icon="isSpinning ? faSpinner : icon"
            :spin="isSpinning"
            class="text-[20px] leading-none"
        />
        <span class="mt-0.5 flex min-h-[26px] items-center justify-center">
            <span
                class="line-clamp-2 px-0.5 text-[11px] leading-[13px] group-enabled:group-hover:text-white group-data-[state=open]:text-white dark:group-enabled:group-hover:text-brand dark:group-data-[state=open]:text-brand"
                :class="
                    isActive && !isDisabled && !isSpinning
                        ? 'font-medium text-white dark:text-brand'
                        : 'text-toolbar-foreground'
                "
            >
                {{ label }}
            </span>
        </span>
    </button>
</template>
