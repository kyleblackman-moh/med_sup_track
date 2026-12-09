import { router } from '@inertiajs/react';
import { useEffect } from 'react';

/**
 * Kyle, 2026-12-09: shows a case's drug-name address ("/cases/panadol-500mg-<id>",
 * "/requests/panadol-500mg-<id>/edit") in the address bar, also when the page was opened at a bare id
 * (an older link, or a redirect after a save). No new request: the page, its props and its state stay
 * as they are; ?query and #hash are kept.
 */
export function useCanonicalUrl(path: string) {
    useEffect(() => {
        if (window.location.pathname !== path) {
            router.replace({ url: path + window.location.search + window.location.hash, preserveScroll: true, preserveState: true });
        }
    }, [path]);
}
