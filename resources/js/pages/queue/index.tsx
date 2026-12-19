import { QueueTable } from '@/components/cases/queue-table';
import InputError from '@/components/input-error';
import { PageContent, PageHeader } from '@/components/page-header';
import { PageRefresh } from '@/components/page-refresh';
import { FlashMessages } from '@/components/requests/flash-messages';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type QueuePage, type QueueRow } from '@/types/cases';
import { Head, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Applications in Queue', href: '/queue' }];

/** Kyle, 2026-12-11: what the CMO chose to send and has not gone yet, with the time left and Cancel. */
export default function SendQueue({ sends, now: serverNow }: { sends: QueuePage; now: string }) {
    const now = useServerClock(serverNow);
    const [cancelling, setCancelling] = useState<QueueRow | null>(null);
    const sending = sends.data.some((row) => Date.parse(row.send.due_at) <= now);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Applications in Queue" />
            {sending && <PageRefresh only={['sends', 'now', 'queuedSendsCount']} />}

            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <PageHeader
                    title="Applications in Queue"
                    subtitle={
                        <span className="capitalize tabular-nums">
                            {sends.total === 0 ? 'Waiting to be sent to the vendor' : `${sends.total} waiting to be sent, the next one first`}
                        </span>
                    }
                />

                <FlashMessages />

                <QueueTable page={sends} now={now} onCancel={setCancelling} />
            </PageContent>

            {cancelling && <CancelSending row={cancelling} onClose={() => setCancelling(null)} />}
        </AppLayout>
    );
}

SendQueue.layout = withAppShell;

/** Now, ticking every second on the server's clock: a computer set to the wrong time still counts down right. */
function useServerClock(serverNow: string): number {
    const [now, setNow] = useState(() => Date.parse(serverNow));

    useEffect(() => {
        const server = Date.parse(serverNow);
        const started = Date.now();
        const tick = () => setNow(server + Date.now() - started);
        tick();
        const timer = window.setInterval(tick, 1000);
        return () => window.clearInterval(timer);
    }, [serverNow]);

    return now;
}

function CancelSending({ row, onClose }: { row: QueueRow; onClose: () => void }) {
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const what = row.send.kind === 'QUERY' ? 'query' : 'letter';

    const cancel = () => {
        setProcessing(true);
        router.post(
            route('cases.send.cancel', [row.id, row.send.id]),
            {},
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: (errors) => setError(errors.send ?? 'It could not be cancelled. Try again.'),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && onClose()}>
            <DialogContent>
                <DialogHeader className="text-left">
                    <DialogTitle>Cancel Sending?</DialogTitle>
                    <DialogDescription>
                        {row.send.kind === 'REPLACEMENT'
                            ? `The new letter for ${row.reference_no} will not be sent. The vendor keeps the one they have.`
                            : `The ${what} for ${row.reference_no} will not be sent, and the application goes back to your To Do.`}
                    </DialogDescription>
                </DialogHeader>
                <InputError message={error} />
                <DialogFooter>
                    <Button type="button" variant="ghost" disabled={processing} onClick={onClose}>
                        Keep in Queue
                    </Button>
                    <Button type="button" variant="destructive" disabled={processing} onClick={cancel}>
                        {processing ? 'Cancelling…' : 'Cancel Sending'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
