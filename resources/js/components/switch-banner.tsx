import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { LoaderCircle, Undo2, UserRoundCog } from 'lucide-react';
import { useState } from 'react';

/**
 * Kyle, 2026-12-13: shown on every page while the ICT Super Admin acts as
 * another user (shared `switched`, display only). Return To Super Admin goes
 * back to their own account; DELETE /switch authorises itself. Kyle, 2026-12-15:
 * it names the role acted as. Kyle, 2026-12-16: "Kyle Blackman - CMO", their own
 * name and that role (switched.label), then whose account it is.
 */
export function SwitchBanner() {
    const { switched } = usePage<SharedData>().props;
    const [leaving, setLeaving] = useState(false);

    if (!switched) return null;

    return (
        <div className="px-4 pt-4 lg:px-6 print:hidden">
            <div role="status" className="alert alert-soft alert-warning alert-vertical sm:alert-horizontal">
                <UserRoundCog className="size-5 shrink-0" aria-hidden="true" />
                <div className="min-w-0">
                    <p className="wrap-break-word text-sm font-semibold">{switched.label}</p>
                    <p className="text-helper">
                        You are acting as {switched.account}. You see and do what they can, and everything is recorded as done by you on their behalf.
                    </p>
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
