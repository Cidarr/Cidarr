<script setup lang="ts">
import { faBookmark as faBookmarkRegular } from '@fortawesome/free-regular-svg-icons';
import {
    faArrowsRotate,
    faBookmark as faBookmarkSolid,
    faPlay,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Button } from '@/components/ui/button';

export type BulkAction = 'manage' | 'unmanage' | 'convert' | 'analyse';

defineProps<{
    selectedCount: number;
    singularLabel: string;
    pluralLabel: string;
    busyAction: BulkAction | null;
}>();

defineEmits<{
    action: [action: BulkAction];
}>();
</script>

<template>
    <div
        class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-t border-white/10 bg-toolbar px-5 py-2.5 text-toolbar-foreground"
        data-test="mass-edit-footer"
    >
        <div class="flex flex-wrap items-center gap-2">
            <Button
                type="button"
                size="sm"
                variant="secondary"
                :disabled="selectedCount === 0 || busyAction !== null"
                data-test="bulk-manage"
                @click="$emit('action', 'manage')"
            >
                <FontAwesomeIcon
                    :icon="faBookmarkSolid"
                    class="mr-1.5 text-xs text-brand"
                />
                Manage
            </Button>

            <Button
                type="button"
                size="sm"
                variant="secondary"
                :disabled="selectedCount === 0 || busyAction !== null"
                data-test="bulk-unmanage"
                @click="$emit('action', 'unmanage')"
            >
                <FontAwesomeIcon
                    :icon="faBookmarkRegular"
                    class="mr-1.5 text-xs"
                />
                Unmanage
            </Button>

            <Button
                type="button"
                size="sm"
                :disabled="selectedCount === 0 || busyAction !== null"
                data-test="bulk-convert"
                @click="$emit('action', 'convert')"
            >
                <FontAwesomeIcon :icon="faPlay" class="mr-1.5 text-xs" />
                Convert Needs Work
            </Button>

            <Button
                type="button"
                size="sm"
                variant="secondary"
                :disabled="selectedCount === 0 || busyAction !== null"
                data-test="bulk-analyse"
                @click="$emit('action', 'analyse')"
            >
                <FontAwesomeIcon
                    :icon="faArrowsRotate"
                    :spin="busyAction === 'analyse'"
                    class="mr-1.5 text-xs"
                />
                Re-analyse
            </Button>
        </div>

        <div class="text-xs text-toolbar-foreground/80 tabular-nums">
            {{ selectedCount }}
            {{ selectedCount === 1 ? singularLabel : pluralLabel }} selected
        </div>
    </div>
</template>
