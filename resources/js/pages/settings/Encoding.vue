<script setup lang="ts">
import {
    faCircleCheck,
    faCircleExclamation,
    faFloppyDisk,
    faTriangleExclamation,
} from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import { Head, useForm, useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import EncodingController from '@/actions/App/Http/Controllers/Settings/EncodingController';
import TestHardwareEncoderController from '@/actions/App/Http/Controllers/Settings/TestHardwareEncoderController';
import AdvancedSettingsButton from '@/components/AdvancedSettingsButton.vue';
import FieldSet from '@/components/FieldSet.vue';
import FormGroup from '@/components/FormGroup.vue';
import FormInputHelpText from '@/components/FormInputHelpText.vue';
import PageContentBody from '@/components/PageContentBody.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import PageToolbarButton from '@/components/PageToolbarButton.vue';
import PendingChangesModal from '@/components/PendingChangesModal.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useAdvancedSettings } from '@/composables/useAdvancedSettings';
import { usePendingChanges } from '@/composables/usePendingChanges';
import type { HardwareEncoderOption } from '@/types';

type TestResult = {
    status: 'success' | 'warning' | 'error';
    message: string;
    formats: { label: string; problem: string | null }[];
};

const props = defineProps<{
    hardwareEncoder: string;
    hardwareDecoding: boolean;
    hardwareFilters: boolean;
    processorThreads: number | null;
    availableThreads: number;
    hardwareEncoders: HardwareEncoderOption[];
}>();

const form = useForm({
    hardware_encoder: props.hardwareEncoder,
    hardware_decoding: props.hardwareDecoding,
    hardware_filters: props.hardwareFilters,
    processor_threads: props.processorThreads,
});

const test = useHttp<
    {
        hardware_encoder: string;
        hardware_decoding: boolean;
        hardware_filters: boolean;
    },
    TestResult
>({
    hardware_encoder: '',
    hardware_decoding: false,
    hardware_filters: false,
});
const testResult = ref<TestResult | null>(null);

const { showAdvancedSettings } = useAdvancedSettings();
const {
    isModalOpen: isPendingChangesOpen,
    stay: stayOnPage,
    discardAndLeave,
} = usePendingChanges(() => form.isDirty);

const ALL_THREADS = 'auto';

const processorThreads = computed({
    get: () => String(form.processor_threads ?? ALL_THREADS),
    set: (value: string) => {
        form.processor_threads = value === ALL_THREADS ? null : Number(value);
    },
});

const allThreadsLabel = computed(() =>
    props.availableThreads === 1
        ? 'Auto (1 thread)'
        : `Auto (all ${props.availableThreads} threads)`,
);

const selectedCard = computed(() =>
    props.hardwareEncoders.find(
        (option) => option.value === form.hardware_encoder,
    ),
);

const foundNoCard = computed(
    () => !props.hardwareEncoders.some((option) => option.available),
);

const testResultStyle = computed(
    () =>
        ({
            success: {
                icon: faCircleCheck,
                alert: 'border-success/50 bg-success/10',
                text: 'text-success',
            },
            warning: {
                icon: faTriangleExclamation,
                alert: 'border-warning/40 bg-warning/10',
                text: 'text-warning',
            },
            error: {
                icon: faCircleExclamation,
                alert: 'border-danger/50 bg-danger/10',
                text: 'text-danger',
            },
        })[testResult.value?.status ?? 'error'],
);

watch(
    () => [
        form.hardware_encoder,
        form.hardware_decoding,
        form.hardware_filters,
    ],
    () => {
        test.cancel();
        testResult.value = null;
    },
);

function showTestProblem(message: string): void {
    testResult.value = { status: 'error', message, formats: [] };
}

function runTest(): void {
    testResult.value = null;
    test.hardware_encoder = form.hardware_encoder;
    test.hardware_decoding = form.hardware_decoding;
    test.hardware_filters = form.hardware_filters;
    test.post(TestHardwareEncoderController.url(), {
        onSuccess: (result: TestResult) => {
            testResult.value = result;
        },
        onError: (errors: Record<string, string>) => {
            showTestProblem(Object.values(errors).join(' '));
        },
        onHttpException: (response: { status: number }) => {
            showTestProblem(
                `The test could not run: Cidarr answered with HTTP ${response.status}.`,
            );
        },
        onNetworkError: (error: Error) => {
            showTestProblem(
                `The test could not reach Cidarr: ${error.message}`,
            );
        },
    }).catch(() => undefined);
}

function submit(): void {
    form.put(EncodingController.update.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults();
        },
        onError: (errors) => {
            if ('hardware_decoding' in errors || 'hardware_filters' in errors) {
                showAdvancedSettings.value = true;
            }
        },
    });
}
</script>

