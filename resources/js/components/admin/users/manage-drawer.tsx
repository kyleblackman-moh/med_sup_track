import { StatusPill } from '@/components/ui/status-pill';
import { Link } from '@inertiajs/react';
import { ArrowRight, Trash2, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { type ManagedUser } from './types';
import { RoleForm } from './user-actions';
import { initials } from './user-table';

/**
 * Kyle, 2026-12-13: the Users list's Manage slide-over (design.md 6a: a
 * right-hand `modal modal-end` dialog). It holds Change Role, the same form
 * as the user page, and a link to that page for every other action. Its data
 * is the list page's `managed` prop (?manage=), so it is the server's.
 */
export function ManageDrawer({ managed, onClose }: { managed: ManagedUser | null; onClose: () => void }) {
    const ref = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        const dialog = ref.current;
        if (!dialog) return;
        if (managed && !dialog.open) dialog.showModal();
        if (!managed && dialog.open) dialog.close();
    }, [managed]);

    const user = managed?.user;

    return (
        <dialog ref={ref} className="modal modal-end" aria-labelledby="manage-user-title" onClose={() => managed && onClose()}>
            <div className="modal-box flex h-full max-h-none w-full max-w-md flex-col gap-4 rounded-none p-0">
                {user && managed && (
                    <>
                        <div className="border-base-300 flex items-start gap-3 border-b px-5 py-4">
                            <div className="avatar avatar-placeholder">
                                <div className="bg-base-300 text-base-content w-10 rounded-full">
                                    <span className="text-sm font-semibold" aria-hidden="true">
                                        {initials(user.name)}
                                    </span>
                                </div>
                            </div>
                            <div className="min-w-0 flex-1">
                                <h2 id="manage-user-title" className="truncate text-base font-semibold">
                                    {user.name}
                                </h2>
                                <p className="text-base-content/70 truncate font-mono text-xs">{user.email}</p>
                                <div className="mt-2 flex flex-wrap gap-1.5">
                                    <span className="badge badge-ghost badge-sm">{user.type}</span>
                                    <StatusPill label={user.status_label} tone={user.status_tone} />
                                    <StatusPill label={user.mfa_label} tone={user.mfa_tone} />
                                </div>
                            </div>
                            <form method="dialog">
                                <button type="submit" className="btn btn-ghost btn-sm btn-square" aria-label="Close">
                                    <X className="size-4" aria-hidden="true" />
                                </button>
                            </form>
                        </div>

                        <div className="min-h-0 flex-1 overflow-y-auto px-5">
                            {managed.change_role ? (
                                <RoleForm
                                    key={user.role_values.join('|')}
                                    user={user}
                                    options={managed.role_options}
                                    reasonMax={managed.reason_max}
                                    returnToList
                                />
                            ) : (
                                <p className="text-base-content/70 text-sm">
                                    You cannot change this user&apos;s roles. Their current roles: {user.role}.
                                </p>
                            )}
                        </div>

                        <div className="border-base-300 bg-base-200 flex justify-end gap-2 border-t px-5 py-3">
                            <form method="dialog">
                                <button type="submit" className="btn btn-ghost btn-sm capitalize">
                                    Close
                                </button>
                            </form>
                            {managed.can_erase && (
                                <Link
                                    href={route('admin.users.show', { user: user.id, delete: 1 })}
                                    className="btn btn-soft btn-error btn-sm capitalize"
                                >
                                    <Trash2 className="size-4" aria-hidden="true" />
                                    Delete Permanently
                                </Link>
                            )}
                            <Link href={route('admin.users.show', user.id)} className="btn btn-sm capitalize">
                                Open User Page
                                <ArrowRight className="size-4" aria-hidden="true" />
                            </Link>
                        </div>
                    </>
                )}
            </div>
            <form method="dialog" className="modal-backdrop">
                <button type="submit">close</button>
            </form>
        </dialog>
    );
}
