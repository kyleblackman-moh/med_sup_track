import InputError from '@/components/input-error';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router, usePage } from '@inertiajs/react';
import { LoaderCircle, Trash2, TriangleAlert } from 'lucide-react';
import { useState } from 'react';

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * Kyle, 2026-12-14: delete the ticked accounts on the Users list, each with
 * every case they worked on and their audit log entries. Shown only when the
 * server sends bulk_erase (non-live servers); ICT Super Admins never get a
 * tick box, and DELETE admin/users checks everything again.
 */
export function BulkEraseBar({ selected, onClear }: { selected: number[]; onClear: () => void }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [open, setOpen] = useState(false);
    const [confirm, setConfirm] = useState('');
    const [busy, setBusy] = useState(false);
    const error = errors.ids ?? errors.user ?? Object.entries(errors).find(([key]) => key.startsWith('ids.'))?.[1];

    const close = () => {
        setOpen(false);
        setConfirm('');
    };

    const submit = () =>
        router.delete(route('admin.users.destroy-many'), {
            data: { ids: selected, confirm },
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: () => {
                close();
                onClear();
            },
        });

    if (selected.length === 0 && !error) return null;

    return (
        <>
            <div role="region" aria-label="Selected accounts" className="card bg-base-100 border-base-300 border">
                <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
                    <span className="text-sm font-medium capitalize tabular-nums" aria-live="polite">
                        {plural(selected.length, 'Account', 'Accounts')} Selected
                    </span>
                    <div className="flex gap-2">
                        <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={onClear} disabled={selected.length === 0}>
                            Clear Selection
                        </button>
                        <button
                            type="button"
                            className="btn btn-soft btn-error btn-sm capitalize"
                            onClick={() => setOpen(true)}
                            disabled={selected.length === 0}
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                            Delete Permanently
                        </button>
                    </div>
                </div>
                {error && (
                    <div className="px-4 pb-3">
                        <InputError message={error} />
                    </div>
                )}
            </div>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle className="capitalize">Delete {plural(selected.length, 'Account', 'Accounts')} Permanently?</DialogTitle>
                        <DialogDescription>
                            Each account is deleted with every case it worked on (whole cases, for everyone) and its audit log entries.
                        </DialogDescription>
                    </DialogHeader>

                    <div role="alert" className="alert alert-soft alert-error text-sm">
                        <TriangleAlert className="size-4" aria-hidden="true" />
                        <span>This cannot be undone.</span>
                    </div>

                    <fieldset className="fieldset">
                        <label htmlFor="bulk-erase-confirm" className="fieldset-legend">
                            Type DELETE to confirm
                        </label>
                        <input
                            id="bulk-erase-confirm"
                            className="input w-full font-mono"
                            value={confirm}
                            onChange={(e) => setConfirm(e.target.value)}
                            autoComplete="off"
                            aria-invalid={errors.confirm ? true : undefined}
                            aria-describedby={errors.confirm ? 'bulk-erase-confirm-error' : undefined}
                        />
                        <InputError id="bulk-erase-confirm-error" message={errors.confirm} />
                    </fieldset>

                    <DialogFooter className="gap-2">
                        <button type="button" className="btn btn-ghost btn-sm capitalize" onClick={close}>
                            Cancel
                        </button>
                        <button type="button" className="btn btn-error btn-sm capitalize" onClick={submit} disabled={confirm !== 'DELETE' || busy}>
                            {busy ? (
                                <LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true" />
                            ) : (
                                <Trash2 className="size-4" aria-hidden="true" />
                            )}
                            Delete {plural(selected.length, 'Account', 'Accounts')}
                        </button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
