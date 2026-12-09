import { CaseActions, formatDay } from '@/components/cases/case-actions';
import { CaseTimeline } from '@/components/cases/case-timeline';
import { CaseEndedAlert, EndCasePanel } from '@/components/cases/end-case';
import { ExpiryFlag } from '@/components/cases/expiry-flag';
import { FileJourney } from '@/components/cases/file-journey';
import { FundingFigures, type FundingSummary } from '@/components/cases/funding-figures';
import { NextStepCard } from '@/components/cases/next-step-card';
import { PriorityBadge, PriorityPicker } from '@/components/cases/priority-panel';
import { QueriesPanel } from '@/components/cases/queries-panel';
import { SendOnwardPanel } from '@/components/cases/send-onward';
import { type TabId as RequisitionTab } from '@/components/requests/fields';
import { FlashMessages } from '@/components/requests/flash-messages';
import { RequestSummary } from '@/components/requests/request-summary';
import { RequisitionView } from '@/components/requests/requisition-view';
import { StatusPill } from '@/components/ui/status-pill';
import { type TabItem, Tabs } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { caseTitle } from '@/lib/case-title';
import { type BreadcrumbItem } from '@/types';
import {
    type AssignmentEntry,
    type CaseEnded,
    type CasePriority,
    type GateState,
    type GrantedLine,
    type HardcopyRecord,
    type LegalForm,
    type LetterRecord,
    type NextStepView,
    type PsForm,
    type PsOutcome,
    type ReturnedBanner,
    type ReviewForm,
    type RouteDestination,
    type RoutePanel,
    type StaffCaseAbilities,
    type StaffCaseDetail,
    type StaffDocument,
    type StaffQueries,
    type TimelineEntry,
} from '@/types/cases';
import { type RequestSummaryView } from '@/types/summary';
import { type CaseTracking } from '@/types/tracking';
import { Head, Link } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowUp,
    CircleCheck,
    FileText,
    History,
    Info,
    Mail,
    MessagesSquare,
    Printer,
    Route,
    Signpost,
    Undo2,
    Users,
    X,
} from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

interface Props {
    /**
     * WORKFLOW-2 (R3): an officer named on a forward who is not on the case.
     * The server sends the header and their queries only (every other prop is
     * empty); the page shows just the header and the Queries tab.
     */
    query_only: boolean;
    case: StaffCaseDetail;
    /** NEXT-STEP-1: the Next Step card (staff only). */
    next_step: NextStepView;
    hardcopy: HardcopyRecord | null;
    /** Null in query-only mode. */
    hardcopy_dates: { today: string; earliest: string | null } | null;
    documents: StaffDocument[];
    /** Kyle, 2026-12-03 (Group E): null for anyone without case.history.view (Technocrats, CAB, Legal); no History tab. */
    timeline: TimelineEntry[] | null;
    /** Kyle, 2026-11-24: the File Tracking tab (where the file is, days per unit, every stage); null in query-only mode. */
    tracking: CaseTracking | null;
    assignments: AssignmentEntry[];
    gate: GateState | null;
    review_forms: ReviewForm[];
    file_no_default: string | null;
    legal_form: LegalForm | null;
    returned: ReturnedBanner | null;
    ps_form: PsForm | null;
    ps_outcome: PsOutcome | null;
    granted: GrantedLine | null;
    route_panel: RoutePanel | null;
    letter: LetterRecord | null;
    letter_dates: { today: string } | null;
    /** TERMINAL-1: how a withdrawn or rejected case ended; null otherwise. */
    ended: CaseEnded | null;
    /** Kyle, 2026-12-08: Critical, Vital or Essential, for the user who may set it (empty otherwise). */
    priority_options: CasePriority[];
    /** V2-3: the one RequestSummary for a request-form case; null for the old Pharm and Non-Pharm types. */
    summary: RequestSummaryView | null;
    /** Kyle, 2026-11-26: the funding figures, for a funding reviewer only (null otherwise). */
    funding_summary?: FundingSummary | null;
    /** OVERNIGHT-2 (D2): the queries this user may see, and the routes they may raise one on. */
    queries: StaffQueries;
    can: StaffCaseAbilities;
}

