import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { LoaderCircle, Undo2, UserRoundCog } from 'lucide-react';
import { useState } from 'react';

/**
 * Kyle, 2026-12-13: shown on every page while the ICT Super Admin acts as
 * another user (shared `switched`, display only). Return To Super Admin goes
 * back to their own account; DELETE /switch authorises itself. Kyle, 2026-12-15:
 * it names the role acted as ("Acting As CMO"), then the account.
 */
export function SwitchBanner() {
    const { switched, auth } = usePage<SharedData>().props;
    const [leaving, setLeaving] = useState(false);

    if (!switched) return null;

    return (
        <div className="px-4 pt-4 lg:px-6 print:hidden">
            <div role="status" className="alert alert-soft alert-warning alert-vertical sm:alert-horizontal">
                <UserRoundCog className="size-5 shrink-0" aria-hidden="true" />
                <div className="min-w-0">
                    <p className="text-sm font-semibold capitalize">
                        Acting As {switched.role ?? auth.user?.name}
                        {switched.role && <span className="text-base-content/70 font-normal"> ({auth.user?.name})</span>}
                    </p>
                    <p className="text-helper">You see and do what they can. Everything is recorded as done by {switched.by} on their behalf.</p>
                </div>
                <button
                    type="button"
                    className="btn btn-sm capitalize active:scale-[0.97]"
                    disabled={leaving}
                    onClick={() => router.delete(route('switch.leave'), { onStart: () => setLeaving(true), onFinish: () => setLeaving(false) })}
                >
                    {leaving ? (
                        <LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true" />
                    ) : (
                        <Undo2 className="size-4" aria-hidden="true" />
                    )}
                    {leaving ? 'Returning…' : 'Return To Super Admin'}
                </button>
            </div>
        </div>
    );
}
