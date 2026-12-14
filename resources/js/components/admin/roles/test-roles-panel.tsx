import InputError from '@/components/input-error';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router, usePage } from '@inertiajs/react';
import { FlaskConical, LogIn, Trash2, TriangleAlert, UserPlus } from 'lucide-react';
import { useRef, useState } from 'react';

export interface TestRole {
    role: string;
    label: string;
    user_id: number | null;
    name: string | null;
}

type Confirming = 'create' | 'delete' | null;

/**
 * Kyle, 2026-12-14: the Test Roles panel on Roles & Permissions. Shown only
 * when the server sends it (non-live servers, ICT Super Admin). One line per
 * role with an Act As button (the existing admin.users.switch), Create Test
 * Accounts at the top and Delete Test Accounts at the end. Both ask first;
 * the server checks everything again.
 */
export function TestRolesPanel({ roles }: { roles: TestRole[] }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [confirming, setConfirming] = useState<Confirming>(null);
    const [busy, setBusy] = useState(false);
    const cancelRef = useRef<HTMLButtonElement>(null);
    const created = roles.filter((r) => r.user_id !== null).length;

    const run = () => {
        const options = {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setConfirming(null);
            },
        };
        if (confirming === 'create') router.post(route('admin.roles.test-accounts.store'), {}, options);
        if (confirming === 'delete') router.delete(route('admin.roles.test-accounts.destroy'), options);
    };

    return (
        <section aria-labelledby="test-roles-heading" className="card bg-base-100 border-base-300 border">
            <div className="card-body gap-3 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id="test-roles-heading" className="card-title text-base capitalize">
                            <FlaskConical className="size-5" aria-hidden="true" />
                            Test Roles
                        </h2>
                        <p className="text-base-content/70 text-sm">
                            For testing before go-live. Act As a test account to work as that role; this server only, never on the live system.
                        </p>
                    </div>
                    <button type="button" className="btn btn-sm capitalize" onClick={() => setConfirming('create')}>
                        <UserPlus className="size-4" aria-hidden="true" />
                        Create Test Accounts
                    </button>
                </div>

                <InputError message={errors.test_accounts} role="alert" />

                <ul className="list border-base-300 rounded-box border">
                    {roles.map((r) => (
                        <li key={r.role} className="list-row items-center py-2">
                            <span className="text-sm font-medium capitalize">{r.label}</span>
                            <span className="text-base-content/70 text-sm">{r.name ?? 'No test account yet'}</span>
                            {r.user_id !== null ? (
                                <button
                                    type="button"
                                    className="btn btn-sm capitalize"
                                    onClick={() => router.post(route('admin.users.switch', r.user_id as number))}
                                    aria-label={`Act as ${r.name}`}
                                >
                                    <LogIn className="size-4" aria-hidden="true" />
                                    Act As
                                </button>
                            ) : (
                                <span className="badge badge-ghost badge-sm capitalize">Not Created</span>
                            )}
                        </li>
                    ))}
                </ul>

                {created > 0 && (
                    <div className="card-actions justify-end">
                        <button type="button" className="btn btn-sm btn-soft btn-error capitalize" onClick={() => setConfirming('delete')}>
                            <Trash2 className="size-4" aria-hidden="true" />
                            Delete Test Accounts
                        </button>
                    </div>
                )}
            </div>

            <Dialog open={confirming !== null} onOpenChange={(open) => !open && !busy && setConfirming(null)}>
                <DialogContent
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        cancelRef.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle className="capitalize">
                            {confirming === 'delete' ? 'Delete Test Accounts?' : 'Create Test Accounts?'}
                        </DialogTitle>
                        <DialogDescription>
                            {confirming === 'delete'
                                ? 'This deletes the test accounts and every case, message and history entry they made, including their audit log entries. Real accounts and their records are not touched.'
                                : 'This adds a test account for every role that does not have one yet, plus a Test Vendor user. Nobody is emailed.'}
                        </DialogDescription>
                    </DialogHeader>

                    {confirming === 'delete' && (
                        <div role="alert" className="alert alert-soft alert-error items-start text-sm">
                            <TriangleAlert className="size-5" aria-hidden="true" />
                            <span>This cannot be undone.</span>
                        </div>
                    )}

                    <DialogFooter className="gap-2">
                        <button ref={cancelRef} type="button" className="btn btn-sm capitalize" onClick={() => setConfirming(null)} disabled={busy}>
                            Cancel
                        </button>
                        <button
                            type="button"
                            className={confirming === 'delete' ? 'btn btn-error btn-sm capitalize' : 'btn btn-primary btn-sm capitalize'}
                            onClick={run}
                            disabled={busy}
                            aria-busy={busy || undefined}
                        >
                            {busy ? 'Working…' : confirming === 'delete' ? 'Delete Test Accounts' : 'Create Test Accounts'}
                        </button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>
    );
}
