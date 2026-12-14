import InputError from '@/components/input-error';
import { CodeInput } from '@/components/two-factor/code-input';
import AuthLayout from '@/layouts/auth-layout';
import { Head, Link, useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { FormEventHandler } from 'react';

/**
 * The sign-in's second step for the ICT Super Admin (Blueprint
 * pages/two-factor-challenge, in the sign-in card): the 6-digit code from
 * their authenticator app. Kyle, 2026-12-14: no recovery codes; a lost phone
 * is reset by another ICT Super Admin. Fortify checks the code and answers
 * wrong codes inline; the buttons end the form (Back to Sign In first,
 * Verify last).
 */
export default function TwoFactorChallenge() {
    const { data, setData, post, processing, errors, reset } = useForm({ code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('two-factor.login.store'), {
            onFinish: () => reset(),
        });
    };

    return (
        <AuthLayout
            title="Enter Your Authentication Code"
            description="Open the authenticator app on your phone and enter the 6-digit code it shows for this account."
        >
            <Head title="Two-Factor Authentication" />

            <form onSubmit={submit} noValidate>
                <fieldset className="fieldset gap-2 py-0" disabled={processing}>
                    <label htmlFor="code" className="label text-base-content text-sm font-medium capitalize">
                        6-Digit Code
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
                            The code changes every 30 seconds. If it is rejected, wait for the next one. Lost your phone? Ask another ICT Super Admin
                            to reset your MFA.
                        </p>
                    )}
                </fieldset>

                <div className="border-base-300 mt-6 flex items-center justify-end gap-2 border-t pt-4">
                    <Link href={route('login')} className="btn btn-sm btn-ghost capitalize">
                        Back to Sign In
                    </Link>
                    <button type="submit" disabled={processing} aria-busy={processing || undefined} className="btn btn-primary btn-sm capitalize">
                        {processing ? (
                            <span className="loading loading-spinner loading-xs" aria-hidden="true" />
                        ) : (
                            <ShieldCheck className="size-4" aria-hidden="true" />
                        )}
                        Verify
                    </button>
                </div>
            </form>
        </AuthLayout>
    );
}
