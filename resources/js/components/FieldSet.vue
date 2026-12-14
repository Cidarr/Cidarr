<script setup lang="ts">
defineProps<{
    legend: string;
}>();
</script>

<template>
    <fieldset class="mb-5 min-w-0">
        <legend
            class="mb-[21px] block w-full border-b border-border text-[21px]"
        >
            {{ legend }}
        </legend>
        <slot />
    </fieldset>
</template>
