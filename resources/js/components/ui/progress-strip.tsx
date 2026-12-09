import { cn } from '@/lib/utils';
import { Check } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

export interface ProgressItem {
    key: string;
    label: string;
    /** The section's anchor, for example "#section-stock". */
    href: string;
    /** Kyle, 2026-12-09: the one- or two-word name shown in the bar ("Type"); the full label is read out with it. */
    short?: string;
    /** The marker text; defaults to the position in the list. */
    number?: number;
    /** Kyle, 2026-12-09: the section is complete (the server's state from the last save): a green check. */
    done?: boolean;
}

/** Kyle, 2026-12-09: the counter at the end of the bar, "2 / 6 Done": the required sections that are complete. */
export interface ProgressCount {
    done: number;
    total: number;
}

/** The application header's height (design.md section 5). */
const HEADER_HEIGHT = 72;

/** A little room below the anchor line, so a section that has just landed there counts as current. */
const LINE_OFFSET = 24;

/** Events that mean the user is scrolling by hand, so a clicked step stops holding the highlight. */
const USER_SCROLL = ['wheel', 'touchstart', 'keydown', 'pointerdown'] as const;

/**
 * V2-4b: which section the user is at, as local UI state (no storage). A
 * section is current once its top has reached the line where an anchor jump
 * lands it: the page's scroll-padding-top (app.css, which clears the sticky
 * strip), or the strip's bottom edge if that is lower. At the bottom of the
 * page the last section is current; with no scroll the first one is.
 * Kyle, 2026-12-09: a clicked step is current straight away and stays so
 * until the user scrolls by hand, even when the page cannot scroll far enough
 * to bring that section up to the line (short sections near the end).
 */
function useCurrentSection(hrefs: string[], strip: React.RefObject<HTMLElement | null>): [number, (index: number) => void] {
    const [current, setCurrent] = useState(0);
    const pinned = useRef<number | null>(null);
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
            if (pinned.current !== null) {
                setCurrent(pinned.current);

                return;
            }
            if (window.scrollY > 0 && window.innerHeight + window.scrollY >= root.scrollHeight - 2) {
                setCurrent(ids.length - 1);

                return;
            }
            const padding = parseFloat(window.getComputedStyle(root).scrollPaddingTop) || 0;
            const line = Math.max(padding, strip.current?.getBoundingClientRect().bottom ?? 0, HEADER_HEIGHT) + LINE_OFFSET;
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

        const release = () => {
            pinned.current = null;
        };

        measure();
        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);
        window.addEventListener('hashchange', schedule);
        USER_SCROLL.forEach((name) => window.addEventListener(name, release, { passive: true, capture: true }));

        return () => {
            window.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            window.removeEventListener('hashchange', schedule);
            USER_SCROLL.forEach((name) => window.removeEventListener(name, release, { capture: true }));
            if (frame !== 0) {
                window.cancelAnimationFrame(frame);
            }
        };
    }, [key, strip]);

    const choose = (index: number) => {
        pinned.current = index;
        setCurrent(index);
    };

    return [Math.min(current, Math.max(hrefs.length - 1, 0)), choose];
}

/**
 * Kyle, 2026-12-09: the form's step bar. One row of short steps ("1. Type",
 * "2. Item"), tightly spaced, in a white bordered bar. Only the current step
 * is a soft teal pill (aria-current="step"); the others are muted text, and a
 * complete one carries a green check. Problems are not marked here (the error
 * summary and each section show them). A single counter pill on the right,
 * "2 / 6 Done", sums up the required sections. If a form ever has more steps
 * than one row holds, they wrap rather than scroll; a label never truncates.
 */
export function ProgressStrip({ items, count, label = 'Form progress' }: { items: ProgressItem[]; count?: ProgressCount; label?: string }) {
    const ref = useRef<HTMLElement>(null);
    const [current, choose] = useCurrentSection(
        items.map((item) => item.href),
        ref,
    );

    return (
        <nav ref={ref} aria-label={label} className="bg-base-100 border-accent rounded-box flex items-center gap-2 border p-1.5 shadow-sm">
            <ol className="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-0.5">
                {items.map((item, i) => {
                    const isCurrent = i === current;

                    return (
                        <li key={item.key}>
                            <a
                                href={item.href}
                                title={item.label}
                                onClick={() => choose(i)}
                                aria-current={isCurrent ? 'step' : undefined}
                                className={cn(
                                    'rounded-field focus-visible:outline-primary flex items-center gap-1 px-2 py-1.5 text-sm font-medium whitespace-nowrap capitalize outline-offset-2 focus-visible:outline-2 motion-safe:transition-colors',
                                    isCurrent ? 'bg-secondary/10 text-secondary font-semibold' : 'text-base-content/60 hover:bg-base-200 hover:text-base-content',
                                )}
                            >
                                {item.done && !isCurrent ? (
                                    <Check aria-hidden="true" className="text-success size-3.5 shrink-0" strokeWidth={3} />
                                ) : null}
                                <span className="tabular-nums">{item.number ?? i + 1}.</span>
                                <span aria-hidden={item.short ? true : undefined}>{item.short ?? item.label}</span>
                                {item.short && <span className="sr-only">{item.label}</span>}
                                {isCurrent && <span className="sr-only">, current section</span>}
                                {item.done && <span className="sr-only">, complete</span>}
                            </a>
                        </li>
                    );
                })}
            </ol>
            {count && (
                <span className="badge badge-ghost shrink-0 tabular-nums capitalize">
                    {count.done} / {count.total} Done
                    <span className="sr-only"> (required sections complete)</span>
                </span>
            )}
        </nav>
    );
}
