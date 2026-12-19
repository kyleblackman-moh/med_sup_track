import { AuthSubmit, PasswordField } from '@/components/auth-fields';
import AuthLayout from '@/layouts/auth-layout';
import { Head, useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { FormEventHandler } from 'react';

export default function ConfirmPassword() {
    const { data, setData, post, processing, errors, reset } = useForm({ password: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('password.confirm'), { onFinish: () => reset('password') });
    };

    return (
        <AuthLayout
            title="Confirm Your Password"
            description="This is a secure area of the application. Please confirm your password before continuing."
        >
            <Head title="Confirm Password" />

            <form className="grid gap-5" onSubmit={submit} noValidate>
                <PasswordField
                    id="password"
                    label="Password"
                    autoComplete="current-password"
                    autoFocus
                    value={data.password}
                    onValue={(v) => setData('password', v)}
                    error={errors.password}
                />
                <AuthSubmit label="Confirm Password" busyLabel="Confirming…" busy={processing} icon={ShieldCheck} />
            </form>
        </AuthLayout>
    );
}
