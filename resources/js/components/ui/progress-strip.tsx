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
 * Kyle, 2026-12-09: the form's step bar. It shows WHERE THE USER IS on the
 * form, not what is complete (each section's state pill shows that). One row
 * of quiet links, "1. Request Type", in a white bordered bar; the current one
 * is a soft tinted pill (aria-current="step"). A section with something to fix
 * carries a small warning dot (and says so to screen readers). Kyle,
 * 2026-12-09: up to 13 steps fit with no scroll bar: the steps wrap onto a
 * second row when one row is full, and each row's steps share its width.
 * A label never breaks or truncates.
 * The items, their order and labels come from the server; nothing here knows
 * about completion or readiness.
 */
export function ProgressStrip({ items, label = 'Form progress' }: { items: ProgressItem[]; label?: string }) {
    const ref = useRef<HTMLElement>(null);
    const [current, choose] = useCurrentSection(
        items.map((item) => item.href),
        ref,
    );

    return (
        <nav ref={ref} aria-label={label} className="bg-base-100 border-accent rounded-box border p-1.5 shadow-sm">
            <ol className="flex flex-wrap items-center gap-1">
                {items.map((item, i) => {
                    const isCurrent = i === current;

                    return (
                        <li key={item.key} className="flex-auto">
                            <a
                                href={item.href}
                                onClick={() => choose(i)}
                                aria-current={isCurrent ? 'step' : undefined}
                                className={cn(
                                    'rounded-field focus-visible:outline-primary flex items-center justify-center gap-1.5 px-2.5 py-1.5 text-sm font-medium whitespace-nowrap outline-offset-2 focus-visible:outline-2 motion-safe:transition-colors',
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
