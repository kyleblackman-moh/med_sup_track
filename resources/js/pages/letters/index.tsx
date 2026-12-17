import { PageContent, PageHeader } from '@/components/page-header';
import { HEAD_ROW } from '@/components/requests/request-details';
import { PageNumbers } from '@/components/ui/join-pagination';
import { StatusPill } from '@/components/ui/status-pill';
import { TypeBadge } from '@/components/ui/type-badge';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type RequestSummary } from '@/types/requests';
import { Head, Link } from '@inertiajs/react';
import { Eye, FileBadge, FileDown } from 'lucide-react';

/** One application with its letter (GrantedLetterController). */
interface GrantedRow extends RequestSummary {
    letter: { date_label: string; reference: string | null; document_id: string | null };
}

interface Props {
    letters: {
        data: GrantedRow[];
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}

const TITLE = 'Non Objection Granted Letter';
const breadcrumbs: BreadcrumbItem[] = [{ title: TITLE, href: '/letters' }];

/**
 * Kyle, 2026-12-11: the vendor's applications that have their non-objection
 * letter, the latest letter first. Read only: view the application, or
 * download the letter.
 */
export default function GrantedLetters({ letters }: Props) {
    const rows = letters.data;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={TITLE} />

            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <PageHeader
                    title={TITLE}
                    subtitle={
                        <span className="capitalize tabular-nums">
                            {letters.total === 0
                                ? 'No letters received yet'
                                : `${letters.total} ${letters.total === 1 ? 'application' : 'applications'} granted, latest letter first`}
                        </span>
                    }
                />

                <section
                    aria-label="Granted applications"
                    className="bg-base-100 border-accent rounded-box shadow-base-content/10 min-w-0 overflow-hidden border shadow-xl"
                >
                    {rows.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 px-6 py-14 text-center">
                            <FileBadge className="text-base-content/60 size-6" aria-hidden="true" />
                            <p className="text-sm font-medium">No letters yet</p>
                            <p className="text-base-content/70 text-sm">
                                An application moves here once the Ministry sends its non-objection letter.
                            </p>
                        </div>
                    ) : (
                        <>
                            <div className="hidden max-w-full overflow-x-auto md:block">
                                <table className="table">
                                    <caption className="sr-only">{TITLE}</caption>
                                    <thead>
                                        <tr className={HEAD_ROW}>
                                            <th scope="col" className="ps-5">
                                                Reference
                                            </th>
                                            <th scope="col">Item</th>
                                            <th scope="col">Type</th>
                                            <th scope="col">Letter Date</th>
                                            <th scope="col">Status</th>
                                            <th scope="col" className="pe-5 text-right">
                                                Actions
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((row) => (
                                            <tr key={row.id} className="hover:bg-base-200/50 border-accent/50 motion-safe:transition-colors">
                                                <td className="ps-5 font-mono whitespace-nowrap">{row.reference_no ?? '—'}</td>
                                                <td className="font-medium">{row.item_description ?? '—'}</td>
                                                <td>
                                                    <TypeBadge tone={row.procurement_type.tone}>{row.procurement_type.name}</TypeBadge>
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    <LetterDate letter={row.letter} />
                                                </td>
                                                <td>
                                                    <StatusPill label={row.status_label} tone={row.status_tone} inColumn />
                                                </td>
                                                <td className="pe-5">
                                                    <RowActions row={row} className="justify-end" />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <ul className="list md:hidden" aria-label={TITLE}>
                                {rows.map((row) => (
                                    <li key={row.id} className="list-row grid-cols-1">
                                        <div className="min-w-0 space-y-2">
                                            <div className="min-w-0">
                                                <p className="font-mono text-sm">{row.reference_no ?? '—'}</p>
                                                <p className="font-medium break-words">{row.item_description ?? '—'}</p>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <TypeBadge tone={row.procurement_type.tone}>{row.procurement_type.name}</TypeBadge>
                                                <StatusPill label={row.status_label} tone={row.status_tone} />
                                            </div>
                                            <p className="text-sm">
                                                Letter dated <LetterDate letter={row.letter} />
                                            </p>
                                            <RowActions row={row} />
                                        </div>
                                    </li>
                                ))}
                            </ul>

                            <PageNumbers
                                label="Granted letter pages"
                                from={letters.from}
                                to={letters.to}
                                total={letters.total}
                                current={letters.current_page}
                                last={letters.last_page}
                                prevUrl={letters.prev_page_url}
                                nextUrl={letters.next_page_url}
                            />
                        </>
                    )}
                </section>
            </PageContent>
        </AppLayout>
    );
}

GrantedLetters.layout = withAppShell;

function LetterDate({ letter }: { letter: GrantedRow['letter'] }) {
    return (
        <>
            <span className="tabular-nums">{letter.date_label}</span>
            {letter.reference && <span className="text-base-content/70 block font-mono text-xs">{letter.reference}</span>}
        </>
    );
}

function RowActions({ row, className }: { row: GrantedRow; className?: string }) {
    const name = row.reference_no ?? row.item_description ?? 'application';

    return (
        <div className={cn('flex flex-wrap items-center gap-2 md:flex-nowrap', className)}>
            <Link href={route('requests.show', row.url_key)} className="btn btn-sm bg-base-100 border-accent capitalize">
                <Eye className="size-4" aria-hidden="true" />
                View<span className="sr-only"> {name}</span>
            </Link>
            {row.letter.document_id && (
                <a href={route('documents.download', row.letter.document_id)} className="btn btn-sm btn-primary whitespace-nowrap capitalize">
                    <FileDown className="size-4" aria-hidden="true" />
                    Download Letter<span className="sr-only"> for {name}</span>
                </a>
            )}
        </div>
    );
}
