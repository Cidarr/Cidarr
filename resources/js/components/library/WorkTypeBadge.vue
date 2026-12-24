<script setup lang="ts">
import type { IconDefinition } from '@fortawesome/fontawesome-svg-core';
import {
    faBoxOpen,
    faTags,
    faVideo,
    faVolumeHigh,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

type WorkTypeKey = 'video' | 'audio' | 'remux' | 'metadata';

type WorkTypeConfig = {
    label: string;
    title: string;
    badgeClass: string;
    icon: IconDefinition;
};

const WORK_TYPE_CONFIG: Record<WorkTypeKey, WorkTypeConfig> = {
    video: {
        label: 'Video re-encode',
        title: 'Re-encodes video to match the profile; slowest',
        badgeClass:
            'border-rose-400/30 bg-rose-500/8 text-rose-700 dark:border-rose-400/25 dark:bg-rose-400/10 dark:text-rose-300/85',
        icon: faVideo,
    },
    audio: {
        label: 'Audio only',
        title: 'Converts or adds compatible audio; copies video without re-encoding',
        badgeClass:
            'border-amber-500/30 bg-amber-500/8 text-amber-700 dark:border-amber-400/25 dark:bg-amber-400/10 dark:text-amber-300/85',
        icon: faVolumeHigh,
    },
    remux: {
        label: 'Remux only',
        title: 'Copies video and audio into the target container without re-encoding (no quality loss)',
        badgeClass:
            'border-sky-500/30 bg-sky-500/8 text-sky-700 dark:border-sky-400/25 dark:bg-sky-400/10 dark:text-sky-300/85',
        icon: faBoxOpen,
    },
    metadata: {
        label: 'Metadata only',
        title: 'Rewrites file structure/tags without re-encoding (no quality loss)',
        badgeClass:
            'border-emerald-500/30 bg-emerald-500/8 text-emerald-700 dark:border-emerald-400/25 dark:bg-emerald-400/10 dark:text-emerald-300/85',
        icon: faTags,
    },
};

const props = withDefaults(
    defineProps<{
        workType: WorkTypeKey | string | null;
        label?: string;
        size?: 'sm' | 'default';
    }>(),
    {
        label: undefined,
        size: 'default',
    },
);

const config = computed<WorkTypeConfig | null>(() => {
    if (!props.workType) {
        return null;
    }

    const key = props.workType.toLowerCase();

    if (key in WORK_TYPE_CONFIG) {
        return WORK_TYPE_CONFIG[key as WorkTypeKey];
    }

    return null;
});

const displayLabel = computed(
    () => props.label ?? config.value?.label ?? props.workType ?? 'Unknown',
);

const displayTitle = computed(() => config.value?.title);

const badgeClasses = computed(() => [
    config.value?.badgeClass ?? 'border-border text-muted-foreground',
    props.size === 'sm' ? 'px-1.5 py-0 text-[11px]' : '',
]);
</script>

<template>
    <Badge
        variant="outline"
        :title="displayTitle"
        :class="badgeClasses"
        data-test="work-type-badge"
    >
        <FontAwesomeIcon
            v-if="config"
            :icon="config.icon"
            class="text-[10px]"
        />
        {{ displayLabel }}
    </Badge>
</template>
