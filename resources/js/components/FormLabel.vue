<script setup lang="ts">
withDefaults(
    defineProps<{
        for?: string;
        hasError?: boolean;
        isAdvanced?: boolean;
        stacked?: boolean;
    }>(),
    {
        stacked: false,
    },
);
</script>

<template>
    <label
        :for="$props.for"
        class="mb-1.5 flex shrink-0 grow-0 justify-start font-bold"
        :class="[
            !stacked &&
                '@[700px]:mr-5 @[700px]:mb-0 @[700px]:min-h-[35px] @[700px]:basis-[250px] @[700px]:justify-end @[700px]:pt-2 @[700px]:text-end',
            {
                'text-danger': hasError,
                'text-warning': !hasError && isAdvanced,
            },
        ]"
    >
        <slot />
    </label>
</template>
