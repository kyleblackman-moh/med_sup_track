import { StatusPill } from '@/components/ui/status-pill';
import { TypeBadge } from '@/components/ui/type-badge';
import { type CaseHeroView } from '@/types/requests';
import { FileText } from 'lucide-react';
import { type ReactNode } from 'react';

/** One fact of the header's strip: a small capital label over its value. */
function MetaCell({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0 space-y-1 sm:px-5 sm:first:ps-0 sm:last:pe-0">
            <dt className="text-base-content/70 text-xs font-semibold tracking-wide uppercase">{label}</dt>
            <dd className="font-semibold">{children}</dd>
        </div>
    );
}

/**
 * V2-4 Stage B: the case hero (design.md section 7). Everything shown comes
 * from the server's `hero` prop (CaseHero::for): the heading (the drug and
 * DIN, else "New Request"), the reference, the type (or, while it is null,
 * the server's type_unset_label), the real status pill and the matching date
 * label. Display only. Kyle, 2026-12-09 (quiet header): a light teal badge
 * for the icon, and the type, status and date in a strip split by thin
 * vertical lines; no circles.
 */
export function CaseHero({ hero, eyebrow = 'Request' }: { hero: CaseHeroView; eyebrow?: string }) {
    return (
        <section aria-label="Request overview" className="card bg-base-100 border-accent min-w-0 border px-5 py-4 shadow-sm md:px-6">
            <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                {/* Kyle, 2026-11-26: the heading keeps room for whole words (a long drug name broke mid-word). */}
                <div className="flex min-w-0 items-center gap-4">
                    <span
                        aria-hidden="true"
                        className="bg-secondary/10 text-secondary rounded-field flex size-11 shrink-0 items-center justify-center"
                    >
                        <FileText className="size-5" />
                    </span>
                    <div className="min-w-0 space-y-0.5">
                        <p className="text-base-content/70 text-xs font-semibold tracking-wide uppercase">{eyebrow}</p>
                        <h1 className="font-display text-2xl leading-tight font-semibold text-balance break-words">{hero.heading}</h1>
                        {hero.reference && <p className="text-base-content/70 font-mono text-sm tabular-nums">{hero.reference}</p>}
                    </div>
                </div>

                <dl className="sm:divide-accent grid min-w-0 gap-3 sm:flex sm:flex-wrap sm:items-center sm:divide-x">
                    <MetaCell label="Request Type">
                        {/* Kyle, 2026-12-09: the type in its own colour, as in the lists. */}
                        {hero.type ? (
                            <TypeBadge tone={hero.type.tone}>{hero.type.label}</TypeBadge>
                        ) : (
                            <span className="text-base-content/70 font-medium">{hero.type_unset_label}</span>
                        )}
                    </MetaCell>
                    <MetaCell label="Status">
                        <StatusPill label={hero.status_label} tone={hero.status_tone} resubmitted={hero.resubmitted} />
                    </MetaCell>
                    <MetaCell label={hero.date.label}>
                        <span className="tabular-nums">{hero.date.value}</span>
                    </MetaCell>
                </dl>
            </div>
        </section>
    );
}
