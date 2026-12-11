import { type CSSProperties, Fragment } from 'react';

/**
 * Hours, minutes and seconds left (daisyUI countdown, which reads --value).
 * Hidden from screen readers, which would hear every second; the time it goes
 * is written beside it.
 */
export function SendCountdown({ seconds }: { seconds: number }) {
    const parts = { hours: Math.floor(seconds / 3600), minutes: Math.floor((seconds % 3600) / 60), seconds: seconds % 60 };

    return (
        <span className="countdown font-mono text-base font-semibold" aria-hidden="true">
            {Object.entries(parts).map(([unit, value]) => (
                <Fragment key={unit}>
                    {unit !== 'hours' && ':'}
                    <span style={{ '--value': value, '--digits': 2 } as CSSProperties}>{value}</span>
                </Fragment>
            ))}
        </span>
    );
}
