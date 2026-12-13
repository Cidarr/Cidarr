import { router } from '@inertiajs/vue3';
import { onMounted } from 'vue';

const MIN_PAGE_SIZE = 5;
const MAX_PAGE_SIZE = 250;

export function useTablePageSize(
    storageKey: string,
    defaultSize: number,
    currentSize: () => number,
    buildUrl: (query: Record<string, string | number>) => string,
    extraQuery: () => Record<string, string | null> = () => ({}),
) {
    const key = `cidarr.tableOptions.${storageKey}`;

    function readStoredSize(): number | null {
        try {
            const raw = window.localStorage.getItem(key);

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
        } catch {
            return null;
        }
    }

    function writeStoredSize(size: number): void {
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

        router.get(
            buildUrl(
                buildQuery({
                    perPage: clamped !== defaultSize ? clamped : null,
                }),
            ),
            {},
            { preserveScroll: true },
        );
    }

    onMounted(() => {
        const params = new URLSearchParams(window.location.search);

        if (params.has('perPage')) {
            writeStoredSize(currentSize());

            return;
        }

        const stored = readStoredSize();

        if (stored !== null && stored !== currentSize()) {
            router.get(
                buildUrl(buildQuery({ perPage: stored })),
                {},
                { replace: true, preserveScroll: true },
            );
        }
    });

    return {
        applyPageSize,
        buildQuery,
    };
}
