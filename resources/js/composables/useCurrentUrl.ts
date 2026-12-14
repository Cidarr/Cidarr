import type { InertiaLinkProps } from '@inertiajs/vue3';
import { usePage } from '@inertiajs/vue3';
import type { ComputedRef, DeepReadonly } from 'vue';
import { computed, readonly } from 'vue';
import { toUrl } from '@/lib/utils';

export type UseCurrentUrlReturn = {
    currentUrl: DeepReadonly<ComputedRef<string>>;
    isCurrentUrl: (
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
        startsWith?: boolean,
    ) => boolean;
    isCurrentOrParentUrl: (
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
    ) => boolean;
    whenCurrentUrl: <T, F = null>(
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        ifTrue: T,
        ifFalse?: F,
    ) => T | F;
};

const page = usePage();

function normalizePath(path: string): string {
    const trimmed = path.replace(/\/+$/, '');

    return trimmed === '' ? '/' : trimmed;
}

function extractPathname(urlString: string): string | null {
    try {
        const origin =
            typeof window !== 'undefined'
                ? window.location.origin
                : 'http://localhost';

        return normalizePath(new URL(urlString, origin).pathname);
    } catch {
        return null;
    }
}

const currentUrlReactive = computed(() => extractPathname(page.url) ?? '/');

export function useCurrentUrl(): UseCurrentUrlReturn {
    function isCurrentUrl(
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
        startsWith: boolean = false,
    ) {
        const urlToCompare = currentUrl
            ? (extractPathname(currentUrl) ?? normalizePath(currentUrl))
            : currentUrlReactive.value;
        const targetPath = extractPathname(toUrl(urlToCheck));

        if (targetPath === null) {
            return false;
        }

        if (!startsWith) {
            return urlToCompare === targetPath;
        }

        if (targetPath === '/') {
            return urlToCompare === '/';
        }

        return (
            urlToCompare === targetPath ||
            urlToCompare.startsWith(`${targetPath}/`)
        );
    }

    function isCurrentOrParentUrl(
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
    ) {
        return isCurrentUrl(urlToCheck, currentUrl, true);
    }

    function whenCurrentUrl(
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        ifTrue: any,
        ifFalse: any = null,
    ) {
        return isCurrentUrl(urlToCheck) ? ifTrue : ifFalse;
    }

    return {
        currentUrl: readonly(currentUrlReactive),
        isCurrentUrl,
        isCurrentOrParentUrl,
        whenCurrentUrl,
    };
}
