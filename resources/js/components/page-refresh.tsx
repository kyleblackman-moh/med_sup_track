import { router, usePoll } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

/**
 * While something is being sent or checked, the page asks the server again
 * every few seconds, only for the props named in `only`.
 */
export function PageRefresh({ only }: { only: string[] }) {
    usePoll(5000, { only });

    return null;
}

/** Kyle, 2026-12-16: once what was being sent has gone (or failed), the whole page is asked for, once. */
export function useReloadWhenDone(busy: boolean) {
    const was = useRef(busy);

    useEffect(() => {
        if (was.current && !busy) {
            router.reload();
        }
        was.current = busy;
    }, [busy]);
}
