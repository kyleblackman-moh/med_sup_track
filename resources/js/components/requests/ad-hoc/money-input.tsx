import { roundMoney, withDollar } from '@/lib/money';
import { type InputHTMLAttributes, useState } from 'react';

type MoneyInputProps = Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange' | 'type' | 'inputMode' | 'aria-label'> & {
    /** The field's accessible name ("Unit Cost, Supplier Row 1"); every cost field has one. */
    'aria-label': string;
    value: string;
    onChange: (value: string) => void;
};

/**
 * Kyle, 2026-12-09: a cost field. While it has focus it shows the amount as
 * typed; on leaving it rounds to two decimal places (lib/money.ts) and shows a
 * "$" in front ("$10.00"). The stored value has no "$".
 */
export function MoneyInput({ 'aria-label': ariaLabel, value, onChange, onFocus, onBlur, ...props }: MoneyInputProps) {
    const [editing, setEditing] = useState(false);

    return (
        <input
            {...props}
            aria-label={ariaLabel}
            type="text"
            inputMode="decimal"
            value={editing ? value : withDollar(value)}
            onFocus={(e) => {
                setEditing(true);
                onFocus?.(e);
            }}
            onChange={(e) => onChange(e.target.value.replace(/^\$\s*/, ''))}
            onBlur={(e) => {
                setEditing(false);
                const rounded = roundMoney(value);
                if (rounded !== value) {
                    onChange(rounded);
                }
                onBlur?.(e);
            }}
        />
    );
}
