import { onMounted, ref } from 'vue';

const storageKey = 'cidarr.showAdvancedSettings';
const showAdvancedSettings = ref(false);
let initialized = false;

function readStoredValue(): boolean {
    try {
        return window.localStorage.getItem(storageKey) === '1';
    } catch {
        return false;
    }
}

function writeStoredValue(value: boolean): void {
    try {
        window.localStorage.setItem(storageKey, value ? '1' : '0');
    } catch {
        return;
    }
}

export function useAdvancedSettings() {
    onMounted(() => {
        if (initialized || typeof window === 'undefined') {
            return;
        }

        initialized = true;
        showAdvancedSettings.value = readStoredValue();
    });

    function toggleAdvancedSettings(): void {
        showAdvancedSettings.value = !showAdvancedSettings.value;

        if (typeof window !== 'undefined') {
            writeStoredValue(showAdvancedSettings.value);
        }
    }

    return {
        showAdvancedSettings,
        toggleAdvancedSettings,
    };
}
