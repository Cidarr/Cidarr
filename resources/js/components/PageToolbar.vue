<script setup lang="ts">
import { faEllipsisVertical } from '@fortawesome/free-solid-svg-icons';
import { computed, useSlots } from 'vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

const props = withDefaults(
    defineProps<{
        overflowLabel?: string;
        overflowBreakpoint?: 'always' | 'sm' | 'md' | 'lg' | 'xl';
    }>(),
    {
        overflowLabel: 'More',
        overflowBreakpoint: 'md',
    },
);

const slots = useSlots();

const overflowVisibilityClass = computed(() => {
    switch (props.overflowBreakpoint) {
        case 'always':
            return 'flex items-stretch';
        case 'sm':
            return 'flex items-stretch sm:hidden';
        case 'lg':
            return 'flex items-stretch lg:hidden';
        case 'xl':
            return 'flex items-stretch xl:hidden';
        case 'md':
        default:
            return 'flex items-stretch md:hidden';
    }
});
</script>

<template>
    <div
        class="@container flex h-15 min-w-0 shrink-0 [scrollbar-width:none] items-stretch justify-between gap-2 overflow-x-auto overscroll-x-contain bg-toolbar px-2.5 text-toolbar-foreground md:px-5 [&::-webkit-scrollbar]:hidden"
    >
        <div class="flex min-w-0 shrink-0 items-stretch justify-start">
            <slot />
        </div>
        <div
            v-if="slots.right || slots.overflow"
            class="ml-auto flex min-w-0 shrink-0 items-stretch justify-end"
        >
            <slot name="right" />
            <div v-if="slots.overflow" :class="overflowVisibilityClass">
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <PageToolbarButton
                            :label="overflowLabel"
                            :icon="faEllipsisVertical"
                            data-test="toolbar-overflow-menu"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-44">
                        <slot name="overflow" />
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>
    </div>
</template>
