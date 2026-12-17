import { AuthSubmit, EmailField, PasswordField } from '@/components/auth-fields';
import { SignInShell } from '@/layouts/auth/sign-in-shell';
import { cn } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRight, CircleCheck, IdCard, ShieldCheck, Store } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

type LoginForm = {
    email: string;
    password: string;
};

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
}

type Audience = 'staff' | 'vendor';

/** The switcher only changes who to ask for an account: everyone signs in through the same form. */
const AUDIENCES = [
    { key: 'staff', label: 'Ministry Staff', icon: IdCard, notice: 'Staff accounts are set up by ICT. Contact ICT for one.' },
    {
        key: 'vendor',
        label: 'Authorised Vendor',
        icon: Store,
        notice: 'Vendor accounts are by invitation only. Contact the CMO’s office for one.',
    },
] as const;

/**
 * The sign-in page (Kyle's design, 2026-12-17): the split screen frame, and in
 * the card the Ministry's name, the title, the Staff / Vendor switcher, email,
 * password (show/hide), the recovery link, Sign In, and the code that follows.
 */
export default function Login({ status, canResetPassword }: LoginProps) {
    const [audience, setAudience] = useState<Audience>('staff');
    const { data, setData, post, processing, errors, reset } = useForm<LoginForm>({
        email: '',
        password: '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <SignInShell notice={AUDIENCES.find((a) => a.key === audience)?.notice}>
            <Head title="Sign in" />

            <h1 className="font-display text-center text-2xl font-bold capitalize">Sign In To Your Account</h1>
            <p className="text-base-content/70 mt-1 text-center text-sm">Enter your email and password below to sign in</p>

            {status && (
                <div role="status" className="alert alert-success alert-soft mt-6 text-sm">
                    <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                    <span>{status}</span>
                </div>
            )}

            <form className="mt-6" onSubmit={submit} noValidate>
                <div role="radiogroup" aria-label="Account type" className="tabs tabs-box border-base-300 grid grid-cols-2 border">
                    {AUDIENCES.map(({ key, label, icon: Icon }) => (
                        <label
                            key={key}
                            className={cn(
                                'tab text-base-content has-focus-visible:outline-primary gap-1.5 px-2 text-xs font-semibold has-focus-visible:outline-2 sm:text-sm',
                                audience === key && 'tab-active',
                            )}
                        >
                            <input type="radio" name="audience" value={key} checked={audience === key} onChange={() => setAudience(key)} />
                            <Icon className="hidden size-4 shrink-0 min-[26rem]:block" aria-hidden="true" />
                            {label}
                        </label>
                    ))}
                </div>

                <div className="mt-4 grid gap-4">
                    <EmailField
                        id="email"
                        label="Email"
                        autoComplete="username"
                        autoFocus
                        value={data.email}
                        onValue={(v) => setData('email', v)}
                        error={errors.email}
                    />
                    <PasswordField
                        id="password"
                        label="Password"
                        autoComplete="current-password"
                        value={data.password}
                        onValue={(v) => setData('password', v)}
                        error={errors.password}
                    />
                </div>
                {canResetPassword && (
                    <p className="mt-1.5 text-right">
                        <Link href={route('password.request')} className="link link-secondary text-sm">
                            Forgot your password?
                        </Link>
                    </p>
                )}

                <div className="mt-5">
                    <AuthSubmit label="Sign In" busyLabel="Signing In…" busy={processing} icon={ArrowRight} iconLast />
                </div>
            </form>

            <p className="border-base-300 mt-6 flex items-center justify-center gap-2 border-t pt-4 text-xs">
                <ShieldCheck className="text-secondary size-4 shrink-0" aria-hidden="true" />A 6-digit verification code will be emailed after signing
                in.
            </p>
        </SignInShell>
    );
}
