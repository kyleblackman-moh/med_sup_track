import { usePoll } from '@inertiajs/react';

/** While something is being sent or checked, the page asks the server again every few seconds. */
export function PageRefresh() {
    usePoll(5000);

    return null;
}
