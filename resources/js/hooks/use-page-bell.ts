import { createContext, useContext, useEffect } from 'react';

/**
 * Kyle, 2026-12-08: the notification bell renders once (it owns a fixed popover
 * id). The layout shows it in the page's first row unless a PageHeader claims
 * it for its right side (his spec: date chip and bell in every page header).
 */
export interface PageBellSlot {
    /** True while a PageHeader is mounted and shows the bell itself. */
    claimed: boolean;
    setClaimed: (claimed: boolean) => void;
}

export const PageBellContext = createContext<PageBellSlot | null>(null);

/** A PageHeader claims the bell while it is mounted; true once the layout has let it go. */
export function useClaimPageBell(): boolean {
    const slot = useContext(PageBellContext);
    const setClaimed = slot?.setClaimed;

    useEffect(() => {
        if (!setClaimed) {
            return;
        }

        setClaimed(true);

        return () => setClaimed(false);
    }, [setClaimed]);

    return slot?.claimed ?? false;
}
