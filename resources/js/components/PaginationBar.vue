<script setup lang="ts">
import {
    faAngleLeft,
    faAngleRight,
    faAnglesLeft,
    faAnglesRight,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

const props = withDefaults(
    defineProps<{
        currentPage: number;
        lastPage: number;
        total: number;
        from?: number | null;
        to?: number | null;
        itemLabel?: string;
    }>(),
    {
        from: null,
        to: null,
        itemLabel: 'items',
    },
);

const emit = defineEmits<{
    page: [page: number];
}>();

const isFirstPage = computed(() => props.currentPage <= 1);
const isLastPage = computed(() => props.currentPage >= props.lastPage);

const summaryText = computed(() => {
    if (props.from !== null && props.to !== null) {
        return `Showing ${props.from}–${props.to} of ${props.total} ${props.itemLabel}`;
    }

    return `${props.total} total`;
});

function goTo(targetPage: number): void {
    const clamped = Math.max(1, Math.min(props.lastPage, targetPage));

    if (clamped !== props.currentPage) {
        emit('page', clamped);
    }
}
</script>

<template>
    <nav
        v-if="lastPage > 1"
        aria-label="Pagination"
        class="flex flex-col items-center justify-between gap-2 text-xs text-muted-foreground sm:flex-row"
        data-test="pagination-bar"
    >
        <span class="tabular-nums">{{ summaryText }}</span>

        <div class="flex items-center gap-1.5">
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                :disabled="isFirstPage"
                aria-label="First page"
                title="First page"
                data-test="pagination-first"
                @click="goTo(1)"
            >
                <FontAwesomeIcon :icon="faAnglesLeft" class="size-3.5" />
            </Button>
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                :disabled="isFirstPage"
                aria-label="Previous page"
                title="Previous page"
                data-test="pagination-prev"
                @click="goTo(currentPage - 1)"
            >
                <FontAwesomeIcon :icon="faAngleLeft" class="size-3.5" />
            </Button>

            <span class="px-2 font-medium text-foreground tabular-nums">
                Page {{ currentPage }} of {{ lastPage }}
            </span>

            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                :disabled="isLastPage"
                aria-label="Next page"
                title="Next page"
                data-test="pagination-next"
                @click="goTo(currentPage + 1)"
            >
                <FontAwesomeIcon :icon="faAngleRight" class="size-3.5" />
            </Button>
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                :disabled="isLastPage"
                aria-label="Last page"
                title="Last page"
                data-test="pagination-last"
                @click="goTo(lastPage)"
            >
                <FontAwesomeIcon :icon="faAnglesRight" class="size-3.5" />
            </Button>
        </div>
    </nav>
</template>
