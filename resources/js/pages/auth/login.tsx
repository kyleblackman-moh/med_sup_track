import { AuthSubmit, EmailField, PasswordField } from '@/components/auth-fields';
import { SignInShell } from '@/layouts/auth/sign-in-shell';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRight, CircleCheck, ShieldCheck } from 'lucide-react';
import { FormEventHandler } from 'react';

type LoginForm = {
    email: string;
    password: string;
};

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
}

/**
 * The sign-in page (Kyle's design, 2026-12-17): the split screen frame, and in
 * the card the Ministry's name, the title, email, password (show/hide), the
 * recovery link, Login, and the code that follows. One form for everyone, staff
 * and vendors alike (Kyle, 2026-12-19).
 */
export default function Login({ status, canResetPassword }: LoginProps) {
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
        <SignInShell notice="Accounts are by invitation only. Need help? Contact ICT.">
            <Head title="Login" />

            <h1 className="font-display text-center text-2xl font-bold capitalize">Login</h1>
            <p className="text-base-content/70 mt-1 text-center text-sm">Enter your email and password below</p>

            {status && (
                <div role="status" className="alert alert-success alert-soft mt-6 text-sm">
                    <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                    <span>{status}</span>
                </div>
            )}

            <form className="mt-6" onSubmit={submit} noValidate>
                <div className="grid gap-4">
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
                    <AuthSubmit label="Login" busyLabel="Logging In…" busy={processing} icon={ArrowRight} iconLast />
                </div>
            </form>

            <p className="border-base-300 mt-6 flex items-center justify-center gap-2 border-t pt-4 text-xs">
                <ShieldCheck className="text-secondary size-4 shrink-0" aria-hidden="true" />A 6-digit verification code will be emailed after you log
                in.
            </p>
        </SignInShell>
    );
}
