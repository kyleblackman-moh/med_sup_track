import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Kyle, 2026-12-13: a page's tabs, kept by the server. The open tab is the
 * page's `tab` prop (from ?tab=, InertiaTab on the server). Choosing a tab
 * shows it at once and makes an Inertia partial visit for the tab alone, so
 * the address, Back and Forward stay Inertia's and nothing else reloads.
 * A tab the page does not have opens the first one.
 */
export function useServerTab<T extends string>(ids: readonly T[], fallback: T): [T, (next: T) => void] {
    const { tab } = usePage<{ tab?: string | null }>().props;
    const pick = (wanted: string | null | undefined): T => ids.find((id) => id === wanted) ?? fallback;
    const [active, setActive] = useState<T>(() => pick(tab));

    // Back or Forward to another ?tab= brings the server's tab back.
    useEffect(() => {
        setActive(pick(tab));
        // eslint-disable-next-line react-hooks/exhaustive-deps -- follows the server's tab only
    }, [tab]);

    const select = (next: T) => {
        setActive(next);
        const url = new URL(window.location.href);
        if (url.searchParams.get('tab') === next) return;
        url.searchParams.set('tab', next);
        router.get(url.pathname + url.search, {}, { only: ['tab'], preserveState: true, preserveScroll: true, replace: true });
    };

    return [active, select];
}
