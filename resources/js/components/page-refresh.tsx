import { usePoll } from '@inertiajs/react';

/**
 * While something is being sent or checked, the page asks the server again
 * every few seconds: for the whole page, or only the props named in `only`.
 */
export function PageRefresh({ only }: { only?: string[] }) {
    usePoll(5000, only ? { only } : {});

    return null;
}
