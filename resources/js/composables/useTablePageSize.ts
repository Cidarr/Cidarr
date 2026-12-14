import { router } from '@inertiajs/vue3';
import { onMounted } from 'vue';

const MIN_PAGE_SIZE = 5;
const MAX_PAGE_SIZE = 250;
const COOKIE_MAX_AGE = 365 * 24 * 60 * 60;

function parsePageSize(raw: string | null): number | null {
    if (raw === null) {
        return null;
    }

    const parsed = Number.parseInt(raw, 10);

    if (
        !Number.isFinite(parsed) ||
        parsed < MIN_PAGE_SIZE ||
        parsed > MAX_PAGE_SIZE
    ) {
        return null;
    }

    return parsed;
}

export function useTablePageSize(
    storageKey: string,
    defaultSize: number,
    currentSize: () => number,
    buildUrl: (query: Record<string, string | number>) => string,
    extraQuery: () => Record<string, string | null> = () => ({}),
) {
    const key = `cidarr.tableOptions.${storageKey}`;
    const cookieName = `cidarr_page_size_${storageKey.replace(/[^a-zA-Z0-9_-]/g, '_')}`;

    function readCookie(): number | null {
        if (typeof document === 'undefined') {
            return null;
        }

        const prefix = `${cookieName}=`;
        const match = document.cookie
            .split(';')
            .map((part) => part.trim())
            .find((part) => part.startsWith(prefix));

        return match
            ? parsePageSize(decodeURIComponent(match.slice(prefix.length)))
            : null;
    }

    function writeCookie(size: number): void {
        if (typeof document === 'undefined') {
            return;
        }

        document.cookie = `${cookieName}=${size};path=/;max-age=${COOKIE_MAX_AGE};SameSite=Lax`;
    }

    function readStoredSize(): number | null {
        try {
            const localValue = parsePageSize(window.localStorage.getItem(key));

            if (localValue !== null) {
                return localValue;
            }
        } catch {
            return readCookie();
        }

        return readCookie();
    }

    function writeStoredSize(size: number): void {
        writeCookie(size);

        try {
            window.localStorage.setItem(key, String(size));
        } catch {
            return;
        }
    }

    function buildQuery(
        overrides: Record<string, string | number | null> = {},
    ): Record<string, string | number> {
        const merged: Record<string, string | number | null> = {
            ...extraQuery(),
            perPage: currentSize() !== defaultSize ? currentSize() : null,
            ...overrides,
        };

        const query: Record<string, string | number> = {};

        for (const [param, value] of Object.entries(merged)) {
            if (value !== null && value !== '') {
                query[param] = value;
            }
        }

        return query;
    }

    function applyPageSize(size: number): void {
        const clamped = Math.max(
            MIN_PAGE_SIZE,
            Math.min(MAX_PAGE_SIZE, Math.round(size)),
        );
        writeStoredSize(clamped);

        if (clamped === currentSize()) {
            return;
        }

        router.get(
            buildUrl(
                buildQuery({
                    perPage: clamped !== defaultSize ? clamped : null,
                }),
            ),
            {},
            { preserveScroll: true, preserveState: true },
        );
    }

    onMounted(() => {
        const params = new URLSearchParams(window.location.search);

        if (params.has('perPage')) {
            writeStoredSize(currentSize());

            return;
        }

        const stored = readStoredSize();

        if (stored !== null) {
            writeCookie(stored);

            if (stored !== currentSize()) {
                router.get(
                    buildUrl(buildQuery({ perPage: stored })),
                    {},
                    {
                        replace: true,
                        preserveScroll: true,
                        preserveState: true,
                    },
                );
            }
        }
    });

    return {
        applyPageSize,
        buildQuery,
    };
}
