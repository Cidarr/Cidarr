import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

const LONG_TOAST_DURATION = 8000;

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        const options =
            data.type === 'error' || data.type === 'warning'
                ? { duration: LONG_TOAST_DURATION }
                : undefined;

        toast[data.type](data.message, options);
    });
}
