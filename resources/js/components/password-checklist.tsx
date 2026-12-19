import { Check, X } from 'lucide-react';

export interface PasswordRule {
    key: string;
    label: string;
    min?: number;
}

function passes(rule: PasswordRule, password: string): boolean {
    switch (rule.key) {
        case 'length':
            return [...password].length >= (rule.min ?? 0);
        case 'upper':
            return /\p{Lu}/u.test(password);
        case 'lower':
            return /\p{Ll}/u.test(password);
        case 'letter':
            return /\p{L}/u.test(password);
        case 'number':
            return /\p{N}/u.test(password);
        case 'symbol':
            return /[\p{Z}\p{S}\p{P}]/u.test(password);
        default:
            return false;
    }
}

interface Props {
    id: string;
    /** From the server (App\Support\PasswordPolicy), never hard-coded here. */
    rules: PasswordRule[];
    password: string;
    /** With a confirmation field: adds "Both passwords match". */
    confirmation?: string;
}

/**
 * Kyle, 2026-12-14: under a new-password field, each rule of the password
 * policy updates as the user types: a green tick when met, an ✗ when not.
 * Icon plus words ("met" / "not met" for screen readers), never colour alone.
 */
export function PasswordChecklist({ id, rules, password, confirmation }: Props) {
    const items = rules.map((rule) => ({ key: rule.key, label: rule.label, met: passes(rule, password) }));
    if (confirmation !== undefined) {
        items.push({ key: 'match', label: 'Both passwords match', met: password !== '' && password === confirmation });
    }

    return (
        <ul id={id} aria-label="Password requirements" className="grid gap-1 text-sm">
            {items.map((item) => (
                <li key={item.key} className={item.met ? 'text-success flex items-center gap-2' : 'text-base-content/70 flex items-center gap-2'}>
                    {item.met ? (
                        <Check className="text-success size-4 shrink-0" aria-hidden="true" />
                    ) : (
                        <X className="text-error size-4 shrink-0" aria-hidden="true" />
                    )}
                    <span>
                        {item.label}
                        <span className="sr-only">{item.met ? ': met' : ': not met'}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}
