import { cn } from '@/lib/utils';
import { useEffect, useState } from 'react';

/** Milliseconds per letter. */
const LETTER_MS = 55;

/** True when the user asked the system for less motion. */
function prefersReducedMotion(): boolean {
    return typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

interface TypewriterHeadingProps {
    /** The whole heading ("Good Morning, NIPDEC"). */
    text: string;
    className?: string;
}

/**
 * Kyle, 2026-12-07: the page's h1, typed out live one letter at a time with a
 * blinking cursor ("Good Morning, NIPDEC"). Screen readers get the whole text
 * at once; the typed letters are decoration. With reduced motion the text is
 * shown whole and the cursor does not blink. The full text is laid out
 * (invisible) under the typed text, so nothing moves while it types.
 */
export function TypewriterHeading({ text, className }: TypewriterHeadingProps) {
    const [shown, setShown] = useState(() => (prefersReducedMotion() ? text.length : 0));

    useEffect(() => {
        if (prefersReducedMotion()) {
            setShown(text.length);

            return;
        }
        setShown(0);
        const timer = window.setInterval(() => {
            setShown((count) => {
                if (count >= text.length) {
                    window.clearInterval(timer);

                    return count;
                }

                return count + 1;
            });
        }, LETTER_MS);

        return () => window.clearInterval(timer);
    }, [text]);

    return (
        <h1 className={cn('capitalize', className)}>
            <span className="sr-only">{text}</span>
            <span aria-hidden="true" className="grid">
                {/* The full text, invisible, holds the size; the typed text sits on top of it. */}
                <span className="invisible col-start-1 row-start-1">{text}</span>
                <span className="col-start-1 row-start-1">
                    {text.slice(0, shown)}
                    <span className="text-primary ms-0.5 font-light motion-safe:animate-pulse">|</span>
                </span>
            </span>
        </h1>
    );
}
