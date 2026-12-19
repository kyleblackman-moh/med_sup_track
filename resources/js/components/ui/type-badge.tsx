import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';

/**
 * Kyle, 2026-12-09: the request type as a badge in its own colour, the same everywhere it shows (lists,
 * the dashboard, the request page and form). The tone comes from the server
 * (ProcurementTypeProfile::TONES); the colours are the request-type palette in resources/css/app.css.
 * A solid fill with white text, so a type never reads as a status pill (a tint with a dot). The type's
 * name is always the text, never the colour alone.
 */
export const TYPE_CLASSES: Record<string, string> = {
    emergency: 'bg-type-emergency border-type-emergency text-type-content',
    'tender-unable': 'bg-type-tender-unable border-type-tender-unable text-type-content',
    'emergency-tender-unable': 'bg-type-emergency-tender-unable border-type-emergency-tender-unable text-type-content', // Kyle, 2026-12-14
    'not-awarded': 'bg-type-not-awarded border-type-not-awarded text-type-content',
    // Kyle, 2026-12-16
    'emergency-not-awarded': 'bg-type-emergency-not-awarded border-type-emergency-not-awarded text-type-content',
    'unable-not-awarded': 'bg-type-unable-not-awarded border-type-unable-not-awarded text-type-content',
    'emergency-unable-not-awarded': 'bg-type-emergency-unable-not-awarded border-type-emergency-unable-not-awarded text-type-content',
    'ad-hoc-variation': 'bg-type-ad-hoc-variation border-type-ad-hoc-variation text-type-content',
    variation: 'bg-type-variation border-type-variation text-type-content',
    excess: 'bg-type-excess border-type-excess text-type-content',
    special: 'bg-type-special border-type-special text-type-content',
    'ad-hoc': 'bg-type-ad-hoc border-type-ad-hoc text-type-content',
    pharm: 'bg-type-pharm border-type-pharm text-type-content',
    'non-pharm': 'bg-type-non-pharm border-type-non-pharm text-type-content',
    unset: 'badge-outline text-base-content/70',
};

export function TypeBadge({ tone, children, className }: { tone: string | null | undefined; children: ReactNode; className?: string }) {
    return (
        <span
            className={cn(
                'badge badge-sm h-auto gap-1 py-0.5 font-semibold whitespace-nowrap',
                TYPE_CLASSES[tone ?? 'unset'] ?? TYPE_CLASSES.unset,
                className,
            )}
        >
            {children}
        </span>
    );
}
