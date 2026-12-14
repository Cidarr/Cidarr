<script lang="ts" setup>
import type { ToasterProps } from 'vue-sonner';
import {
    faCircleCheck,
    faCircleInfo,
    faCircleXmark,
    faSpinner,
    faTriangleExclamation,
    faXmark,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { reactiveOmit } from '@vueuse/core';
import { computed } from 'vue';
import { Toaster as Sonner } from 'vue-sonner';
import { cn } from '@/lib/utils';

import 'vue-sonner/style.css';

const props = withDefaults(defineProps<ToasterProps>(), {
    theme: 'system',
    closeButton: true,
});

const delegatedProps = reactiveOmit(props, 'class', 'style', 'toastOptions');

const mergedStyle = computed(() => ({
    '--normal-bg': 'var(--popover)',
    '--normal-text': 'var(--popover-foreground)',
    '--normal-border': 'var(--border)',
    '--border-radius': 'var(--radius)',
    ...props.style,
}));

const mergedToastOptions = computed(() => ({
    ...props.toastOptions,
    classes: {
        ...props.toastOptions?.classes,
        toast: cn('group toast shadow-md!', props.toastOptions?.classes?.toast),
        description: cn(
            'text-muted-foreground!',
            props.toastOptions?.classes?.description,
        ),
        closeButton: cn(
            'border-border! bg-popover! text-muted-foreground! hover:bg-accent! hover:text-foreground! focus-visible:ring-2! focus-visible:ring-ring!',
            props.toastOptions?.classes?.closeButton,
        ),
        success: cn(
            'border-l-[3px]! border-l-success! border-success/40!',
            props.toastOptions?.classes?.success,
        ),
        info: cn(
            'border-l-[3px]! border-l-info! border-info/40!',
            props.toastOptions?.classes?.info,
        ),
        warning: cn(
            'border-l-[3px]! border-l-warning! border-warning/40!',
            props.toastOptions?.classes?.warning,
        ),
        error: cn(
            'border-l-[3px]! border-l-danger! border-danger/40!',
            props.toastOptions?.classes?.error,
        ),
    },
}));
</script>

<template>
    <Sonner
        :class="cn('toaster group', props.class)"
        :style="mergedStyle"
        :toast-options="mergedToastOptions"
        v-bind="delegatedProps"
    >
        <template #success-icon>
            <FontAwesomeIcon
                :icon="faCircleCheck"
                class="size-4 text-success"
            />
        </template>
        <template #info-icon>
            <FontAwesomeIcon :icon="faCircleInfo" class="size-4 text-info" />
        </template>
        <template #warning-icon>
            <FontAwesomeIcon
                :icon="faTriangleExclamation"
                class="size-4 text-warning"
            />
        </template>
        <template #error-icon>
            <FontAwesomeIcon
                :icon="faCircleXmark"
                class="size-4 text-danger"
            />
        </template>
        <template #loading-icon>
            <div>
                <FontAwesomeIcon
                    :icon="faSpinner"
                    class="size-4 animate-spin text-muted-foreground"
                />
            </div>
        </template>
        <template #close-icon>
            <FontAwesomeIcon :icon="faXmark" class="size-3" />
        </template>
    </Sonner>
</template>
