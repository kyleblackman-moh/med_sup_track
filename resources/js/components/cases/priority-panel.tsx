import { IN_PLACE } from '@/components/cases/hardcopy-question';
import InputError from '@/components/input-error';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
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

/** The chosen option wears its colour (the server's tone); the others stay neutral (Kyle, 2026-12-11). */
const PRIORITY_CHOSEN: Record<string, string> = {
    error: 'btn-error',
    warning: 'btn-warning',
    info: 'btn-info',
};

/**
 * Kyle, 2026-12-08: the CMO sets the application's priority from the top of
 * the case page: Critical, Essential or Vital as one button group; a click
 * saves it (case.set_priority; shown only when the server allows it, and the
 * server checks again).
 */
export function PriorityPicker({ caseId, current, options }: { caseId: string; current: CasePriority | null; options: CasePriority[] }) {
    const [saving, setSaving] = useState<string | null>(null);
    const error = usePage().props.errors?.priority as string | undefined;

    const choose = (value: string) => {
        if (value === current?.value || saving !== null) {
            return;
        }
        setSaving(value);
        router.post(route('cases.priority', caseId), { priority: value }, { ...IN_PLACE, onFinish: () => setSaving(null) });
    };

    return (
        <SegmentedToggle
            id="case-priority"
            label="Priority"
            options={options.map((option) => ({ value: option.value, label: option.label, chosenClass: PRIORITY_CHOSEN[option.tone] }))}
            value={current?.value ?? null}
            saving={saving}
            onChange={choose}
            describedBy={error ? 'case-priority-error' : undefined}
        >
            <InputError id="case-priority-error" message={error} />
        </SegmentedToggle>
    );
}
