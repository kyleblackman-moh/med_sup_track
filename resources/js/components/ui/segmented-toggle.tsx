import { cn } from '@/lib/utils';
import { Check } from 'lucide-react';
import { type ReactNode } from 'react';

interface SegmentedOption {
    value: string;
    label: string;
    /** Classes of this option once chosen; navy (btn-primary) when omitted. */
    chosenClass?: string;
}

/**
 * Kyle, 2026-12-11: one compact group of buttons for a choice that saves at
 * once (Priority, Hardcopy Received?). Options stay neutral; only the chosen
 * one is filled, with a tick (never colour alone). The label row has a fixed
 * height, so several toggles side by side share one line.
 */
export function SegmentedToggle({
    id,
    label,
    badge,
    options,
    value,
    saving,
    disabled = false,
    onChange,
    describedBy,
    children,
}: {
    id: string;
    label: string;
    /** Sits beside the label (the hardcopy date). */
    badge?: ReactNode;
    options: SegmentedOption[];
    value: string | null;
    /** The option being saved. */
    saving: string | null;
    disabled?: boolean;
    onChange: (value: string) => void;
    describedBy?: string;
    /** The error message, under the buttons. */
    children?: ReactNode;
}) {
    return (
        <div role="group" aria-labelledby={`${id}-label`} aria-describedby={describedBy} className="min-w-0">
            <div className="mb-1.5 flex h-6 items-center gap-2">
                <span id={`${id}-label`} className="text-sm font-semibold capitalize">
                    {label}
                </span>
                {badge}
            </div>
            <div className="join border-accent divide-accent rounded-field divide-x border">
                {options.map((option) => {
                    const chosen = option.value === value;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={chosen}
                            disabled={disabled || saving !== null}
                            onClick={() => onChange(option.value)}
                            className={cn(
                                'btn btn-sm join-item border-0 font-semibold capitalize',
                                chosen ? (option.chosenClass ?? 'btn-primary') : 'btn-ghost',
                            )}
                        >
                            {chosen && <Check className="size-4" aria-hidden="true" />}
                            {saving === option.value ? 'Saving…' : option.label}
                        </button>
                    );
                })}
            </div>
            {children}
        </div>
    );
}
