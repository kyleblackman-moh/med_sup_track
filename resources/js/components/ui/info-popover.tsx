import { Info } from 'lucide-react';
import { useId, type CSSProperties, type ReactNode } from 'react';

/**
 * Kyle, 2026-11-30: a small (i) button beside a field's label that opens a
 * note about the field (the Tender Variation template's guidance). A daisyUI
 * dropdown on the native popover API, anchored to the button: it opens on
 * click or Enter, and closes on Escape or a click outside. Give it an id and
 * name that id in the field's aria-describedby, so the note is read with the field.
 * Kyle, 2026-12-10: the button and its note are the theme's bright blue (info), to stand out.
 */
export function InfoPopover({ id, label, children }: { id?: string; label: string; children: ReactNode }) {
    const raw = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const popoverId = id ?? `info-${raw}`;
    const anchor = `--info-${raw}`;

    return (
        <>
            <button
                type="button"
                className="btn btn-circle btn-info btn-xs"
                popoverTarget={popoverId}
                style={{ anchorName: anchor } as CSSProperties}
                aria-label={`About ${label}`}
                aria-haspopup="dialog"
                aria-controls={popoverId}
            >
                <Info className="size-4" aria-hidden="true" />
            </button>
            <div
                id={popoverId}
                popover="auto"
                role="dialog"
                aria-label={`About ${label}`}
                style={{ positionAnchor: anchor } as CSSProperties}
                className="dropdown dropdown-end card card-sm bg-info text-info-content border-info rounded-box z-1 w-72 border shadow-sm"
            >
                <div className="card-body gap-2 text-sm">{children}</div>
            </div>
        </>
    );
}
