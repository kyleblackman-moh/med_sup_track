import { type ReactNode } from 'react';

/** One field of a sheet line: its label and its control (or a worked-out figure, with no htmlFor). */
export interface SheetField {
    key: string;
    label: string;
    /** The control's id; omitted for a read-only figure. */
    htmlFor?: string;
    content: ReactNode;
    /** Unused since 2026-12-09 (the line's grid sets the widths); kept so callers' lines stay as they are. */
    span?: number;
}

/**
 * Kyle, 2026-12-09: the line grids, by how many fields a line holds. A line of nine (the quotation's
 * numbers and where it is made) is one row once the entry is 60rem wide: five narrow number columns,
 * then four that share the rest; narrower it wraps to three, then two, then one. Static class
 * strings, so Tailwind sees them.
 */
const LINE_GRID: Record<number, string> = {
    1: 'grid grid-cols-1 items-start gap-3',
    9: 'grid grid-cols-1 items-start gap-3 @min-[30rem]:grid-cols-2 @min-[44rem]:grid-cols-3 @min-[60rem]:grid-cols-[repeat(5,minmax(4.5rem,6.5rem))_repeat(4,minmax(0,1fr))]',
};

interface EntrySheetProps {
    /** The entry's name for assistive technology ("Quotation Row 1"). */
    label: string;
    /** The numbered pill at the start of the header line ("Quotation 1"). */
    badge: ReactNode;
    /** The header's main field (the Supplier label and input). */
    title: ReactNode;
    /** Small controls after it (Recommended). */
    controls?: ReactNode;
    /** The remove icon button, at the end of the header line. */
    remove?: ReactNode;
    /** The lines of fields: each field's label above its control. */
    lines: SheetField[][];
    /** Under the lines, full width (Remarks' totals, a reason, the entry's error list); nothing is drawn when empty. */
    below?: ReactNode;
    /** "strong" marks the recommended quotation with a soft tint. */
    accent?: 'soft' | 'strong';
}

/**
 * Kyle, 2026-11-24: one entry of a list of entries (the quotations).
 * Kyle, 2026-12-09: no card of its own and never collapsed: the list puts a
 * divider between entries. The header line holds the numbered pill, the title
 * field, the controls and remove; then each line of labelled fields; then
 * `below`. Nothing scrolls sideways. Presentational only: no data.
 */
export function EntrySheet({ label, badge, title, controls, remove, lines, below, accent = 'soft' }: EntrySheetProps) {
    return (
        <div
            role="group"
            aria-label={label}
            data-accent={accent}
            className="data-[accent=strong]:bg-secondary/5 @container min-w-0 space-y-4 px-1 py-5 first:pt-1 data-[accent=strong]:px-3"
        >
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span className="badge badge-soft badge-sm shrink-0 capitalize tabular-nums">{badge}</span>
                <div className="flex min-w-0 flex-1 basis-64 items-center gap-2">{title}</div>
                {/* The choices and remove stay together on one line, at the end. */}
                <div className="ms-auto flex items-center gap-x-4">
                    {controls}
                    {remove}
                </div>
            </div>

            {lines.map((line) => (
                <div key={line[0]?.key} className={LINE_GRID[line.length] ?? LINE_GRID[9]}>
                    {line.map((field) => (
                        <div key={field.key} className="grid min-w-0 gap-1.5">
                            {field.htmlFor ? (
                                <label htmlFor={field.htmlFor} className="truncate text-sm font-medium capitalize" title={field.label}>
                                    {field.label}
                                </label>
                            ) : (
                                <span className="truncate text-sm font-medium capitalize">{field.label}</span>
                            )}
                            {field.content}
                        </div>
                    ))}
                </div>
            ))}

            {below && <div className="grid gap-3">{below}</div>}
        </div>
    );
}
