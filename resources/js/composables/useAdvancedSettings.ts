import { onMounted, ref } from 'vue';

const storageKey = 'cidarr.showAdvancedSettings';
const showAdvancedSettings = ref(false);
let initialized = false;

export function useAdvancedSettings() {
    onMounted(() => {
        if (initialized || typeof window === 'undefined') {
            return;
        }

        initialized = true;
        showAdvancedSettings.value = localStorage.getItem(storageKey) === '1';
    });

    function toggleAdvancedSettings(): void {
        showAdvancedSettings.value = !showAdvancedSettings.value;

        if (typeof window !== 'undefined') {
            localStorage.setItem(
                storageKey,
                showAdvancedSettings.value ? '1' : '0',
            );
        }
    }

    return {
        showAdvancedSettings,
        toggleAdvancedSettings,
    };
}
