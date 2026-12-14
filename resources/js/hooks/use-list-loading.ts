import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** A reload faster than this keeps the current rows on screen (no skeleton flash). */
export const SLOW_LIST_MS = 400;

/**
 * Kyle, 2026-12-14 ("the live filtering is jittery"): true only while an
 * Inertia visit to this list's URL has taken longer than SLOW_LIST_MS. A quick
 * search or filter swaps the rows in place; the skeleton shows only on a slow
 * reload. Visits that load only a side panel (e.g. `only: ['managed']`) never
 * count.
 */
export function useListLoading(listUrl: string, ignoreOnly: string[] = []): boolean {
    const [loading, setLoading] = useState(false);
    const ignoreKey = ignoreOnly.join(',');

    useEffect(() => {
        const listPath = new URL(listUrl, window.location.origin).pathname;
        const ignored = ignoreKey === '' ? [] : ignoreKey.split(',');
        let timer: number | undefined;

        const offStart = router.on('start', (e) => {
            const { url, only } = e.detail.visit;
            if (url.pathname !== listPath || only.some((key) => ignored.includes(key))) return;
            window.clearTimeout(timer);
            timer = window.setTimeout(() => setLoading(true), SLOW_LIST_MS);
        });
        const offFinish = router.on('finish', () => {
            window.clearTimeout(timer);
            setLoading(false);
        });

        return () => {
            window.clearTimeout(timer);
            offStart();
            offFinish();
        };
    }, [listUrl, ignoreKey]);

    return loading;
}
