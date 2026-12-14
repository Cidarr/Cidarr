import { router } from '@inertiajs/vue3';

let initialized = false;
let hasSpaNavigation = false;
let currentPathname: string | null = null;
let previousPathname: string | null = null;

function normalizePathname(rawUrl: string): string | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        const parsed = new URL(rawUrl, window.location.origin);

        if (parsed.origin !== window.location.origin) {
            return null;
        }

        const trimmed = parsed.pathname.replace(/\/+$/, '');

        return trimmed === '' ? '/' : trimmed;
    } catch {
        return null;
    }
}

function sameOriginReferrerPathname(): string | null {
    if (typeof document === 'undefined' || !document.referrer) {
        return null;
    }

    return normalizePathname(document.referrer);
}

function ensureInitialized(): void {
    if (initialized || typeof window === 'undefined') {
        return;
    }

    initialized = true;
    currentPathname = normalizePathname(window.location.href);

    router.on('navigate', (event) => {
        const nextPathname = normalizePathname(event.detail.page.url);

        if (event.detail.type !== 'initial') {
            hasSpaNavigation = true;
        }

        if (nextPathname === null) {
            return;
        }

        if (currentPathname !== null && nextPathname !== currentPathname) {
            previousPathname = currentPathname;
        }

        currentPathname = nextPathname;
    });
}

export function useNavigationHistory(): {
    goBackOrVisit: (fallbackUrl: string) => void;
} {
    ensureInitialized();

    function goBackOrVisit(fallbackUrl: string): void {
        if (typeof window === 'undefined') {
            router.visit(fallbackUrl);

            return;
        }

        const targetPathname = normalizePathname(fallbackUrl);
        const activePathname =
            currentPathname ?? normalizePathname(window.location.href);
        const lastPathname = hasSpaNavigation
            ? previousPathname
            : sameOriginReferrerPathname();

        if (
            targetPathname !== null &&
            targetPathname !== activePathname &&
            lastPathname === targetPathname &&
            window.history.length > 1
        ) {
            window.history.back();

            return;
        }

        router.visit(fallbackUrl);
    }

    return {
        goBackOrVisit,
    };
}
