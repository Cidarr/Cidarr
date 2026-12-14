<script setup lang="ts">
import { faBookmark as faBookmarkRegular } from '@fortawesome/free-regular-svg-icons';
import {
    faBookmark as faBookmarkSolid,
    faSpinner,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        managed: boolean;
        loading?: boolean;
        disabled?: boolean;
        size?: 'sm' | 'md';
        tooltip?: string;
        entityLabel?: string;
        parentUnmanaged?: boolean;
        onDark?: boolean;
    }>(),
    {
        loading: false,
        disabled: false,
        size: 'sm',
        tooltip: undefined,
        entityLabel: 'title',
        parentUnmanaged: false,
        onDark: false,
    },
);

defineEmits<{
    toggle: [];
}>();

const page = usePage<{ requireApproval?: boolean }>();

const resolvedTooltip = computed(() => {
    if (props.tooltip) {
        return props.tooltip;
    }

    if (props.parentUnmanaged) {
        const target = props.entityLabel === 'season' ? 'seasons' : 'episodes';

        return `Series is unmanaged — manage the series first to control ${target}.`;
    }

    if (!props.managed) {
        return `Unmanaged — Cidarr leaves this ${props.entityLabel} alone on new imports and hides it from Needs Work. Cidarr-only (does not change Monitored status in Sonarr or Radarr). Click to manage.`;
    }

    if (page.props.requireApproval) {
        return `Managed — Cidarr includes this ${props.entityLabel} on Needs Work and waits for your approval on new imports. Cidarr-only (does not change Monitored status in Sonarr or Radarr). Click to leave it alone.`;
    }

    return `Managed — Cidarr converts new imports automatically and includes this ${props.entityLabel} on Needs Work. Cidarr-only (does not change Monitored status in Sonarr or Radarr). Click to leave it alone.`;
});
</script>

<template>
    <button
        type="button"
        :disabled="loading || disabled"
        :title="resolvedTooltip"
        :aria-label="managed ? 'Unmanage' : 'Manage'"
        class="inline-flex items-center justify-center rounded transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-40"
        :class="[
            managed && !disabled
                ? onDark
                    ? 'text-brand enabled:hover:text-brand/80'
                    : 'text-emerald-700 enabled:hover:text-emerald-800 dark:text-brand dark:enabled:hover:text-brand/80'
                : onDark
                  ? 'text-white/80 enabled:hover:text-white'
                  : 'text-muted-foreground enabled:hover:text-emerald-700 dark:enabled:hover:text-brand',
            size === 'md' ? 'size-9 text-base' : 'size-8 text-sm',
        ]"
        @click.stop="$emit('toggle')"
    >
        <FontAwesomeIcon
            :icon="
                loading
                    ? faSpinner
                    : managed
                      ? faBookmarkSolid
                      : faBookmarkRegular
            "
            :spin="loading"
        />
    </button>
</template>
