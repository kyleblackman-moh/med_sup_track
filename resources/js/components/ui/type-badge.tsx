import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';

/**
 * Kyle, 2026-12-09: the request type as a coloured badge, one colour per type, so the types can be
 * told apart in a list. The tone comes from the server (ProcurementTypeProfile::TONES); this maps it
 * to static classes. The type's name is always the text, never the colour alone.
 */
const TYPE_TONE: Record<string, string> = {
    error: 'badge-soft badge-error',
    warning: 'badge-soft badge-warning',
    info: 'badge-soft badge-info',
    secondary: 'badge-soft badge-secondary',
    primary: 'badge-soft badge-primary',
    success: 'badge-soft badge-success',
    neutral: 'badge-ghost',
};

export function TypeBadge({ tone, children, className }: { tone: string | null | undefined; children: ReactNode; className?: string }) {
    return (
        <span className={cn('badge badge-sm h-auto gap-1 py-0.5 font-medium whitespace-nowrap', TYPE_TONE[tone ?? 'neutral'] ?? TYPE_TONE.neutral, className)}>
            {children}
        </span>
    );
}
