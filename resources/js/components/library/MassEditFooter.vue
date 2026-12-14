<script setup lang="ts">
import { faBookmark as faBookmarkRegular } from '@fortawesome/free-regular-svg-icons';
import {
    faArrowsRotate,
    faBookmark as faBookmarkSolid,
    faPlay,
    faSpinner,
    faXmark,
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
    clear: [];
    done: [];
}>();
</script>

<template>
    <div
        class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-white/10 bg-toolbar px-2.5 py-2 text-toolbar-foreground md:px-5"
        data-test="mass-edit-footer"
    >
        <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
            <Button
                type="button"
                size="sm"
                variant="secondary"
                :disabled="selectedCount === 0 || busyAction !== null"
                data-test="bulk-manage"
                @click="$emit('action', 'manage')"
            >
                <FontAwesomeIcon
                    :icon="
                        busyAction === 'manage' ? faSpinner : faBookmarkSolid
                    "
                    :spin="busyAction === 'manage'"
                    class="mr-1.5 text-xs text-emerald-700 dark:text-brand"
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
                    :icon="
                        busyAction === 'unmanage'
                            ? faSpinner
                            : faBookmarkRegular
                    "
                    :spin="busyAction === 'unmanage'"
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
                <FontAwesomeIcon
                    :icon="busyAction === 'convert' ? faSpinner : faPlay"
                    :spin="busyAction === 'convert'"
                    class="mr-1.5 text-xs"
                />
                Convert Needing Work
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

        <div class="flex items-center gap-2">
            <span class="text-xs text-toolbar-foreground/80 tabular-nums">
                {{ selectedCount }}
                {{ selectedCount === 1 ? singularLabel : pluralLabel }} selected
            </span>
            <Button
                v-if="selectedCount > 0"
                type="button"
                size="sm"
                variant="ghost"
                class="h-8 px-2.5 text-xs text-toolbar-foreground/80 hover:bg-white/10 hover:text-toolbar-foreground"
                :disabled="busyAction !== null"
                data-test="bulk-clear"
                @click="$emit('clear')"
            >
                Clear
            </Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                class="h-8 px-2.5 text-xs text-toolbar-foreground/80 hover:bg-white/10 hover:text-toolbar-foreground"
                :disabled="busyAction !== null"
                data-test="bulk-done"
                @click="$emit('done')"
            >
                <FontAwesomeIcon :icon="faXmark" class="mr-1 text-xs" />
                Done
            </Button>
        </div>
    </div>
</template>
