<script setup lang="ts">
import { faSpinner } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { useSlots } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

const props = withDefaults(
    defineProps<{
        title: string;
        description?: string;
        confirmLabel?: string;
        cancelLabel?: string;
        variant?: 'destructive' | 'default';
        loading?: boolean;
        confirmDisabled?: boolean;
    }>(),
    {
        description: undefined,
        confirmLabel: 'Confirm',
        cancelLabel: 'Cancel',
        variant: 'default',
        loading: false,
        confirmDisabled: false,
    },
);

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    confirm: [];
    cancel: [];
}>();

const slots = useSlots();

function handleOpenChange(value: boolean): void {
    if (!value && props.loading) {
        return;
    }

    open.value = value;

    if (!value) {
        emit('cancel');
    }
}

function handleCancel(): void {
    if (props.loading) {
        return;
    }

    open.value = false;
    emit('cancel');
}

function handleConfirm(): void {
    if (props.loading || props.confirmDisabled) {
        return;
    }

    emit('confirm');
}
</script>

<template>
    <Dialog :open="open" @update:open="handleOpenChange">
        <DialogContent
            class="sm:max-w-md"
            :show-close-button="!loading"
            data-test="confirm-dialog"
            @escape-key-down="
                (event) => {
                    if (loading) {
                        event.preventDefault();
                    }
                }
            "
            @interact-outside="
                (event) => {
                    if (loading) {
                        event.preventDefault();
                    }
                }
            "
        >
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription v-if="description">
                    {{ description }}
                </DialogDescription>
                <DialogDescription v-else class="sr-only">
                    {{ title }}
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="slots.default"
                class="min-w-0 text-sm [overflow-wrap:anywhere]"
            >
                <slot />
            </div>

            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="loading"
                    data-test="confirm-dialog-cancel"
                    @click="handleCancel"
                >
                    {{ cancelLabel }}
                </Button>
                <Button
                    type="button"
                    :variant="
                        variant === 'destructive' ? 'destructive' : 'default'
                    "
                    :disabled="loading || confirmDisabled"
                    data-test="confirm-dialog-confirm"
                    @click="handleConfirm"
                >
                    <FontAwesomeIcon v-if="loading" :icon="faSpinner" spin />
                    {{ confirmLabel }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
