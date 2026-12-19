import { AuthSubmit, BackToSignIn, EmailField, PasswordField } from '@/components/auth-fields';
import { PasswordChecklist, type PasswordRule } from '@/components/password-checklist';
import AuthLayout from '@/layouts/auth-layout';
import { Head, useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { FormEventHandler } from 'react';

interface ResetPasswordProps {
    token: string;
    email: string;
    password_rules: PasswordRule[];
}

type ResetPasswordForm = {
    token: string;
    email: string;
    password: string;
    password_confirmation: string;
};

export default function ResetPassword({ token, email, password_rules: passwordRules }: ResetPasswordProps) {
    const { data, setData, post, processing, errors, reset } = useForm<ResetPasswordForm>({
        token: token,
        email: email,
        password: '',
        password_confirmation: '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('password.store'), {
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Reset Password" description="Please enter your new password below">
            <Head title="Reset Password" />

            <form className="grid gap-4" onSubmit={submit} noValidate>
                <EmailField id="email" label="Email" autoComplete="username" value={data.email} readOnly error={errors.email} />
                <div className="grid gap-2">
                    <PasswordField
                        id="password"
                        label="New Password"
                        autoComplete="new-password"
                        autoFocus
                        value={data.password}
                        onValue={(v) => setData('password', v)}
                        error={errors.password}
                        describedBy="password-rules"
                    />
                    <PasswordChecklist id="password-rules" rules={passwordRules} password={data.password} confirmation={data.password_confirmation} />
                </div>
                <PasswordField
                    id="password_confirmation"
                    label="Confirm Password"
                    autoComplete="new-password"
                    value={data.password_confirmation}
                    onValue={(v) => setData('password_confirmation', v)}
                    error={errors.password_confirmation}
                />
                <AuthSubmit label="Reset Password" busyLabel="Saving…" busy={processing} icon={KeyRound} />
            </form>

            <BackToSignIn />
        </AuthLayout>
    );
}
