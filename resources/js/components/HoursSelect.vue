<script setup lang="ts">
import { computed } from 'vue';
import TimeSelect from '@/components/TimeSelect.vue';

const props = defineProps<{
    label: string;
    hasError?: boolean;
}>();

const start = defineModel<string>('start', { required: true });
const end = defineModel<string>('end', { required: true });

const hint = computed(() => {
    if (end.value > start.value) {
        return '';
    }

    return end.value === start.value ? '24 hours' : 'next day';
});
</script>

<template>
    <div class="flex items-center gap-2 text-sm text-muted-foreground">
        <TimeSelect
            v-model="start"
            :label="`${props.label} start time`"
            :has-error="hasError"
        />
        to
        <TimeSelect
            v-model="end"
            :label="`${props.label} end time`"
            :has-error="hasError"
        />
        <span class="whitespace-nowrap">{{ hint }}</span>
    </div>
</template>
