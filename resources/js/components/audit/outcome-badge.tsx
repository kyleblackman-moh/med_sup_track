import { type AuditRow } from '@/components/audit/types';
import { cn } from '@/lib/utils';
import { ShieldCheck, ShieldX, TriangleAlert } from 'lucide-react';

const TONES = {
    success: { icon: ShieldCheck, className: 'badge-success' },
    error: { icon: ShieldX, className: 'badge-error' },
    warning: { icon: TriangleAlert, className: 'badge-warning' },
} as const;

/** The server's outcome label and tone; the icon and the word carry it, the colour only supports. */
export function OutcomeBadge({ row }: { row: Pick<AuditRow, 'outcome_label' | 'outcome_tone'> }) {
    const { icon: Icon, className } = TONES[row.outcome_tone];

    return (
        <span className={cn('badge badge-soft badge-sm whitespace-nowrap', className)}>
            <Icon className="size-3.5" aria-hidden="true" />
            {row.outcome_label}
        </span>
    );
}
