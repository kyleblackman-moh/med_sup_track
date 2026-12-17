import { AuthSubmit, BackToSignIn, EmailField } from '@/components/auth-fields';
import AuthLayout from '@/layouts/auth-layout';
import { Head, useForm } from '@inertiajs/react';
import { CircleCheck, Send } from 'lucide-react';
import { FormEventHandler } from 'react';

export default function ForgotPassword({ status }: { status?: string }) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('password.email'));
    };

    return (
        <AuthLayout title="Forgot Your Password?" description="Enter your email and we will send you a link to reset it.">
            <Head title="Forgot Password" />

            {status && (
                <div role="status" className="alert alert-success alert-soft mb-4 text-sm">
                    <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                    <span>{status}</span>
                </div>
            )}

            <form className="grid gap-5" onSubmit={submit} noValidate>
                <EmailField
                    id="email"
                    label="Email"
                    autoComplete="username"
                    autoFocus
                    value={data.email}
                    onValue={(v) => setData('email', v)}
                    error={errors.email}
                />
                <AuthSubmit label="Email Password Reset Link" busyLabel="Sending…" busy={processing} icon={Send} />
            </form>

            <BackToSignIn />
        </AuthLayout>
    );
}
