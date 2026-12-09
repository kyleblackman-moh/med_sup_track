import { cn } from '@/lib/utils';
import { useEffect, useRef, useState } from 'react';

export interface ProgressItem {
    key: string;
    label: string;
    /** The section's anchor, for example "#section-stock". */
    href: string;
    /** The marker text; defaults to the position in the list. */
    number?: number;
    /** v0.4: the section has something to fix (from the server's issues); a small error dot on its marker. */
    problem?: boolean;
}

/** The application header's height (design.md section 5). */
const HEADER_HEIGHT = 72;

/** How far below the strip's bottom edge (or the header) a section's top must pass to become current. */
const LINE_OFFSET = 48;

/**
 * V2-4b: which section the user is at, as local UI state (no storage). A
 * section is current once its top has passed the line just under the header
 * and the sticky strip; at the bottom of the page the last section is current;
 * with no scroll the first one is. A small rAF-throttled scroll handler, so an
 * anchor jump (a marker click) updates the strip when the page lands.
 */
function useCurrentSection(hrefs: string[], strip: React.RefObject<HTMLElement | null>): number {
    const [current, setCurrent] = useState(0);
    const key = hrefs.join('|');

    useEffect(() => {
        const ids = key === '' ? [] : key.split('|').map((href) => href.replace(/^#/, ''));
        let frame = 0;

        const measure = () => {
            frame = 0;
            const root = document.documentElement;
            if (ids.length === 0) {
                return;
            }
            if (window.scrollY > 0 && window.innerHeight + window.scrollY >= root.scrollHeight - 2) {
                setCurrent(ids.length - 1);

                return;
            }
            const line = Math.max(strip.current?.getBoundingClientRect().bottom ?? 0, HEADER_HEIGHT) + LINE_OFFSET;
            let index = 0;
            ids.forEach((id, i) => {
                const top = document.getElementById(id)?.getBoundingClientRect().top;
                if (top !== undefined && top <= line) {
                    index = i;
                }
            });
            setCurrent(index);
        };

        const schedule = () => {
            if (frame === 0) {
                frame = window.requestAnimationFrame(measure);
            }
        };

        measure();
        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);
        window.addEventListener('hashchange', schedule);

        return () => {
            window.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            window.removeEventListener('hashchange', schedule);
            if (frame !== 0) {
                window.cancelAnimationFrame(frame);
            }
        };
    }, [key, strip]);

    return Math.min(current, Math.max(hrefs.length - 1, 0));
}

/**
 * Kyle, 2026-12-09: the form's step bar. It shows WHERE THE USER IS on the
 * form, not what is complete (each section's state pill shows that). One row
 * of quiet links, "1. Request Type", in a white bordered bar; the current one
 * is a soft tinted pill (aria-current="step"). A section with something to fix
 * carries a small warning dot (and says so to screen readers). With many
 * sections the row scrolls inside the bar; labels never wrap or truncate.
 * The items, their order and labels come from the server; nothing here knows
 * about completion or readiness.
 */
export function ProgressStrip({ items, label = 'Form progress' }: { items: ProgressItem[]; label?: string }) {
    const ref = useRef<HTMLElement>(null);
    const current = useCurrentSection(
        items.map((item) => item.href),
        ref,
    );

    return (
        <nav ref={ref} aria-label={label} className="bg-base-100 border-accent rounded-box max-w-full overflow-x-auto border p-1.5 shadow-sm">
            <ol className="flex min-w-max items-center justify-between gap-1">
                {items.map((item, i) => {
                    const isCurrent = i === current;

                    return (
                        <li key={item.key} className="min-w-0">
                            <a
                                href={item.href}
                                aria-current={isCurrent ? 'step' : undefined}
                                className={cn(
                                    'rounded-field focus-visible:outline-primary flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium whitespace-nowrap outline-offset-2 focus-visible:outline-2 motion-safe:transition-colors',
                                    isCurrent ? 'bg-secondary/10 text-secondary font-semibold' : 'text-base-content/70 hover:bg-base-200 hover:text-base-content',
                                )}
                            >
                                <span className="tabular-nums">{item.number ?? i + 1}.</span>
                                <span>{item.label}</span>
                                {item.problem && <span aria-hidden="true" className="status status-warning" />}
                                {isCurrent && <span className="sr-only">, current section</span>}
                                {item.problem && <span className="sr-only">, has items to fix</span>}
                            </a>
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
