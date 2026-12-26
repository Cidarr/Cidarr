<script setup lang="ts">
import { computed } from 'vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useDateFormat } from '@/composables/useDateFormat';

const MINUTES_PER_DAY = 1440;
const STEP_MINUTES = 30;

defineProps<{
    label: string;
    hasError?: boolean;
}>();

const time = defineModel<string>({ required: true });

const { formatTimeOfDay } = useDateFormat();

const times = computed(() => {
    const steps = Array.from(
        { length: MINUTES_PER_DAY / STEP_MINUTES },
        (_, index) => {
            const minutes = index * STEP_MINUTES;
            const hour = String(Math.floor(minutes / 60)).padStart(2, '0');

            return `${hour}:${String(minutes % 60).padStart(2, '0')}`;
        },
    );

    return [...new Set([...steps, time.value])].filter(Boolean).sort();
});
</script>

<template>
    <Select v-model="time">
        <SelectTrigger
            class="w-28 px-3 tabular-nums"
            :aria-label="label"
            :aria-invalid="hasError"
        >
            <SelectValue>{{ formatTimeOfDay(time) }}</SelectValue>
        </SelectTrigger>
        <SelectContent class="max-h-72">
            <SelectItem v-for="option in times" :key="option" :value="option">
                {{ formatTimeOfDay(option) }}
            </SelectItem>
        </SelectContent>
    </Select>
</template>
