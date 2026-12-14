<script setup lang="ts">
withDefaults(
    defineProps<{
        variant?: 'help' | 'warning' | 'error';
    }>(),
    {
        variant: 'help',
    },
);
</script>

<template>
    <p
        :role="variant === 'error' ? 'alert' : undefined"
        class="mt-[5px] leading-5"
        :class="{
            'text-muted-foreground': variant === 'help',
            'text-warning': variant === 'warning',
            'text-danger': variant === 'error',
        }"
    >
        <slot />
    </p>
</template>
