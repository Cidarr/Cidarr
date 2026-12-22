<script setup lang="ts">
import { faPlus, faXmark } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';

const props = withDefaults(
    defineProps<{
        id?: string;
        suggestions?: string[];
        usedByOtherProfile?: Record<string, string>;
        placeholder?: string;
    }>(),
    {
        id: undefined,
        suggestions: () => [],
        usedByOtherProfile: () => ({}),
        placeholder: 'Type a tag and press Enter',
    },
);

const modelValue = defineModel<string[]>({ required: true });

const inputValue = ref('');
const isFocused = ref(false);
const inputRef = ref<HTMLInputElement | null>(null);

const normalizedInput = computed(() =>
    inputValue.value.trim().toLowerCase().replace(/,+$/, ''),
);

const filteredSuggestions = computed(() => {
    const query = normalizedInput.value;

    return props.suggestions.filter((tag) => {
        if (modelValue.value.includes(tag)) {
            return false;
        }

        return query === '' || tag.includes(query);
    });
});

const canCreateInput = computed(() => {
    const candidate = normalizedInput.value;

    return (
        candidate !== '' &&
        !modelValue.value.includes(candidate) &&
        !props.suggestions.includes(candidate)
    );
});

const showDropdown = computed(
    () =>
        isFocused.value &&
        (filteredSuggestions.value.length > 0 || canCreateInput.value),
);

function addTag(raw: string): void {
    const tag = raw.trim().toLowerCase();

    if (tag === '' || modelValue.value.includes(tag)) {
        inputValue.value = '';

        return;
    }

    modelValue.value = [...modelValue.value, tag];
    inputValue.value = '';
}

function removeTag(tag: string): void {
    modelValue.value = modelValue.value.filter((item) => item !== tag);
    inputRef.value?.focus();
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' || event.key === ',' || event.key === 'Tab') {
        if (normalizedInput.value !== '') {
            event.preventDefault();
            addTag(normalizedInput.value);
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

function handleBlur(): void {
    if (normalizedInput.value !== '') {
        addTag(normalizedInput.value);
    }

    isFocused.value = false;
}
</script>

<template>
    <div class="relative">
        <div
            class="flex min-h-9 w-full flex-wrap items-center gap-1.5 rounded-md border border-input bg-transparent px-2.5 py-1.5 text-sm shadow-xs transition-[color,box-shadow] focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50 dark:bg-input/30"
            @click="inputRef?.focus()"
        >
            <Badge
                v-for="tag in modelValue"
                :key="tag"
                variant="secondary"
                class="gap-1 pr-1"
                :data-test="`tag-chip-${tag}`"
            >
                <span>#{{ tag }}</span>
                <button
                    type="button"
                    class="rounded-sm p-0.5 text-muted-foreground hover:text-foreground focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-label="`Remove tag ${tag}`"
                    @click.stop="removeTag(tag)"
                >
                    <FontAwesomeIcon :icon="faXmark" class="size-2.5" />
                </button>
            </Badge>

            <input
                :id="id"
                ref="inputRef"
                v-model="inputValue"
                type="text"
                class="min-w-[140px] flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                :placeholder="modelValue.length === 0 ? placeholder : 'Add tag'"
                autocomplete="off"
                data-test="tag-input"
                @focus="isFocused = true"
                @blur="handleBlur"
                @keydown="handleKeydown"
            />
        </div>

        <div
            v-if="showDropdown"
            class="absolute z-50 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-border bg-popover p-1 text-popover-foreground shadow-md"
            data-test="tag-suggestions"
        >
            <button
                v-for="tag in filteredSuggestions"
                :key="tag"
                type="button"
                class="flex w-full items-center justify-between rounded-sm px-2 py-1.5 text-left text-sm hover:bg-accent hover:text-accent-foreground"
                @mousedown.prevent="addTag(tag)"
            >
                <span>#{{ tag }}</span>
                <span
                    v-if="usedByOtherProfile[tag]"
                    class="text-xs text-muted-foreground"
                >
                    used by {{ usedByOtherProfile[tag] }}
                </span>
            </button>

            <button
                v-if="canCreateInput"
                type="button"
                class="flex w-full items-center gap-1.5 rounded-sm px-2 py-1.5 text-left text-sm text-link hover:bg-accent"
                @mousedown.prevent="addTag(normalizedInput)"
            >
                <FontAwesomeIcon :icon="faPlus" class="size-3" />
                <span>Add “#{{ normalizedInput }}”</span>
            </button>
        </div>
    </div>
</template>