type TabId = 'tracking' | RequisitionTab | 'queries' | 'history';

const TZ = 'America/Port_of_Spain';

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleDateString('en-TT', { timeZone: TZ, day: 'numeric', month: 'short', year: 'numeric' }) : '—';
}

function formatDateTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('en-TT', { timeZone: TZ, dateStyle: 'medium', timeStyle: 'short' }) : '—';
}

function Card({ title, id, icon: Icon, children }: { title: string; id: string; icon?: typeof FileText; children: ReactNode }) {
    return (
        <section aria-labelledby={id} className="card bg-base-100 border-base-300 border-l-secondary min-w-0 border border-l-4 shadow-lg">
            <div className="card-body min-w-0 gap-3 p-4">
                <h2 id={id} className="font-display card-title text-xl font-semibold capitalize">
                    {Icon && <Icon className="text-primary size-4 shrink-0" aria-hidden="true" />}
                    {title}
                </h2>
                {children}
            </div>
        </section>
    );
}

/**
 * Tabs for this case. Kyle, 2026-11-26: no Overview tab (its notices sit
 * above the tabs, the Gate under Where Is The File); File Tracking is now
 * "Where Is The File", after Queries. V2-3: a request-form case shows its request in one
 * "Request Details" tab (the RequestSummary); the old types keep their tabs,
 * with Awards & orders only when the case has any. The actions are not a tab:
 * they sit in the action column beside the tabs.
 */
/** Kyle, 2026-12-03 (Group E): what this user may see. The server sends nothing for a hidden tab. */
interface TabAccess {
    tracking: boolean;
    history: boolean;
    queries: boolean;
}

function buildTabs(detail: StaffCaseDetail, hasSummary: boolean, queryOnly: boolean, queryWaiting: boolean, access: TabAccess): TabItem<TabId>[] {
    const tabs = baseTabs(detail, hasSummary, queryOnly).filter(
        (t) => (t.id !== 'tracking' || access.tracking) && (t.id !== 'history' || access.history) && (t.id !== 'queries' || access.queries),
    );
    if (!queryWaiting) {
        return tabs;
    }

    // Kyle, 2026-11-27: a query waiting on this user puts Queries first (and opens it).
    return [...tabs.filter((t) => t.id === 'queries'), ...tabs.filter((t) => t.id !== 'queries')];
}

function baseTabs(detail: StaffCaseDetail, hasSummary: boolean, queryOnly: boolean): TabItem<TabId>[] {
    if (queryOnly) {
        return [{ id: 'queries', label: 'Queries' }];
    }

    if (hasSummary) {
        return [
            { id: 'details', label: 'Request Details' },
            { id: 'documents', label: 'Documents' },
            { id: 'queries', label: 'Queries' },
            { id: 'tracking', label: 'Where Is The File' },
            { id: 'history', label: 'History' },
        ];
    }

    const hasOrders = detail.tender_awards.length > 0 || detail.purchase_orders.length > 0;

    return [
        { id: 'details', label: 'Request Details' },
        { id: 'stock', label: 'Stock' },
        { id: 'tender', label: 'Tender & RFQ' },
        ...(hasOrders ? [{ id: 'orders' as const, label: 'Awards & Orders' }] : []),
        { id: 'quotations', label: 'Quotations' },
        { id: 'documents', label: 'Documents' },
        { id: 'queries', label: 'Queries' },
        { id: 'tracking', label: 'Where Is The File' },
        { id: 'history', label: 'History' },
    ];
}

/** The Next Step window's id. */
const NEXT_STEP_PANEL = 'next-step-panel';

/** Older links into the action column (?tab=actions, #case-actions) and #next-step open the Next Step panel. */
function wantsNextStep(): boolean {
    const hash = window.location.hash;

    const params = new URLSearchParams(window.location.search);

    // Kyle, 2026-11-26: ?next=send_to_legal (after Prepare File) opens the panel on that step.
    return params.get('tab') === 'actions' || params.has('next') || hash === '#next-step' || hash === '#case-actions';
}

