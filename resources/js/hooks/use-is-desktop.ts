import { useSyncExternalStore } from 'react';

/** The lg breakpoint (Tailwind's 64rem), where the side panel stays open. */
const QUERY = '(min-width: 64rem)';

function subscribe(onChange: () => void) {
    const list = window.matchMedia(QUERY);
    list.addEventListener('change', onChange);

    return () => list.removeEventListener('change', onChange);
}

/**
 * Kyle, 2026-12-08: true from lg. The notification bell renders in exactly one
 * place (it owns a fixed popover id): the phone bar below lg, the page from lg.
 */
export function useIsDesktop(): boolean {
    return useSyncExternalStore(
        subscribe,
        () => window.matchMedia(QUERY).matches,
        () => true,
    );
}
