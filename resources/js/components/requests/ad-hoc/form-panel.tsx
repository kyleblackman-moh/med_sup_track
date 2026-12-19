import { cn } from '@/lib/utils';
import { type FormSectionState, type FormSectionView, type SectionIssue } from '@/types/ad-hoc';
import { CircleAlert, CircleCheck, type LucideIcon, Minus } from 'lucide-react';
import { type ReactNode, useId } from 'react';

/** Visible state text beside the section title, so colour is never the only signal. */
const STATE_TEXT: Record<FormSectionState, string> = {
    complete: 'Complete',
    incomplete: 'Not complete',
    optional: 'Optional',
    blocked: 'Not available yet',
};

/**
 * Kyle, 2026-12-09: a quiet pill beside the section title (daisyUI badge): an
 * icon before the text (the text is the signal; the icon is aria-hidden).
 * Not Complete is a soft warning pill, never the error colour (that is for
 * the field itself).
 */
const STATE_BADGE: Record<FormSectionState, { icon: LucideIcon; badge: string }> = {
    complete: { icon: CircleCheck, badge: 'badge-soft badge-success' },
    incomplete: { icon: CircleAlert, badge: 'badge-soft badge-warning' },
    optional: { icon: Minus, badge: 'badge-ghost text-base-content/70' },
    blocked: { icon: CircleAlert, badge: 'badge-soft badge-warning' },
};

function StateBadge({ state, text }: { state: FormSectionState; text: string }) {
    const { icon: Icon, badge } = STATE_BADGE[state];

    return (
        <span className={cn('badge badge-sm shrink-0 gap-1 font-semibold capitalize', badge)}>
            <Icon aria-hidden="true" className="size-3.5 shrink-0" />
            {text}
        </span>
    );
}

interface FormPanelProps {
    section: FormSectionView;
    /** The server's issues for this section, shown only after Review and submit. */
    issues: SectionIssue[];
    children: ReactNode;
}

/**
 * V2-2: one section of the request form (never collapsible). The label,
 * state and note come from the server (the "form" prop). The anchor is
 * "section-<key>", the target of the step bar's links. Kyle, 2026-12-09:
 * the title ("8. Documents") sits above its white card with the state pill on
 * the right; no number disc and no shaded header band.
 */
export function FormPanel({ section, issues, children }: FormPanelProps) {
    const headingId = useId();
    const numbered = section.number !== undefined && section.number !== null;

    return (
        <section id={`section-${section.key}`} aria-labelledby={headingId} className="min-w-0 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                <div className="min-w-0">
                    <h2 id={headingId} className="font-display text-xl leading-tight font-semibold capitalize">
                        {numbered && <span className="tabular-nums">{section.number}. </span>}
                        {section.label}
                    </h2>
                    {issues.length > 0 && (
                        <p className="text-error text-sm">
                            {issues.length} {issues.length === 1 ? 'thing' : 'things'} to fix
                        </p>
                    )}
                </div>
                <StateBadge state={section.state} text={section.note ?? STATE_TEXT[section.state]} />
            </div>
            {/* Kyle, 2026-12-09: a teal top line anchors each section, a teal-tinted border separates it from
                the page, and a deeper shadow lifts it. */}
            <div className="card bg-base-100 border-secondary/30 border-t-secondary shadow-base-content/10 min-w-0 border border-t-4 shadow-md">
                <div className="card-body min-w-0 gap-4 p-4 md:p-6">
                    {issues.length > 0 && (
                        <ul className="text-error grid gap-1 text-sm" aria-label={`${section.label}: things to fix`}>
                            {issues.map((issue) => (
                                <li key={issue.key} className="flex min-w-0 items-start gap-1.5">
                                    <CircleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
                                    <span className="min-w-0 break-words">{issue.message}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {children}
                </div>
            </div>
        </section>
    );
}
