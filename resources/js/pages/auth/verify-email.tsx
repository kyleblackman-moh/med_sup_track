import { AuthSubmit } from '@/components/auth-fields';
import AuthLayout from '@/layouts/auth-layout';
import { Head, Link, useForm } from '@inertiajs/react';
import { CircleCheck, Send } from 'lucide-react';
import { FormEventHandler } from 'react';

export default function VerifyEmail({ status }: { status?: string }) {
    const { post, processing } = useForm({});

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('verification.send'));
    };

    return (
        <AuthLayout title="Verify Email" description="Please verify your email address by clicking on the link we just emailed to you.">
            <Head title="Email Verification" />

            {status === 'verification-link-sent' && (
                <div role="status" className="alert alert-success alert-soft mb-4 text-sm">
                    <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                    <span>A new verification link has been sent to your email address.</span>
                </div>
            )}

            <form onSubmit={submit}>
                <AuthSubmit label="Resend Verification Email" busyLabel="Sending…" busy={processing} icon={Send} />
            </form>

            <p className="border-base-300 mt-6 flex justify-center border-t pt-4">
                <Link href={route('logout')} method="post" as="button" className="btn btn-ghost btn-sm">
                    Sign Out
                </Link>
            </p>
        </AuthLayout>
    );
}