<template>
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
        <Head title="Encoding Settings" />

        <PageToolbar>
            <AdvancedSettingsButton />
            <PageToolbarButton
                type="submit"
                :label="form.isDirty ? 'Save Changes' : 'No Changes'"
                :icon="faFloppyDisk"
                :is-spinning="form.processing"
                :is-disabled="!form.isDirty"
                data-test="save-encoding-settings-button"
            />
        </PageToolbar>

        <PageContentBody>
            <FieldSet legend="Hardware Acceleration">
                <FormGroup
                    label="Hardware Encoding"
                    for="hardware_encoder"
                    :error="form.errors.hardware_encoder"
                >
                    <div class="flex gap-2">
                        <Select v-model="form.hardware_encoder">
                            <SelectTrigger
                                id="hardware_encoder"
                                class="min-w-0 flex-1"
                                :aria-invalid="
                                    Boolean(form.errors.hardware_encoder)
                                "
                                data-test="hardware-encoder-select"
                            >
                                <SelectValue>
                                    {{
                                        selectedCard?.label ??
                                        'None (processor)'
                                    }}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    value="none"
                                    text-value="None (processor)"
                                >
                                    None (processor)
                                </SelectItem>
                                <SelectItem
                                    v-for="option in hardwareEncoders"
                                    :key="option.value"
                                    :value="option.value"
                                    :text-value="option.label"
                                >
                                    <span>{{ option.label }}</span>
                                    <span class="text-xs text-muted-foreground">
                                        {{ option.hint }}
                                    </span>
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="!selectedCard || test.processing"
                            data-test="test-hardware-encoder"
                            @click="runTest"
                        >
                            <Spinner v-if="test.processing" />
                            Test
                        </Button>
                    </div>

                    <FormInputHelpText
                        v-if="selectedCard && !selectedCard.available"
                        variant="warning"
                        data-test="hardware-encoder-missing"
                    >
                        Cidarr can't find this card right now, so it encodes on
                        the processor.
                    </FormInputHelpText>
                    <FormInputHelpText
                        v-if="foundNoCard"
                        data-test="no-graphics-card"
                    >
                        Cidarr found no graphics card. In Docker, a card only
                        shows up after you pass it to the container.
                    </FormInputHelpText>
                    <FormInputHelpText>
                        A graphics card is usually faster and leaves the
                        processor free, but files are usually larger at the same
                        quality. If the card can't encode a video, Cidarr uses
                        the processor.
                    </FormInputHelpText>

                    <div aria-live="polite">
                        <Alert
                            v-if="testResult"
                            class="mt-3"
                            :class="testResultStyle.alert"
                            data-test="hardware-encoder-test-result"
                        >
                            <FontAwesomeIcon
                                :icon="testResultStyle.icon"
                                :class="testResultStyle.text"
                            />
                            <AlertDescription class="text-foreground">
                                <p class="break-words">
                                    {{ testResult.message }}
                                </p>
                                <ul
                                    v-if="testResult.formats.length"
                                    class="mt-1.5 space-y-1"
                                >
                                    <li
                                        v-for="format in testResult.formats"
                                        :key="format.label"
                                    >
                                        {{ format.label }}:
                                        <span
                                            :class="
                                                format.problem
                                                    ? 'text-danger'
                                                    : 'text-success'
                                            "
                                            >{{
                                                format.problem
                                                    ? 'does not work'
                                                    : 'works'
                                            }}</span
                                        >
                                        <span
                                            v-if="format.problem"
                                            class="block text-xs break-words text-muted-foreground"
                                        >
                                            {{ format.problem }}
                                        </span>
                                    </li>
                                </ul>
                            </AlertDescription>
                        </Alert>
                    </div>
                </FormGroup>

                <FormGroup
                    v-if="showAdvancedSettings"
                    label="Hardware Decoding"
                    for="hardware_decoding"
                    is-advanced
                    help-text="Also uses the card to read the original video. Without Hardware Filters this can make conversions slower. Only applies to videos that are encoded on a card."
                    :error="form.errors.hardware_decoding"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="hardware_decoding"
                            v-model="form.hardware_decoding"
                            data-test="hardware-decoding-checkbox"
                        />
                    </div>
                </FormGroup>

                <FormGroup
                    v-if="showAdvancedSettings && form.hardware_decoding"
                    label="Hardware Filters"
                    for="hardware_filters"
                    is-advanced
                    help-text="Also resizes, rotates, deinterlaces and converts HDR to SDR on the card, which leaves the processor almost idle. HDR converted to SDR can look slightly different than from the processor. Only burning a subtitle into a video that keeps HDR still uses the processor."
                    :error="form.errors.hardware_filters"
                >
                    <div class="pt-1.5">
                        <Checkbox
                            id="hardware_filters"
                            v-model="form.hardware_filters"
                            data-test="hardware-filters-checkbox"
                        />
                    </div>
                </FormGroup>
            </FieldSet>

            <FieldSet legend="Processor">
                <FormGroup
                    label="Processor Threads"
                    for="processor_threads"
                    help-text="The most threads a conversion may use. Choose fewer if conversions slow down other apps on your server. Conversions then take longer. A change applies from the next file."
                    :error="form.errors.processor_threads"
                >
                    <Select v-model="processorThreads">
                        <SelectTrigger
                            id="processor_threads"
                            class="w-full"
                            :aria-invalid="
                                Boolean(form.errors.processor_threads)
                            "
                            data-test="processor-threads-select"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ALL_THREADS">
                                {{ allThreadsLabel }}
                            </SelectItem>
                            <SelectItem
                                v-for="threads in availableThreads - 1"
                                :key="threads"
                                :value="String(threads)"
                            >
                                {{ threads }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormGroup>
            </FieldSet>
        </PageContentBody>

        <PendingChangesModal
            v-model:open="isPendingChangesOpen"
            @stay="stayOnPage"
            @discard="discardAndLeave"
        />
    </form>
</template>
