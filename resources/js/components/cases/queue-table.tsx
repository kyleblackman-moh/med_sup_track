import { CaseItem, CaseType } from '@/components/cases/case-table';
import { SendCountdown } from '@/components/cases/send-countdown';
import { PageNumbers } from '@/components/ui/join-pagination';
import { rowLink } from '@/lib/row-link';
import { cn } from '@/lib/utils';
import { type QueuePage, type QueueRow } from '@/types/cases';
import { Link } from '@inertiajs/react';
import { FileUp, Hourglass, LoaderCircle, MessageSquareText, X } from 'lucide-react';

interface Props {
    page: QueuePage;
    /** Milliseconds now, on the server's clock. */
    now: number;
    onCancel: (row: QueueRow) => void;
}

/**
 * Kyle, 2026-12-11: Applications in Queue, in the same table as Application
 * Requests (case-table.tsx), with what is being sent, the countdown and Cancel
 * in place of the status and the submission date.
 */
export function QueueTable({ page, now, onCancel }: Props) {
    const rows = page.data;

    return (
        <div className="card bg-base-100 border-base-300 border-l-secondary @container min-w-0 border border-l-4 shadow-lg">
            {rows.length === 0 ? (
                <div className="flex flex-col items-center gap-2 px-6 py-16 text-center">
                    <Hourglass className="size-8 opacity-60" aria-hidden="true" />
                    <p className="text-sm font-medium">Nothing is waiting to be sent</p>
                    <p className="text-base-content/70 max-w-sm text-sm">
                        When you choose Send in 24 Hours on an application, it shows here until it goes to the vendor.
                    </p>
                </div>
            ) : (
                <>
                    <div className="hidden max-w-full min-w-0 overflow-x-auto md:block lg:overflow-visible">
                        <table className="table-pin-rows table">
                            <caption className="sr-only">Applications in queue, the next one to be sent first.</caption>
                            <thead>
                                <tr className="bg-secondary text-secondary-content text-xs font-semibold tracking-wide uppercase">
                                    <th scope="col">Reference</th>
                                    <th scope="col" className="w-full">
                                        Item
                                    </th>
                                    <th scope="col" className="@max-5xl:hidden">
                                        Organisation
                                    </th>
                                    <th scope="col" className="@max-4xl:hidden">
                                        Type
                                    </th>
                                    <th scope="col">Sending</th>
                                    <th scope="col" className="whitespace-nowrap">
                                        Sends In
                                    </th>
                                    <th scope="col">
                                        <span className="sr-only">Cancel</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr
                                        key={row.send.id}
                                        // The reference link covers the row (rowLink); Cancel sits above it.
                                        className="even:bg-accent/30 hover:bg-selected focus-within:bg-selected border-base-300 relative transition-colors"
                                    >
                                        <td className="whitespace-nowrap">
                                            <Link href={route('cases.show', row.url_key)} className={cn('font-mono text-xs font-medium', rowLink)}>
                                                {row.reference_no ?? '—'}
                                            </Link>
                                        </td>
                                        <td className="max-w-0" title={row.item_description ?? undefined}>
                                            <CaseItem row={row} />
                                        </td>
                                        <td className="whitespace-nowrap @max-5xl:hidden">{row.organisation ?? '—'}</td>
                                        <td className="whitespace-nowrap @max-4xl:hidden">
                                            <CaseType row={row} />
                                        </td>
                                        <td className="whitespace-nowrap">
                                            <SendKind send={row.send} />
                                        </td>
                                        <td className="whitespace-nowrap">
                                            <SendTime send={row.send} now={now} />
                                        </td>
                                        <td className="text-right">
                                            <CancelButton row={row} onCancel={onCancel} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <ul className="list md:hidden">
                        {rows.map((row) => (
                            <li
                                key={row.send.id}
                                className="list-row hover:bg-selected focus-within:bg-selected relative grid-cols-1 transition-colors"
                            >
                                <div className="list-col-grow min-w-0 space-y-2">
                                    <div>
                                        <Link
                                            href={route('cases.show', row.url_key)}
                                            className={cn('text-primary block font-mono text-sm font-semibold', rowLink)}
                                        >
                                            {row.reference_no ?? '—'}
                                        </Link>
                                        <CaseItem row={row} />
                                    </div>
                                    <SendKind send={row.send} />
                                    <div className="flex flex-wrap items-end justify-between gap-2">
                                        <SendTime send={row.send} now={now} />
                                        <CancelButton row={row} onCancel={onCancel} />
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>

                    <PageNumbers
                        label="Applications in queue pages"
                        from={page.from}
                        to={page.to}
                        total={page.total}
                        current={page.current_page}
                        last={page.last_page}
                        prevUrl={page.prev_page_url}
                        nextUrl={page.next_page_url}
                    />
                </>
            )}
        </div>
    );
}

function SendKind({ send }: { send: QueueRow['send'] }) {
    const Icon = send.kind === 'QUERY' ? MessageSquareText : FileUp;

    return (
        <div className="grid gap-0.5">
            <span className="flex items-center gap-1.5 text-sm font-medium">
                <Icon className="size-4 shrink-0" aria-hidden="true" />
                {send.kind_label}
            </span>
            {send.by && <span className="text-base-content/70 text-xs">By {send.by}</span>}
        </div>
    );
}

/** The countdown and the time it goes; once that has passed, that it is going. */
function SendTime({ send, now }: { send: QueueRow['send']; now: number }) {
    const left = Math.ceil((Date.parse(send.due_at) - now) / 1000);

    if (left <= 0) {
        return (
            <span className="flex items-center gap-1.5 text-sm font-medium">
                <LoaderCircle className="size-4 shrink-0" aria-hidden="true" />
                {send.checking ? 'Checking For Viruses' : 'Sending Now'}
            </span>
        );
    }

    return (
        <div className="grid gap-0.5">
            <SendCountdown seconds={left} />
            <span className="text-base-content/70 text-xs tabular-nums">{send.due_label}</span>
        </div>
    );
}

function CancelButton({ row, onCancel }: { row: QueueRow; onCancel: (row: QueueRow) => void }) {
    return (
        <button type="button" className="btn btn-sm relative z-10 capitalize" aria-haspopup="dialog" onClick={() => onCancel(row)}>
            <X className="size-4" aria-hidden="true" />
            Cancel<span className="sr-only"> sending {row.reference_no}</span>
        </button>
    );
}
