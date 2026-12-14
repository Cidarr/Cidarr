<script setup lang="ts">
import { ref, useSlots, watch } from 'vue';
import FormGroup from '@/components/FormGroup.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

export type TableColumnOption = {
    key: string;
    label: string;
};

const MIN_PAGE_SIZE = 5;
const MAX_PAGE_SIZE = 250;

const props = withDefaults(
    defineProps<{
        pageSize: number;
        pageSizeHelpText?: string;
        columns?: readonly TableColumnOption[];
        selectedColumns?: readonly string[];
        columnsHint?: string;
    }>(),
    {
        pageSizeHelpText: 'Number of items to show on each page.',
        columns: undefined,
        selectedColumns: undefined,
        columnsHint: undefined,
    },
);

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    save: [pageSize: number, columns: string[]];
}>();

const slots = useSlots();

const draftPageSize = ref<number | string>(props.pageSize);
const draftColumns = ref<string[]>([...(props.selectedColumns ?? [])]);
const error = ref<string | undefined>(undefined);

watch(open, (isOpen) => {
    if (isOpen) {
        draftPageSize.value = props.pageSize;
        draftColumns.value = [...(props.selectedColumns ?? [])];
        error.value = undefined;
    }
});

function toggleDraftColumn(key: string, checked: boolean): void {
    if (checked) {
        if (!draftColumns.value.includes(key)) {
            draftColumns.value = [...draftColumns.value, key];
        }
    } else {
        draftColumns.value = draftColumns.value.filter((item) => item !== key);
    }
}

function submit(): void {
    const raw = draftPageSize.value;
    const value = typeof raw === 'number' ? raw : Number(raw);

    if (raw === '' || !Number.isFinite(value) || value < MIN_PAGE_SIZE) {
        error.value = `Page size must be at least ${MIN_PAGE_SIZE}`;

        return;
    }

    if (!Number.isInteger(value)) {
        error.value = 'Page size must be a whole number';

        return;
    }

    if (value > MAX_PAGE_SIZE) {
        error.value = `Page size must not exceed ${MAX_PAGE_SIZE}`;

        return;
    }

    error.value = undefined;
    open.value = false;
    emit('save', value, [...draftColumns.value]);
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md" data-test="table-options-modal">
            <DialogHeader>
                <DialogTitle>Table Options</DialogTitle>
                <DialogDescription class="sr-only">
                    Configure table display options.
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-4" novalidate @submit.prevent="submit">
                <FormGroup
                    label="Page Size"
                    for="table_page_size"
                    :help-text="pageSizeHelpText"
                    :error="error"
                >
                    <Input
                        id="table_page_size"
                        v-model.number="draftPageSize"
                        type="number"
                        :min="MIN_PAGE_SIZE"
                        :max="MAX_PAGE_SIZE"
                        class="w-32"
                        :aria-invalid="Boolean(error)"
                        data-test="table-page-size-input"
                    />
                </FormGroup>

                <slot v-if="slots.columns" name="columns" />

                <div
                    v-else-if="columns && columns.length > 0"
                    class="space-y-2"
                    data-test="table-options-columns"
                >
                    <div class="text-sm font-medium">Columns</div>
                    <p
                        v-if="columnsHint"
                        class="text-xs text-muted-foreground"
                        data-test="table-options-columns-hint"
                    >
                        {{ columnsHint }}
                    </p>
                    <div class="grid grid-cols-2 gap-2">
                        <label
                            v-for="col in columns"
                            :key="col.key"
                            class="flex cursor-pointer items-center gap-2 text-sm"
                        >
                            <Checkbox
                                :model-value="draftColumns.includes(col.key)"
                                @update:model-value="
                                    (val) =>
                                        toggleDraftColumn(col.key, val === true)
                                "
                            />
                            <span>{{ col.label }}</span>
                        </label>
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        Close
                    </Button>
                    <Button type="submit" data-test="table-options-save">
                        Save
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
