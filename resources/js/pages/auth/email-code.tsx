import InputError from '@/components/input-error';
import { CodeInput } from '@/components/two-factor/code-input';
import AuthLayout from '@/layouts/auth-layout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { CircleAlert, CircleCheck, MailCheck, RefreshCw } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';

interface Props {
    /** Masked by the server ("k•••@health.gov.tt"). */
    email: string;
    /** How long a code works (mfa.email_code_minutes). */
    minutes: number;
    /** Seconds until Send A New Code is allowed (0: now). */
    resend_wait: number;
    /** Whether the last code email went out. */
    sent: boolean;
    status: string | null;
}

/**
 * Kyle, 2026-12-14: the sign-in's second step for everyone but the ICT Super
 * Admin: the 6-digit code emailed after the password. Same sign-in card and
 * code field as the authenticator step; the buttons end the form (Back To
 * Sign-In first, Verify last). The code itself never reaches this page.
 */
export default function EmailCode({ email, minutes, resend_wait: resendWait, sent, status }: Props) {
    const { data, setData, post, processing, errors, reset } = useForm({ code: '' });
    const [wait, setWait] = useState(resendWait);
    const [resending, setResending] = useState(false);

    useEffect(() => setWait(resendWait), [resendWait]);
    useEffect(() => {
        if (wait <= 0) return;
        const timer = window.setTimeout(() => setWait((w) => w - 1), 1000);
        return () => window.clearTimeout(timer);
    }, [wait]);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('login.email-code.store'), { onFinish: () => reset() });
    };

    const resend = () => {
        router.post(route('login.email-code.resend'), {}, { onStart: () => setResending(true), onFinish: () => setResending(false) });
    };

    return (
        <AuthLayout title="Check Your Email" description={`We sent a 6-digit code to ${email}. It works once and expires in ${minutes} minutes.`}>
            <Head title="Check Your Email" />

            {!sent && (
                <div role="alert" className="alert alert-soft alert-error mb-4 items-start text-sm">
                    <CircleAlert className="size-4 shrink-0" aria-hidden="true" />
                    <span>We couldn&apos;t send your code. Try Send A New Code, or contact ICT.</span>
                </div>
            )}
            {sent && status && (
                <div role="status" className="alert alert-soft alert-success mb-4 items-start text-sm">
                    <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                    <span>{status}</span>
                </div>
            )}

            <form onSubmit={submit} noValidate>
                <fieldset className="fieldset gap-2 py-0" disabled={processing}>
                    <label htmlFor="code" className="label text-base-content text-sm font-medium capitalize">
                        Sign-In Code
                    </label>
                    <CodeInput
                        id="code"
                        value={data.code}
                        onChange={(value) => setData('code', value)}
                        invalid={!!errors.code}
                        describedBy={errors.code ? 'code-error' : 'code-hint'}
                        autoFocus
                    />
                    {errors.code ? (
                        <InputError id="code-error" message={errors.code} />
                    ) : (
                        <p id="code-hint" className="text-helper text-base-content/70">
                            Check your inbox and junk folder for an email titled &ldquo;Your Sign-In Code&rdquo;.
                        </p>
                    )}

                    <button
                        type="button"
                        className="btn btn-ghost btn-sm mt-2 self-start capitalize"
                        onClick={resend}
                        disabled={wait > 0 || resending}
                        aria-busy={resending || undefined}
                    >
                        {resending ? (
                            <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                        ) : (
                            <RefreshCw className="size-4" aria-hidden="true" />
                        )}
                        {wait > 0 ? `Send A New Code In ${wait}s` : 'Send A New Code'}
                    </button>
                </fieldset>

                <div className="border-base-300 mt-6 flex items-center justify-end gap-2 border-t pt-4">
                    <Link href={route('login')} className="btn btn-sm btn-ghost capitalize">
                        Back To Sign-In
                    </Link>
                    <button
                        type="submit"
                        disabled={processing || data.code.length < 6}
                        aria-busy={processing || undefined}
                        className="btn btn-primary btn-sm capitalize"
                    >
                        {processing ? (
                            <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                        ) : (
                            <MailCheck className="size-4" aria-hidden="true" />
                        )}
                        Verify And Sign In
                    </button>
                </div>
            </form>
        </AuthLayout>
    );
}
