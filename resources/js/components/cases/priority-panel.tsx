import InputError from '@/components/input-error';
import { cn } from '@/lib/utils';
import { type CasePriority } from '@/types/cases';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';

/** The server's priority tone (CasePriority::tone) to static badge classes. */
const PRIORITY_BADGE: Record<string, string> = {
    error: 'badge badge-soft badge-error',
    warning: 'badge badge-soft badge-warning',
    info: 'badge badge-soft badge-info',
};

/** Kyle, 2026-12-08: the application's priority as a badge ("Critical"); staff only, nothing until set. */
export function PriorityBadge({ priority, className }: { priority: CasePriority | null | undefined; className?: string }) {
    if (!priority) {
        return null;
    }

    return (
        <span className={cn(PRIORITY_BADGE[priority.tone] ?? 'badge badge-soft badge-neutral', 'capitalize', className)}>
            {priority.label} Priority
        </span>
    );
}

/** Kyle, 2026-12-08: an option takes its colour only on hover (Critical red, Vital amber, Essential blue), by the server's tone. */
const PRIORITY_HOVER: Record<string, string> = {
    error: 'hover:bg-error/10 hover:text-error',
    warning: 'hover:bg-warning/10 hover:text-warning',
    info: 'hover:bg-info/10 hover:text-info',
};

/**
 * Kyle, 2026-12-08: the CMO sets the application's priority from the top of
 * the case page: Critical, Vital or Essential as one button group; a click
 * saves it (case.set_priority; shown only when the server allows it, and the
 * server checks again). Kyle, 2026-12-08 (his spec, "Segmented control"): the chosen one
 * is navy and pressed; the others are plain, and show their colour on hover (no track or border).
 */
export function PriorityPicker({ caseId, current, options }: { caseId: string; current: CasePriority | null; options: CasePriority[] }) {
    const [saving, setSaving] = useState<string | null>(null);
    const error = usePage().props.errors?.priority as string | undefined;

    const choose = (value: string) => {
        if (value === current?.value || saving !== null) {
            return;
        }
        setSaving(value);
        router.post(route('cases.priority', caseId), { priority: value }, { preserveScroll: true, onFinish: () => setSaving(null) });
    };

    return (
        <div
            role="group"
            aria-labelledby="case-priority-label"
            aria-describedby={error ? 'case-priority-error' : undefined}
            className="flex flex-wrap items-center gap-2"
        >
            <span id="case-priority-label" className="text-base-content/70 text-sm font-medium capitalize">
                Priority
            </span>
            {/* Kyle, 2026-12-09: one rounded, bordered group with dividers between the three. */}
            <div className="join border-accent divide-accent rounded-field divide-x border">
                {options.map((option) => {
                    const chosen = option.value === current?.value;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={chosen}
                            disabled={saving !== null}
                            onClick={() => choose(option.value)}
                            className={cn(
                                'btn btn-xs join-item border-0 capitalize',
                                chosen ? 'btn-primary' : cn('btn-ghost text-base-content/70', PRIORITY_HOVER[option.tone]),
                            )}
                        >
                            {saving === option.value ? 'Saving…' : option.label}
                        </button>
                    );
                })}
            </div>
            <InputError id="case-priority-error" message={error} />
        </div>
    );
}
