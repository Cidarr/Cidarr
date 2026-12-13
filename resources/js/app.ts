import { config as fontAwesomeConfig } from '@fortawesome/fontawesome-svg-core';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { initializeFlashToast } from '@/lib/flashToast';

fontAwesomeConfig.autoAddCss = false;

let instanceName = 'Cidarr';
let lastPageTitle = '';

function formatDocumentTitle(title: string): string {
    return title ? `${title} - ${instanceName}` : instanceName;
}

function syncInstanceName(name: unknown): void {
    if (
        typeof name === 'string' &&
        name.trim() !== '' &&
        name !== instanceName
    ) {
        instanceName = name;
        document.title = formatDocumentTitle(lastPageTitle);
    }
}

router.on('navigate', (event) => {
    syncInstanceName(event.detail.page.props.instanceName);
});

void createInertiaApp({
    title: (title) => {
        lastPageTitle = title;

        return formatDocumentTitle(title);
    },
    layout: (name) => (name.startsWith('auth/') ? AuthLayout : AppLayout),
    withApp: (app) => {
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4ade80',
    },
});

initializeTheme();
initializeFlashToast();
