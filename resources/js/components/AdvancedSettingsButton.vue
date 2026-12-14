<script setup lang="ts">
import { faCheck, faCircle, faGear } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';

const { showAdvancedSettings, toggleAdvancedSettings } = useAdvancedSettings();
</script>

<template>
    <button
        type="button"
        class="group relative flex max-w-28 min-w-15 shrink-0 flex-col items-center justify-center rounded-[3px] px-1.5 pt-1.5 pb-1 text-center transition-colors hover:bg-black/15 hover:text-white focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none focus-visible:ring-inset dark:hover:bg-white/5 dark:hover:text-brand dark:focus-visible:ring-brand/80"
        :class="
            showAdvancedSettings
                ? 'bg-black/20 text-white shadow-[inset_0_-2px_0_0_var(--brand)] dark:bg-brand/15 dark:text-brand'
                : 'text-toolbar-foreground'
        "
        :title="
            showAdvancedSettings
                ? 'Shown, click to hide'
                : 'Hidden, click to show'
        "
        :aria-pressed="showAdvancedSettings"
        data-test="toggle-advanced-settings"
        @click="toggleAdvancedSettings"
    >
        <span class="relative inline-flex items-center justify-center">
            <FontAwesomeIcon :icon="faGear" class="text-[20px] leading-none" />
            <span
                v-if="showAdvancedSettings"
                class="pointer-events-none absolute -top-1.5 -right-2 inline-flex size-4 items-center justify-center"
            >
                <FontAwesomeIcon
                    :icon="faCircle"
                    class="absolute text-[16px] text-toolbar"
                />
                <FontAwesomeIcon
                    :icon="faCheck"
                    class="relative text-[10px] text-white dark:text-brand"
                />
            </span>
        </span>
        <span class="mt-0.5 flex min-h-[26px] items-center justify-center">
            <span
                class="line-clamp-2 px-0.5 text-[11px] leading-[13px] group-hover:text-white dark:group-hover:text-brand"
                :class="
                    showAdvancedSettings
                        ? 'font-medium text-white dark:text-brand'
                        : 'text-toolbar-foreground'
                "
            >
                {{ showAdvancedSettings ? 'Hide Advanced' : 'Show Advanced' }}
            </span>
        </span>
    </button>
</template>
