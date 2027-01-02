<script setup lang="ts">
import {
    faCircleCheck,
    faCircleExclamation,
    faClock,
    faSpinner,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Link } from '@inertiajs/vue3';
import { Badge } from '@/components/ui/badge';

withDefaults(
    defineProps<{
        status: string;
        activeConversionStatus?: string | null;
        failedCheckCount?: number;
        href?: string;
        tooltip?: string;
    }>(),
    {
        activeConversionStatus: null,
        failedCheckCount: 0,
        href: undefined,
        tooltip: undefined,
    },
);
</script>

<template>
    <component
        :is="href ? Link : 'span'"
        :href="href"
        :title="tooltip"
        class="inline-flex items-center gap-1.5"
        :class="href ? 'transition-opacity hover:opacity-80' : ''"
    >
        <Badge
            v-if="activeConversionStatus"
            variant="outline"
            class="border-info/50 text-info"
        >
            <FontAwesomeIcon :icon="faSpinner" spin class="mr-1 text-[10px]" />
            {{
                activeConversionStatus === 'queued'
                    ? 'Queued'
                    : activeConversionStatus === 'converting'
                      ? 'Converting'
                      : activeConversionStatus === 'verifying'
                        ? 'Verifying'
                        : 'Replacing'
            }}
        </Badge>

        <Badge
            v-else-if="status === 'matches_profile'"
            variant="outline"
            class="border-success/50 text-success"
        >
            <FontAwesomeIcon :icon="faCircleCheck" class="mr-1 text-[10px]" />
            Matches Profile
        </Badge>

        <Badge
            v-else-if="status === 'needs_work'"
            variant="outline"
            class="border-warning/60 text-warning"
        >
            <FontAwesomeIcon
                :icon="faTriangleExclamation"
                class="mr-1 text-[10px]"
            />
            Needs Work{{ failedCheckCount > 0 ? ` (${failedCheckCount})` : '' }}
        </Badge>

        <Badge
            v-else-if="status === 'pending'"
            variant="outline"
            class="border-info/50 text-info"
        >
            <FontAwesomeIcon :icon="faClock" class="mr-1 text-[10px]" />
            Pending
        </Badge>

        <Badge
            v-else-if="status === 'missing'"
            variant="outline"
            class="border-destructive/50 text-destructive"
        >
            <FontAwesomeIcon
                :icon="faCircleExclamation"
                class="mr-1 text-[10px]"
            />
            Missing
        </Badge>

        <Badge
            v-else-if="status === 'error'"
            variant="outline"
            class="border-destructive/50 text-destructive"
        >
            <FontAwesomeIcon
                :icon="faCircleExclamation"
                class="mr-1 text-[10px]"
            />
            Error
        </Badge>

        <Badge
            v-else
            variant="outline"
            class="border-border text-muted-foreground"
        >
            No file
        </Badge>
    </component>
</template>