function tabFromUrl(ids: TabId[]): TabId {
    // ?tab=actions (older links) opens the first tab, with the Next Step panel open; ?tab=overview (gone) too.
    const wanted = new URLSearchParams(window.location.search).get('tab');

    return ids.find((id) => id === wanted) ?? ids[0] ?? 'details';
}

/**
 * Staff view of one case (slice 9a): a compact facts header, then the record
 * in tabs across the full width. The open tab is kept in ?tab=, so an
 * action's redirect back lands on the same tab.
 * NEXT-DRAWER-1: the officer's next step lives in a right-side panel (daisyUI
 * Kyle, 2026-12-08: a pop-up window, daisyUI modal) opened from the "Next Step" button in the header, which
 * wears the page's one aura; once the header scrolls away the button floats at
 * the bottom right. The panel holds the Next Step card, then the less common
 * actions. No numbered tabs and no Back / Next footer (design.md does not
 * define them).
 */
export default function CaseShow({
    query_only: queryOnly = false,
    case: detail,
    next_step,
    hardcopy,
    documents,
    timeline,
    tracking,
    assignments,
    review_forms,
    file_no_default,
    legal_form,
    returned,
    ps_form,
    ps_outcome,
    granted,
    route_panel,
    letter,
    letter_dates,
    ended,
    priority_options,
    summary,
    funding_summary: fundingSummary = null,
    queries,
    can,
}: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Application Requests', href: route('cases.index') },
        { title: detail.reference_no ?? 'Case', href: route('cases.show', detail.id) },
    ];

    const din = typeof detail.requisition?.din === 'string' ? detail.requisition.din : null;
    const itemName = typeof detail.requisition?.item_description === 'string' ? detail.requisition.item_description : detail.item_description;
    const title = queryOnly ? (detail.reference_no ?? 'Case') : caseTitle(itemName, din, detail.reference_no);
    const queryWaiting = queries.queries.some((q) => q.needs_my_answer || q.needs_my_forward);
    const tabs = buildTabs(detail, summary !== null, queryOnly, queryWaiting, {
        tracking: tracking !== null,
        history: timeline !== null,
        // CAB raises no queries and none are sent to it: no Queries tab when there is nothing to read or raise.
        queries: queryOnly || queries.queries.length > 0 || queries.raise !== null,
    });
    const [active, setActive] = useState<TabId>(() => tabFromUrl(tabs.map((t) => t.id)));
    const isPharm = detail.category === 'PHARM';
    const [routeOpen, setRouteOpen] = useState(false);
    const [routeTo, setRouteTo] = useState<RouteDestination['value'] | null>(null);

    const openRoute = (destination: RouteDestination['value']) => {
        setRouteTo(destination);
        setRouteOpen(true);
    };

    const show = (next: TabId) => {
        setActive(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
        window.scrollTo({ top: 0 });
    };

    // NEXT-DRAWER-1: the Next Step panel. An older ?tab=actions or #case-actions link, or #next-step, opens it.
    const [panelOpen, setPanelOpen] = useState(false);
    const [floating, setFloating] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const dialogRef = useRef<HTMLDialogElement>(null);
    const anchorRef = useRef<HTMLElement>(null);
    const hasNextStep = Boolean(
        !queryOnly && next_step && (next_step.stage || next_step.instruction || next_step.actions.length > 0 || next_step.checklist.length > 0),
    );

    useEffect(() => {
        if (hasNextStep && wantsNextStep()) {
            setPanelOpen(true);
        }
    }, [hasNextStep]);

    // Kyle, 2026-12-08: the Next Step opens as a pop-up window (a native modal dialog:
    // it keeps focus inside, Escape and the backdrop close it, and focus returns to the button).
    useEffect(() => {
        const dialog = dialogRef.current;
        if (!dialog) {
            return;
        }
        if (panelOpen && !dialog.open) {
            dialog.showModal();
        } else if (!panelOpen && dialog.open) {
            dialog.close();
        }
    }, [panelOpen]);

    // Kyle, 2026-12-08: once the header has scrolled out of view, a Back to Top button
    // shows at the bottom right (the Next Step button no longer floats).
    useEffect(() => {
        const anchor = anchorRef.current;
        if (!anchor || typeof IntersectionObserver === 'undefined') {
            return;
        }
        const observer = new IntersectionObserver(([entry]) => setFloating(!entry.isIntersecting));
        observer.observe(anchor);

        return () => observer.disconnect();
    }, []);

    const backToTop = () => {
        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
        document.getElementById('main-content')?.focus({ preventScroll: true });
    };

    // Query-only: the header facts the server sends (no hardcopy, which it does not).
    // Kyle, 2026-12-08 (his spec, 4.3): the heading is the item; the DIN sits beside it in a chip.
    const heading = queryOnly ? title : itemName?.trim() || title;
    const showDin = !queryOnly && din !== null && din.trim() !== '' && itemName?.trim();
    const canRaiseQuery = !queryOnly && queries.raise !== null;
    const facts: [string, string, boolean?][] = [
        ['Organisation', detail.organisation ?? '—'],
        ['Procurement Type', detail.procurement_type ?? '—'],
        ['Current Holder', detail.holder_label ?? '—'],
        ['Submitted', formatDate(detail.submitted_at)],
        ...(detail.file_no ? ([['File Number', detail.file_no, true]] as [string, string, boolean][]) : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <div className="flex min-w-0 flex-1 flex-col">
                <div className="flex min-w-0 flex-col">
                    {/* Kyle, 2026-12-08 (his spec, 4.3): the item, its DIN and status; the priority below; Raise Query and the Next Step on the right. */}
                    <header ref={anchorRef} className="px-4 pt-4 lg:px-6">
                        <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
                            <div className="min-w-0 space-y-3">
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <h1 className="font-display text-2xl font-bold">{heading}</h1>
                                    {showDin && (
                                        <span className="badge badge-sm bg-accent text-accent-content border-accent font-mono font-semibold">
                                            DIN {din}
                                        </span>
                                    )}
                                    <StatusPill
                                        label={detail.status_label}
                                        tone={detail.status_tone}
                                        resubmitted={detail.resubmitted}
                                        className="capitalize"
                                    />
                                </div>
                                {/* Kyle, 2026-12-08: the CMO picks the priority right here; everyone else sees the badge. */}
                                {can.set_priority ? (
                                    <PriorityPicker caseId={detail.id} current={detail.priority ?? null} options={priority_options} />
                                ) : (
                                    <PriorityBadge priority={detail.priority} />
                                )}
                            </div>
                            {(canRaiseQuery || hasNextStep) && (
                                <div className="flex flex-wrap items-center gap-2 print:hidden">
                                    {canRaiseQuery && (
                                        <button
                                            type="button"
                                            className="btn btn-sm bg-base-100 border-base-300 capitalize active:scale-[0.97]"
                                            onClick={() => show('queries')}
                                        >
                                            <MessagesSquare className="size-4" aria-hidden="true" />
                                            Raise Query
                                        </button>
                                    )}
                                    {hasNextStep && (
                                        <div className="flex min-h-9 items-center">
                                            <div className="aura aura-glow text-primary motion-reduce:before:animate-none motion-reduce:after:animate-none print:hidden">
                                                <button
                                                    ref={triggerRef}
                                                    type="button"
                                                    className="btn btn-primary btn-sm hover:bg-secondary hover:border-secondary capitalize active:scale-[0.97]"
                                                    aria-haspopup="dialog"
                                                    aria-expanded={panelOpen}
                                                    aria-controls={NEXT_STEP_PANEL}
                                                    onClick={() => setPanelOpen(true)}
                                                >
                                                    <Signpost className="size-4" aria-hidden="true" />
                                                    Next Step
                                                    <ArrowRight className="size-4" aria-hidden="true" />
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                        <ExpiryFlag flag={detail.expiry_flag} variant="alert" className="mt-3" />
                    </header>

                    {floating && (
                        <button
                            type="button"
                            className="btn btn-primary btn-sm hover:bg-secondary hover:border-secondary fixed end-6 bottom-6 z-30 capitalize shadow-lg motion-safe:transition-opacity motion-safe:starting:opacity-0 print:hidden"
                            onClick={backToTop}
                        >
                            <ArrowUp className="size-4" aria-hidden="true" />
                            Back to Top
                        </button>
                    )}

                    <div className="min-w-0 flex-1 px-4 py-4 lg:px-6">
                        <div className="flex min-w-0 flex-col gap-4">
                            {/* The printable request form: request-form types only (summary is null otherwise, as is the print route). */}
                            {summary && (
                                <div className="flex flex-wrap justify-end gap-2 print:hidden">
                                    <Link href={route('cases.print', detail.id)} className="btn btn-sm capitalize">
                                        <Printer className="size-4" aria-hidden="true" />
                                        Print
                                    </Link>
                                </div>
                            )}

                            <FlashMessages />

                            {queryOnly && (
                                <div role="status" className="alert alert-soft alert-info">
                                    <Info className="size-5" aria-hidden="true" />
                                    <span className="text-sm">You have access to this case's queries only.</span>
                                </div>
                            )}

                            {/* Kyle, 2026-11-26: the Overview tab left; its notices sit above the tabs. */}
                            {returned && (
                                // "Returned to CMO by <source> (<kind>): <reason>, <name>, <date>". The server
                                // gives the source (CaseStatus::returnedBySource) and, for a PS return, the kind.
                                <div role="status" className="alert alert-soft alert-warning items-start">
                                    <Undo2 className="size-5" aria-hidden="true" />
                                    <div className="text-sm">
                                        <h2 className="font-semibold capitalize">
                                            Returned to CMO{returned.source ? ` by ${returned.source}` : ''}
                                            {returned.kind ? ` (${returned.kind})` : ''}
                                        </h2>
                                        <p className="whitespace-pre-line">
                                            {[returned.reason, returned.by, returned.at ? formatDateTime(returned.at) : null]
                                                .filter((part) => part)
                                                .join(', ')}
                                        </p>
                                    </div>
                                </div>
                            )}

                            {granted && (
                                // Slice 10d: staff only. "Non-objection granted by <name>, <date>", plus the note.
                                <div role="status" className="alert alert-soft alert-success items-start">
                                    <CircleCheck className="size-5" aria-hidden="true" />
                                    <div className="text-sm">
                                        <h2 className="font-semibold capitalize">Non-objection granted</h2>
                                        <p>
                                            {granted.by && `By ${granted.by}`}
                                            {granted.by && granted.at && ', '}
                                            {granted.at && formatDateTime(granted.at)}
                                        </p>
                                        {granted.note && <p className="whitespace-pre-line">Note: {granted.note}</p>}
                                    </div>
                                </div>
                            )}

                            {letter && (
                                // Slice 10f: staff only. Every part comes from the server.
                                <div role="status" className="alert alert-soft alert-info items-start">
                                    <Mail className="size-5" aria-hidden="true" />
                                    <div className="text-sm">
                                        <h2 className="font-semibold capitalize">Letter issued</h2>
                                        <p>
                                            {[
                                                `dated ${formatDay(letter.date)}`,
                                                letter.reference ? `reference ${letter.reference}` : null,
                                                letter.emailed_on ? `emailed on ${formatDay(letter.emailed_on)}` : null,
                                                letter.hardcopy_sent_on ? `hardcopy sent on ${formatDay(letter.hardcopy_sent_on)}` : null,
                                                letter.recorded_by ? `recorded by ${letter.recorded_by}` : null,
                                                letter.recorded_at ? `on ${formatDateTime(letter.recorded_at)}` : null,
                                            ]
                                                .filter((part) => part)
                                                .join(', ')}
                                        </p>
                                    </div>
                                </div>
                            )}

                            {ended && <CaseEndedAlert ended={ended} />}

                            <Tabs tabs={tabs} active={active} onSelect={show} label="Case sections" className="border-base-300 capitalize" />

                            {/* Kyle, 2026-12-08 (his spec, "Summary strip"): the case facts in one card, on Request Details only (no hardcopy line). */}
                            {active === 'details' && (
                                <section
                                    aria-label="Case summary"
                                    className="card bg-base-100 border-base-300 border-l-secondary border border-l-4 shadow-lg"
                                >
                                    <dl className="card-body grid grid-cols-2 gap-x-6 gap-y-3 p-4 sm:grid-cols-3 xl:grid-cols-6">
                                        {facts.map(([label, value, mono]) => (
                                            <div key={label} className="min-w-0">
                                                <dt className="text-base-content/70 text-xs font-semibold tracking-wide uppercase">{label}</dt>
                                                <dd
                                                    className={
                                                        mono ? 'mt-1 truncate font-mono text-sm font-medium' : 'mt-1 truncate text-sm font-medium'
                                                    }
                                                    title={value}
                                                >
                                                    {value}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </section>
                            )}

                            <div
                                role="tabpanel"
                                id={`panel-${active}`}
                                aria-labelledby={`tab-${active}`}
                                key={active}
                                className="flex min-w-0 flex-col gap-4 motion-safe:transition-opacity motion-safe:duration-300 motion-safe:starting:opacity-0"
                            >
                                {active === 'details' && fundingSummary && <FundingFigures summary={fundingSummary} />}

                                {summary
                                    ? active === 'details' && <RequestSummary summary={summary} idPrefix="case" compactQuotations />
                                    : (active === 'details' ||
                                          active === 'stock' ||
                                          active === 'tender' ||
                                          active === 'orders' ||
                                          active === 'quotations') && <RequisitionView content={detail} isPharm={isPharm} tab={active} />}

                                {active === 'queries' && <QueriesPanel caseId={detail.id} data={queries} />}

                                {active === 'documents' && (
                                    <>
                                        {!summary && <RequisitionView content={detail} isPharm={isPharm} tab="documents" />}

                                        <Card title="Documents" id="documents-heading" icon={FileText}>
                                            {documents.length === 0 ? (
                                                <p className="text-base-content/70 text-sm">No documents available.</p>
                                            ) : (
                                                <div className="-mx-4 max-w-none overflow-x-auto">
                                                    <table className="table-sm table">
                                                        <caption className="sr-only">Documents on this case</caption>
                                                        <thead>
                                                            <tr className="bg-secondary text-secondary-content text-xs font-semibold tracking-wide uppercase">
                                                                {['Document', 'Type', 'Version', 'Uploaded', 'Uploaded by', 'Visibility'].map((h) => (
                                                                    <th key={h} scope="col" className="whitespace-nowrap">
                                                                        {h}
                                                                    </th>
                                                                ))}
                                                                <th scope="col">
                                                                    <span className="sr-only">Download</span>
                                                                </th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {documents.map((doc) => (
                                                                <tr key={doc.id} className="even:bg-accent/30 hover:bg-selected transition-colors">
                                                                    <td className="break-all">{doc.display_name}</td>
                                                                    <td>{doc.purpose_label}</td>
                                                                    <td className="tabular-nums">{doc.version}</td>
                                                                    <td className="whitespace-nowrap tabular-nums">
                                                                        {formatDateTime(doc.uploaded_at)}
                                                                    </td>
                                                                    <td>{doc.uploaded_by ?? '—'}</td>
                                                                    <td>
                                                                        <span
                                                                            className={
                                                                                doc.visibility === 'Internal'
                                                                                    ? 'badge badge-soft badge-neutral badge-sm capitalize'
                                                                                    : 'badge badge-outline badge-sm capitalize'
                                                                            }
                                                                        >
                                                                            {doc.visibility}
                                                                        </span>
                                                                    </td>
                                                                    <td className="text-right whitespace-nowrap">
                                                                        {can.download_documents && doc.can_download && (
                                                                            <a
                                                                                href={route('cases.documents.download', [detail.id, doc.id])}
                                                                                className="btn btn-ghost btn-xs capitalize active:scale-[0.97]"
                                                                            >
                                                                                Download<span className="sr-only"> {doc.display_name}</span>
                                                                            </a>
                                                                        )}
                                                                    </td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            )}
                                        </Card>
                                    </>
                                )}

                                {/* Kyle, 2026-11-26: no Gate card; the Next Step checklist says what is outstanding. */}
                                {active === 'tracking' && tracking && (
                                    <Card title="Where Is The File" id="tracking-heading" icon={Route}>
                                        <FileJourney tracking={tracking} />
                                    </Card>
                                )}

                                {active === 'history' && timeline && (
                                    <div className="grid gap-4 2xl:grid-cols-2">
                                        <Card title="Timeline" id="timeline-heading" icon={History}>
                                            <CaseTimeline entries={timeline} />
                                        </Card>

                                        <Card title="Assignments" id="assignments-heading" icon={Users}>
                                            {assignments.length === 0 ? (
                                                <p className="text-base-content/70 text-sm">No assignments.</p>
                                            ) : (
                                                <ul className="list -mx-4">
                                                    {assignments.map((a) => (
                                                        <li key={a.id} className="list-row items-center py-2 transition-colors">
                                                            <div className="list-col-grow min-w-0 text-sm">
                                                                <p className="font-medium">{a.user ?? `Any ${a.role_label} officer`}</p>
                                                                <p className="text-base-content/70">
                                                                    {a.role_label} · assigned {formatDateTime(a.assigned_at)}
                                                                    {a.completed_at && ` · completed ${formatDateTime(a.completed_at)}`}
                                                                </p>
                                                            </div>
                                                            <span
                                                                className={
                                                                    a.state === 'Active'
                                                                        ? 'badge badge-soft badge-info badge-sm capitalize'
                                                                        : 'badge badge-outline badge-sm capitalize'
                                                                }
                                                            >
                                                                {a.state}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </Card>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>

                {!queryOnly && (
                    <dialog
                        ref={dialogRef}
                        id={NEXT_STEP_PANEL}
                        aria-labelledby="next-step-panel-title"
                        className="modal print:hidden"
                        onClose={() => setPanelOpen(false)}
                    >
                        <div className="modal-box w-11/12 max-w-3xl p-0">
                            <header className="bg-base-100 border-base-300 sticky top-0 z-10 flex items-start justify-between gap-2 border-b px-4 py-3">
                                <div className="min-w-0">
                                    <h2
                                        id="next-step-panel-title"
                                        className="font-display flex items-center gap-2 text-base font-semibold capitalize"
                                    >
                                        <Signpost className="size-4 shrink-0" aria-hidden="true" />
                                        {next_step?.stage || 'Your Next Step'}
                                    </h2>
                                    <p className="text-base-content/70 truncate text-sm">{title}</p>
                                </div>
                                <form method="dialog">
                                    <button type="submit" className="btn btn-ghost btn-sm btn-square" aria-label="Close your next step" autoFocus>
                                        <X className="size-4" aria-hidden="true" />
                                    </button>
                                </form>
                            </header>

                            <div id="case-actions" className="flex min-w-0 flex-col gap-4 p-4">
                                <NextStepCard
                                    caseId={detail.id}
                                    reference={detail.reference_no}
                                    organisation={detail.organisation}
                                    next={next_step}
                                    fileNoDefault={file_no_default}
                                    legalForm={legal_form}
                                    psForm={ps_form}
                                    reviewForms={review_forms}
                                    letterToday={letter_dates?.today ?? null}
                                    onRoute={can.route_onward && route_panel ? openRoute : null}
                                    onOpenQueries={() => {
                                        setPanelOpen(false);
                                        show('queries');
                                    }}
                                />

                                <CaseActions caseId={detail.id} hardcopy={hardcopy} can={can} psOutcome={ps_outcome} />

                                {/* Kyle, 2026-11-26: no withdraw for staff; a final rejection on the PS's instruction stays. */}
                                <EndCasePanel
                                    caseId={detail.id}
                                    reference={detail.reference_no}
                                    organisation={detail.organisation}
                                    canReject={can.reject_final}
                                />
                            </div>
                        </div>
                        <form method="dialog" className="modal-backdrop">
                            <button type="submit">Close</button>
                        </form>
                    </dialog>
                )}
            </div>

            {!queryOnly && can.route_onward && route_panel && (
                <SendOnwardPanel
                    open={routeOpen}
                    onOpenChange={setRouteOpen}
                    caseId={detail.id}
                    reference={detail.reference_no}
                    procurementType={detail.procurement_type}
                    itemDescription={detail.item_description}
                    statusLabel={detail.status_label}
                    returned={returned}
                    panel={route_panel}
                    initialDestination={routeTo}
                    key={routeTo ?? 'suggested'}
                />
            )}
        </AppLayout>
    );
}
