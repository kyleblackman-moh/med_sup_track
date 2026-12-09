import { cn } from '@/lib/utils';
import { Plus, Trash2 } from 'lucide-react';
import { type ReactNode } from 'react';

interface AddRowButtonProps {
    label: string;
    onClick: () => void;
    disabled: boolean;
    cap: number;
    /** V2-5: "text" is a text (link-style) button, as "Add Another Variation". Default: outline. */
    variant?: 'outline' | 'text';
}

/** V2-2: the "Add ..." button at the bottom of an entry table, left aligned (daisyUI btn-sm). Kyle, 2026-12-09: teal outline and border with the section cards' deeper shadow. */
export function AddRowButton({ label, onClick, disabled, cap, variant = 'outline' }: AddRowButtonProps) {
    return (
        <div className="flex flex-wrap items-center gap-3">
            <button
                type="button"
                className={cn(
                    'btn btn-sm capitalize',
                    variant === 'text' ? 'btn-link px-0' : 'btn-outline btn-secondary border-secondary/40 shadow-base-content/10 shadow-md',
                )}
                onClick={onClick}
                disabled={disabled}
            >
                <Plus aria-hidden="true" className="size-4" />
                {label}
            </button>
            {disabled && <span className="text-base-content/70 text-sm">This list is full ({cap} rows).</span>}
        </div>
    );
}

/** The remove icon at the end of a row; the label names the row ("Remove supplier row 2"). 36px, the column the table keeps for it. */
export function RemoveRowButton({ label, onClick }: { label: string; onClick: () => void }) {
    return (
        <div className="tooltip tooltip-left" data-tip={label}>
            <button type="button" className="btn btn-ghost btn-square btn-sm hover:text-error size-9" aria-label={label} onClick={onClick}>
                <Trash2 aria-hidden="true" className="size-4" />
            </button>
        </div>
    );
}

/** Shown in an entry table with no rows. */
export function RowsNote({ children }: { children: ReactNode }) {
    return <p className="text-base-content/70 px-4 py-4 text-sm">{children}</p>;
}
