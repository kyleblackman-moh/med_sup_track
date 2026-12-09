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

/**
 * Kyle, 2026-12-08: the CMO sets the application's priority from the top of
 * the case page: Critical, Vital or Essential as one button group; a click
 * saves it (case.set_priority; shown only when the server allows it, and the
 * server checks again). Kyle, 2026-12-08 (his spec, "Segmented control"): the chosen one
 * is navy and pressed; the others are quiet on the surface-low track.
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
            <div className="bg-base-200 border-base-300 rounded-field flex gap-1 border p-1">
                {options.map((option) => {
                    const chosen = option.value === current?.value;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={chosen}
                            disabled={saving !== null}
                            onClick={() => choose(option.value)}
                            className={cn('btn btn-xs capitalize', chosen ? 'btn-primary' : 'btn-ghost text-base-content/70 hover:bg-base-100')}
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
