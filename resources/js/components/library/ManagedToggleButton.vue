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
    }>(),
    {
        loading: false,
        disabled: false,
        size: 'sm',
        tooltip: undefined,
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

    if (!props.managed) {
        return 'Unmanaged — Cidarr leaves this title alone on new imports and hides it from Needs work. Click to manage.';
    }

    if (page.props.requireApproval) {
        return 'Managed — Cidarr includes this on Needs work and waits for your approval on new imports. Click to leave it alone.';
    }

    return 'Managed — Cidarr converts new imports automatically and includes this on Needs work. Click to leave it alone.';
});
</script>

<template>
    <button
        type="button"
        :disabled="loading || disabled"
        :title="resolvedTooltip"
        :aria-label="managed ? 'Unmanage' : 'Manage'"
        class="inline-flex items-center justify-center rounded transition-colors enabled:hover:text-brand disabled:cursor-not-allowed disabled:opacity-40"
        :class="[
            managed && !disabled ? 'text-brand' : 'text-muted-foreground',
            size === 'md' ? 'h-8 w-8 text-base' : 'h-6 w-6 text-sm',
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
