import { ActionPanel } from '@/components/cases/action-panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { type CasePriority } from '@/types/cases';
import { useForm } from '@inertiajs/react';
import { Flag } from 'lucide-react';
import { type FormEvent } from 'react';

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
 * Kyle, 2026-12-08: the CMO sets the application's priority: Critical, Vital
 * or Essential (case.set_priority; shown only when the server allows it, and
 * the server checks again). One choice, then Save in the footer.
 */
export function PriorityPanel({ caseId, current, options }: { caseId: string; current: CasePriority | null; options: CasePriority[] }) {
    const form = useForm({ priority: current?.value ?? '' });

    const save = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('cases.priority', caseId), { preserveScroll: true });
    };

    return (
        <ActionPanel
            title="Priority"
            icon={Flag}
            description="Set by the CMO only. The vendor does not see it."
            status={<PriorityBadge priority={current} />}
            onSubmit={save}
            actions={
                <Button type="submit" size="sm" disabled={form.processing || form.data.priority === '' || form.data.priority === current?.value}>
                    {form.processing ? 'Saving…' : 'Save Priority'}
                </Button>
            }
        >
            <fieldset className="fieldset py-0" aria-describedby={form.errors.priority ? 'case-priority-error' : undefined}>
                <legend className="fieldset-legend text-sm capitalize">Application Priority</legend>
                <div className="flex flex-wrap gap-x-5 gap-y-2">
                    {options.map((option) => (
                        <label key={option.value} className="label text-base-content min-h-10 cursor-pointer gap-2 text-sm">
                            <input
                                type="radio"
                                name="case-priority"
                                value={option.value}
                                className="radio radio-sm"
                                checked={form.data.priority === option.value}
                                onChange={() => form.setData('priority', option.value)}
                            />
                            <span className="capitalize">{option.label}</span>
                        </label>
                    ))}
                </div>
                <InputError id="case-priority-error" message={form.errors.priority} />
            </fieldset>
        </ActionPanel>
    );
}
