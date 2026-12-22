<script setup lang="ts">
import { faPlus, faXmark } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';

export type LanguageOption = {
    code: string;
    label: string;
};

const props = withDefaults(
    defineProps<{
        id?: string;
        options: LanguageOption[];
        placeholder?: string;
    }>(),
    {
        id: undefined,
        placeholder: 'Search languages (e.g. English, Dutch, Japanese)',
    },
);

const modelValue = defineModel<string[]>({ required: true });

const inputValue = ref('');
const isFocused = ref(false);
const inputRef = ref<HTMLInputElement | null>(null);

const labelByCode = computed(() => {
    const map: Record<string, string> = {};

    for (const option of props.options) {
        map[option.code] = option.label;
    }

    return map;
});

const query = computed(() => inputValue.value.trim().toLowerCase());

const filteredOptions = computed(() => {
    const needle = query.value;

    return props.options
        .filter((option) => {
            if (modelValue.value.includes(option.code)) {
                return false;
            }

            if (needle === '') {
                return true;
            }

            return (
                option.label.toLowerCase().includes(needle) ||
                option.code.toLowerCase().includes(needle)
            );
        })
        .slice(0, 12);
});

const canAddCustomCode = computed(() => {
    const candidate = query.value;

    return (
        /^[a-z]{2,3}$/.test(candidate) &&
        !modelValue.value.includes(candidate) &&
        !props.options.some((option) => option.code === candidate)
    );
});

const showDropdown = computed(
    () =>
        isFocused.value &&
        (filteredOptions.value.length > 0 || canAddCustomCode.value),
);

function displayLabel(code: string): string {
    return labelByCode.value[code] ?? code.toUpperCase();
}

function addCode(code: string): void {
    const normalized = code.trim().toLowerCase();

    if (normalized === '' || modelValue.value.includes(normalized)) {
        inputValue.value = '';

        return;
    }

    modelValue.value = [...modelValue.value, normalized];
    inputValue.value = '';
}

function removeCode(code: string): void {
    modelValue.value = modelValue.value.filter((item) => item !== code);
    inputRef.value?.focus();
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' || event.key === ',') {
        if (filteredOptions.value.length > 0 && query.value !== '') {
            event.preventDefault();
            addCode(filteredOptions.value[0].code);

            return;
        }

        if (canAddCustomCode.value) {
            event.preventDefault();
            addCode(query.value);
        }

        return;
    }

    if (
        event.key === 'Backspace' &&
        inputValue.value === '' &&
        modelValue.value.length > 0
    ) {
        modelValue.value = modelValue.value.slice(0, -1);
    }
}
</script>

<template>
    <div class="relative">
        <div
            class="flex min-h-9 w-full flex-wrap items-center gap-1.5 rounded-md border border-input bg-transparent px-2.5 py-1.5 text-sm shadow-xs transition-[color,box-shadow] focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50 dark:bg-input/30"
            @click="inputRef?.focus()"
        >
            <Badge
                v-for="code in modelValue"
                :key="code"
                variant="secondary"
                class="gap-1 pr-1"
                :data-test="`language-chip-${code}`"
            >
                <span>{{ displayLabel(code) }}</span>
                <button
                    type="button"
                    class="rounded-sm p-0.5 text-muted-foreground hover:text-foreground focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="`Remove ${displayLabel(code)}`"
                    @click.stop="removeCode(code)"
                >
                    <FontAwesomeIcon :icon="faXmark" class="size-2.5" />
                </button>
            </Badge>

            <input
                :id="id"
                ref="inputRef"
                v-model="inputValue"
                type="text"
                class="min-w-[160px] flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                :placeholder="
                    modelValue.length === 0 ? placeholder : 'Add language'
                "
                autocomplete="off"
                data-test="language-input"
                @focus="isFocused = true"
                @blur="isFocused = false"
                @keydown="handleKeydown"
            />
        </div>

        <div
            v-if="showDropdown"
            class="absolute z-50 mt-1 max-h-52 w-full overflow-y-auto rounded-md border border-border bg-popover p-1 text-popover-foreground shadow-md"
            data-test="language-suggestions"
        >
            <button
                v-for="option in filteredOptions"
                :key="option.code"
                type="button"
                class="flex w-full items-center justify-between rounded-sm px-2 py-1.5 text-left text-sm hover:bg-accent hover:text-accent-foreground"
                @mousedown.prevent="addCode(option.code)"
            >
                <span>{{ option.label }}</span>
                <span class="font-mono text-xs text-muted-foreground">
                    {{ option.code }}
                </span>
            </button>

            <button
                v-if="canAddCustomCode"
                type="button"
                class="flex w-full items-center gap-1.5 rounded-sm px-2 py-1.5 text-left text-sm text-link hover:bg-accent"
                @mousedown.prevent="addCode(query)"
            >
                <FontAwesomeIcon :icon="faPlus" class="size-3" />
                <span>Add code “{{ query }}”</span>
            </button>
        </div>
    </div>
</template>
