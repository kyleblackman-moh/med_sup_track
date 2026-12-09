import { cn } from '@/lib/utils';
import { type ReactNode, useState } from 'react';

/** One field of a sheet line: its column header and its control (or a worked-out figure, with no htmlFor). */
export interface SheetField {
    key: string;
    label: string;
    /** The control's id; omitted for a read-only figure. */
    htmlFor?: string;
    content: ReactNode;
    /** Unused since 2026-12-09 (fields share their line equally); kept so callers' lines stay as they are. */
    span?: number;
}

/**
 * Kyle, 2026-12-09: each line is a grid of labelled fields (label above its control), as many columns
 * as the line has fields once the block is wide enough, two below that, one on a phone. Static
 * class strings, so Tailwind sees them.
 */
const LINE_GRID: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-1 @min-[32rem]:grid-cols-2',
    3: 'grid-cols-1 @min-[32rem]:grid-cols-3',
    4: 'grid-cols-1 @min-[32rem]:grid-cols-2 @min-[48rem]:grid-cols-4',
    5: 'grid-cols-1 @min-[32rem]:grid-cols-2 @min-[48rem]:grid-cols-5',
};

interface EntrySheetProps {
    /** The entry's name for assistive technology ("Quotation Row 1"). */
    label: string;
    /** The collapsed bar: what the entry is at a glance (tag, supplier, status, total). The whole bar opens it. */
    summary: ReactNode;
    /** The header's main field (the Supplier label and input). */
    title: ReactNode;
    /** Small controls after it (Considered, Recommended). */
    controls?: ReactNode;
    /** The remove icon button, at the end of the header line. */
    remove?: ReactNode;
    /** The lines of fields (up to 5 each): each field's label above its control. */
    lines: SheetField[][];
    /** Under the table, full width (a reason, the entry's error list); nothing is drawn when empty. */
    below?: ReactNode;
    /** Open on first render (default true). */
    defaultOpen?: boolean;
    /**
     * Kyle, 2026-11-26: every block has a coloured left edge, so one entry is told
     * from the next; "strong" (the recommended quotation) in the full primary colour.
     */
    accent?: 'soft' | 'strong';
}

/**
 * Kyle, 2026-11-24: one entry as a collapsible block (Blueprint collapse,
 * details/summary). The bar shows the entry at a glance and opens or closes
 * it; inside, the header line holds the title field, the controls and remove,
 * then each line of fields. Kyle, 2026-12-09: a structured card, each line a
 * grid of labelled fields (no table), so nothing is clipped and nothing
 * scrolls sideways. A jump to a field inside a closed block opens it
 * (focusTarget). Presentational only: no data.
 */
export function EntrySheet({ label, summary, title, controls, remove, lines, below, defaultOpen = true, accent = 'soft' }: EntrySheetProps) {
    const [open, setOpen] = useState(defaultOpen);

    return (
        <details
            open={open}
            onToggle={(e) => setOpen(e.currentTarget.open)}
            aria-label={label}
            data-accent={accent}
            className="collapse-arrow bg-base-100 border-accent rounded-box data-[accent=strong]:border-secondary/70 collapse min-w-0 border"
        >
            <summary className="collapse-title hover:bg-base-200/60 min-h-0 py-3 ps-4 pe-10 motion-safe:transition-colors">{summary}</summary>

            <div className="collapse-content @container min-w-0 space-y-4 px-4">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <div className="flex min-w-0 flex-1 basis-64 items-center gap-2">{title}</div>
                    {/* The choices and remove stay together on one line, at the end. */}
                    <div className="ms-auto flex items-center gap-x-4">
                        {controls}
                        {remove}
                    </div>
                </div>

                {lines.map((line) => (
                    <div key={line[0]?.key} className={cn('grid items-start gap-3', LINE_GRID[line.length] ?? LINE_GRID[5])}>
                        {line.map((field) => (
                            <div key={field.key} className="grid min-w-0 gap-1.5">
                                {field.htmlFor ? (
                                    <label htmlFor={field.htmlFor} className="text-sm font-medium capitalize">
                                        {field.label}
                                    </label>
                                ) : (
                                    <span className="text-sm font-medium capitalize">{field.label}</span>
                                )}
                                {field.content}
                            </div>
                        ))}
                    </div>
                ))}

                {below && <div className="grid gap-3">{below}</div>}
            </div>
        </details>
    );
}
