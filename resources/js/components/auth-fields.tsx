import InputError from '@/components/input-error';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ArrowLeft, Eye, EyeOff, LockKeyhole, Mail, type LucideIcon } from 'lucide-react';
import { useState, type InputHTMLAttributes } from 'react';

/**
 * The fields and buttons of the account pages' card (Kyle's design,
 * 2026-12-17), shared by sign in, forgot, reset and confirm password.
 */

interface FieldProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'id' | 'type' | 'onChange' | 'placeholder'> {
    id: string;
    label: string;
    error?: string;
    /** Ids of any help text under the field. */
    describedBy?: string;
    onValue?: (value: string) => void;
}

const describe = (id: string, error?: string, describedBy?: string) => cn(error && `${id}-error`, describedBy) || undefined;

/** An email address, with its icon; the label shows as the placeholder and is read out. */
export function EmailField({ id, label, error, describedBy, onValue, ...props }: FieldProps) {
    return (
        <div className="grid gap-1.5">
            <div className={cn('input input-lg w-full text-base', error && 'input-error', props.readOnly && 'bg-base-200')}>
                <Mail className="size-4 shrink-0" aria-hidden="true" />
                <input
                    {...props}
                    id={id}
                    name={id}
                    type="email"
                    required
                    placeholder={label}
                    aria-label={label}
                    onChange={(e) => onValue?.(e.target.value)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={describe(id, error, describedBy)}
                    className="grow"
                />
            </div>
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

/** A password, with its icon and a show / hide button. */
export function PasswordField({ id, label, error, describedBy, onValue, ...props }: FieldProps) {
    const [shown, setShown] = useState(false);
    const what = label.toLowerCase();

    return (
        <div className="grid gap-1.5">
            <div className={cn('input input-lg w-full pr-1.5 text-base', error && 'input-error')}>
                <LockKeyhole className="size-4 shrink-0" aria-hidden="true" />
                <input
                    {...props}
                    id={id}
                    name={id}
                    type={shown ? 'text' : 'password'}
                    required
                    placeholder={label}
                    aria-label={label}
                    onChange={(e) => onValue?.(e.target.value)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={describe(id, error, describedBy)}
                    className="grow"
                />
                <button
                    type="button"
                    className="btn btn-ghost btn-sm btn-square"
                    aria-label={shown ? `Hide ${what}` : `Show ${what}`}
                    aria-pressed={shown}
                    aria-controls={id}
                    onClick={() => setShown((now) => !now)}
                >
                    {shown ? <EyeOff className="size-4" aria-hidden="true" /> : <Eye className="size-4" aria-hidden="true" />}
                </button>
            </div>
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

/** The card's one full-width button, with a spinner and other words while it works. */
export function AuthSubmit({
    label,
    busyLabel,
    busy,
    disabled,
    icon: Icon,
    iconLast = false,
}: {
    label: string;
    busyLabel: string;
    busy: boolean;
    disabled?: boolean;
    icon: LucideIcon;
    iconLast?: boolean;
}) {
    const mark = <Icon className="size-4" aria-hidden="true" />;

    return (
        <button type="submit" disabled={busy || disabled} aria-busy={busy} className="btn btn-primary btn-lg btn-block text-base">
            {busy ? <span className="loading loading-spinner loading-sm" aria-hidden="true" /> : !iconLast && mark}
            {busy ? busyLabel : label}
            {!busy && iconLast && mark}
        </button>
    );
}

/** The way back, under the card's rule. */
export function BackToSignIn() {
    return (
        <p className="border-base-300 mt-6 flex justify-center border-t pt-4">
            <Link href={route('login')} className="btn btn-ghost btn-sm">
                <ArrowLeft className="size-4" aria-hidden="true" />
                Back To Sign-In
            </Link>
        </p>
    );
}
