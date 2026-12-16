import { EmptyState } from '@/components/ui/empty-state';
import { type VendorHistoryEntry } from '@/types/requests';
import { CircleDot } from 'lucide-react';

/**
 * Kyle, 2026-12-16: the vendor's History tab. What the vendor's own
 * organisation did on this request, newest first, in the server's words
 * (VendorHistory: a view on the audit log). The Ministry's actions are not
 * here; Progress shows those as milestones. The same daisyUI timeline as the
 * staff History tab (CaseTimeline).
 */
export function VendorHistory({ entries }: { entries: VendorHistoryEntry[] }) {
    return (
        <section aria-label="History" className="card card-border border-base-300 bg-base-100 min-w-0">
            {entries.length === 0 ? (
                <EmptyState message="Nothing recorded yet. What your organisation does on this request will show here." />
            ) : (
                <div className="card-body min-w-0 p-4">
                    <p className="text-base-content/70 text-sm capitalize">Your Organisation&apos;s Actions, Most Recent First</p>
                    <ol className="timeline timeline-vertical timeline-compact timeline-snap-icon">
                        {entries.map((e, i) => (
                            <li key={e.id}>
                                {i > 0 && <hr className="bg-base-300" />}
                                <div className="timeline-middle">
                                    <CircleDot className="text-primary size-4" aria-hidden="true" />
                                </div>
                                <div className="timeline-end mb-4 min-w-0 text-sm">
                                    <p className="wrap-break-word font-medium">
                                        {e.label}
                                        {e.detail && <span className="text-base-content/70 font-normal"> – {e.detail}</span>}
                                        {e.count > 1 && <span className="text-base-content/70 font-normal"> ({e.count} times)</span>}
                                    </p>
                                    <p className="text-base-content/70 wrap-break-word">
                                        <time dateTime={e.at} className="tabular-nums">
                                            {e.at_label}
                                        </time>{' '}
                                        · {e.actor}
                                    </p>
                                </div>
                                {i < entries.length - 1 && <hr className="bg-base-300" />}
                            </li>
                        ))}
                    </ol>
                </div>
            )}
        </section>
    );
}
