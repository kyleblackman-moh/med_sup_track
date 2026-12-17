import { APP_BRAND, AppLogoMark } from '@/components/app-logo';
import InputError from '@/components/input-error';
import { SignInShell } from '@/layouts/auth/sign-in-shell';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowRight, CircleCheck, Eye, EyeOff, IdCard, LockKeyhole, Mail, Shield, ShieldCheck, Store } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

type LoginForm = {
    email: string;
    password: string;
};

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
    operational: boolean;
    photo: string | null;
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
export default function Login({ status, canResetPassword, operational, photo }: LoginProps) {
    const logo = usePage<SharedData>().props.brand?.logo;
    const [showPassword, setShowPassword] = useState(false);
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
        <SignInShell operational={operational} photo={photo} notice={AUDIENCES.find((a) => a.key === audience)?.notice}>
            <Head title="Sign in" />

            <div className="flex items-center justify-center gap-3">
                {logo ? (
                    <AppLogoMark className="size-10" />
                ) : (
                    <span aria-hidden="true" className="bg-primary text-primary-content grid size-9 shrink-0 place-items-center rounded-full">
                        <Shield className="size-4" />
                    </span>
                )}
                <p className="border-base-300 grid grow-0 border-l pl-3 text-xs leading-snug">
                    <span className="font-semibold">Government of the Republic of Trinidad &amp; Tobago</span>
                    <span className="text-sm">{APP_BRAND.descriptor}</span>
                </p>
            </div>

            <h1 className="font-display mt-5 text-center text-2xl font-bold capitalize">Sign In To Your Account</h1>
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

                <div className="mt-4 grid gap-1.5">
                    <label className={cn('input input-lg w-full text-base', errors.email && 'input-error')}>
                        <Mail className="size-4 shrink-0" aria-hidden="true" />
                        <span className="sr-only">Email</span>
                        <input
                            id="email"
                            name="email"
                            type="email"
                            required
                            autoFocus
                            autoComplete="username"
                            placeholder="Email"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            aria-invalid={errors.email ? true : undefined}
                            aria-describedby={errors.email ? 'email-error' : undefined}
                            className="grow"
                        />
                    </label>
                    <InputError id="email-error" message={errors.email} />
                </div>

                <div className="mt-4 grid gap-1.5">
                    <div className={cn('input input-lg w-full pr-1.5 text-base', errors.password && 'input-error')}>
                        <LockKeyhole className="size-4 shrink-0" aria-hidden="true" />
                        <label htmlFor="password" className="sr-only">
                            Password
                        </label>
                        <input
                            id="password"
                            name="password"
                            type={showPassword ? 'text' : 'password'}
                            required
                            autoComplete="current-password"
                            placeholder="Password"
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            aria-invalid={errors.password ? true : undefined}
                            aria-describedby={errors.password ? 'password-error' : undefined}
                            className="grow"
                        />
                        <button
                            type="button"
                            className="btn btn-ghost btn-sm btn-square"
                            aria-label={showPassword ? 'Hide password' : 'Show password'}
                            aria-pressed={showPassword}
                            aria-controls="password"
                            onClick={() => setShowPassword((shown) => !shown)}
                        >
                            {showPassword ? <EyeOff className="size-4" aria-hidden="true" /> : <Eye className="size-4" aria-hidden="true" />}
                        </button>
                    </div>
                    <InputError id="password-error" message={errors.password} />
                    {canResetPassword && (
                        <Link href={route('password.request')} className="link link-secondary justify-self-end text-sm">
                            Forgot your password?
                        </Link>
                    )}
                </div>

                <button type="submit" disabled={processing} aria-busy={processing} className="btn btn-primary btn-lg btn-block mt-5 text-base">
                    {processing && <span className="loading loading-spinner loading-sm" aria-hidden="true" />}
                    {processing ? 'Signing In…' : 'Sign In'}
                    {!processing && <ArrowRight className="size-4" aria-hidden="true" />}
                </button>
            </form>

            <p className="border-base-300 mt-6 flex items-center justify-center gap-2 border-t pt-4 text-xs">
                <ShieldCheck className="text-secondary size-4 shrink-0" aria-hidden="true" />A 6-digit verification code will be emailed after signing
                in.
            </p>
        </SignInShell>
    );
}
