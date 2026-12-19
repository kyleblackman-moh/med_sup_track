// Shapes of the staff case props (app/Http/Resources/Cases). Display only: the
// server decides what each user may see.

import { type RequisitionContent } from '@/components/requests/requisition-view';
import { type OptionList } from './requests';

export interface StaffCaseSummary {
    id: string;
    reference_no: string | null;
    /** Kyle, 2026-12-09: the case page's address key ("panadol-500mg-<id>"). */
    url_key: string;
    organisation: string | null;
    procurement_type: string | null;
    /** Kyle, 2026-12-09: the type's colour (ProcurementTypeProfile::TONES), for TypeBadge. */
    type_tone: string;
    item_description: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    /** Kyle, 2026-12-04: re-submitted after a retraction (the Re-submitted badge). */
    resubmitted: boolean;
    /** Kyle, 2026-12-08: Critical, Vital or Essential, set by the CMO; null until set. */
    /** Kyle, 2026-12-08: Ad Hoc emergency (the list shows the type as a red badge). */
    emergency?: boolean;
    priority?: CasePriority | null;
    holder_label: string | null;
    submitted_at: string | null;
    days_since_submitted: number | null;
    /** Kyle, 2026-11-24: stock may expire before use (ExpiryRisk::flag); null when there is nothing to flag. */
    expiry_flag?: ExpiryFlag | null;
}

/** Kyle, 2026-12-08: CasePriority::toArray (value, label and the server's tone). */
export interface CasePriority {
    value: string;
    label: string;
    tone: string;
}

/** ExpiryRisk::flag: the server's label, tone and detail. */
export interface ExpiryFlag {
    label: string;
    tone: StatusTone;
    detail: string;
}

/**
 * Badge tone decided by the server (CaseStatus::tone / vendorTone). The colours
 * live in the status palette in resources/css/app.css; TONE_CLASSES maps each one.
 */
export type StatusTone =
    | 'neutral'
    | 'info'
    | 'success'
    | 'warning'
    | 'danger'
    | 'indigo'
    | 'violet'
    | 'teal'
    | 'cyan'
    | 'purple'
    | 'fuchsia'
    | 'lime'
    | 'slate'
    | 'orange'
    | 'stone';

/** A row of the staff case list. */
export interface StaffCaseListRow extends StaffCaseSummary {
    /** Not sent yet: queries are not built. */
    has_open_query?: boolean;
}

export interface CaseFilters {
    status: string;
    type: string;
    org: string;
    ref: string;
    /** 2026-11-24: one search over reference, item and organisation (the server's ?q=). */
    q: string;
    /** 'funding': in review, funding not yet confirmed (the CAB view). */
    awaiting: '' | 'funding';
    /** 'days' is days since submission (submitted_at, reversed) on the server. */
    sort: 'submitted_at' | 'reference_no' | 'status' | 'days';
    dir: 'asc' | 'desc';
}

/** UI hints for the case list; the server authorises every request. */
export interface CaseListCan {
    create: boolean;
    see_organisation: boolean;
}

export interface CaseListPage {
    data: StaffCaseListRow[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

/** Kyle, 2026-12-11: one row of Applications in Queue (SendQueueController): the case and what waits to be sent on it. */
export interface QueueRow extends StaffCaseListRow {
    send: {
        id: string;
        kind: 'LETTER' | 'QUERY' | 'REPLACEMENT';
        kind_label: string;
        due_at: string;
        due_label: string;
        /** The letter's virus check has not ended. */
        checking: boolean;
        by: string | null;
    };
}

export interface QueuePage extends Omit<CaseListPage, 'data'> {
    data: QueueRow[];
}

export interface CaseListOptions {
    statuses: OptionList;
    types: OptionList;
    organisations: OptionList;
}

export type StaffCaseDetail = StaffCaseSummary & RequisitionContent & { category: 'PHARM' | 'NON_PHARM' | null; file_no: string | null };

/** Slice 10c: the Legal decision form, present only for an assigned Legal officer at With Legal. */
export interface LegalForm {
    decisions: { value: 'confirmed' | 'return_to_cmo'; label: string; needs_reason: boolean; next: string }[];
}

/** Slice 10c: shown to staff while the case is Returned to CMO. */
export interface ReturnedBanner {
    /** "Legal", "PS office", or null when no source is named. */
    source: string | null;
    /** Slice 10d: "legal-related query" / "technical query" on a PS return; null otherwise. */
    kind: string | null;
    reason: string | null;
    by: string | null;
    at: string | null;
}

/** Slice 10d: the PS decision form, present only for a user who may decide now (With PS). */
export interface PsForm {
    decisions: { value: 'grant' | 'return_to_cmo'; label: string; needs_reason: boolean; next: string }[];
    kinds: { value: 'legal' | 'technical'; label: string }[];
}

/** Slice 10d: the latest PS decision as a plain statement (staff only). */
export interface PsOutcome {
    outcome: string;
    by: string | null;
    at: string | null;
}

/** Slice 10d: "Non-objection granted by <name>, <date>" (staff only). */
export interface GrantedLine {
    by: string | null;
    at: string | null;
    note: string | null;
}

export interface HardcopyRecord {
    received_on: string;
    recorded_by: string | null;
    recorded_at: string | null;
}

export interface StaffCaseAbilities {
    requests: boolean;
    cases: boolean;
    download_documents: boolean;
    record_hardcopy: boolean;
    forward_for_review: boolean;
    record_review: boolean;
    prepare_file: boolean;
    send_to_legal: boolean;
    record_legal_decision: boolean;
    record_ps_decision: boolean;
    route_onward: boolean;
    issue_letter: boolean;
    close_case: boolean;
    /** TERMINAL-1: withdraw (T15) and final rejection on the PS's instruction (T16). */
    withdraw: boolean;
    reject_final: boolean;
    /** Kyle, 2026-12-08: the CMO may set Critical, Vital or Essential (SetCasePriority::allowed). */
    set_priority: boolean;
}

/** Kyle, 2026-12-10 (Vendor, CMO, Vendor): the server's `flow` prop (CaseFlow), for the CMO only. */
export interface CaseFlow {
    /** Walk the case screen by screen, ending in Complete. */
    guided: boolean;
    hardcopy_answer: 'yes' | 'no' | null;
    hardcopy_scan: { name: string; state: 'checking' | 'ready' | 'refused' } | null;
    unanswered: ('priority' | 'hardcopy')[];
    can_query: boolean;
    waiting: {
        id: string;
        kind: 'LETTER' | 'QUERY' | 'REPLACEMENT';
        /** True during the 24 hours; false once it is going. */
        scheduled: boolean;
        due_label: string;
        checking: boolean;
        file_name: string | null;
        subject: string | null;
        body: string | null;
        by: string | null;
    } | null;
    failure: string | null;
    today: string;
    limits: { max_size_kb: number; subject: number; body_min: number; body: number };
}

/** TERMINAL-1 (staff): how a withdrawn or rejected case ended; the server's `ended` prop. */
export interface CaseEnded {
    label: string;
    by: string | null;
    at: string | null;
    at_label: string | null;
    /** Internal: staff only. */
    reason: string | null;
    /** What the vendor sees (the server's "No further details provided." when none was given). */
    vendor_message: string;
    /** True for a final rejection; null for a withdrawal. */
    on_ps_instruction: boolean | null;
}

export interface GateReviewer {
    name: string | null;
    /** Latest outcome label, or null while pending. */
    outcome: string | null;
    recorded_at: string | null;
    /** Only for a negative outcome (staff only). */
    reason: string | null;
    /** Kyle, 2026-12-02: the CAB officer's Vote # (funding only, staff only). */
    vote_number: string | null;
}

/** One recorded outcome on a review desk (insert-only history, oldest first). */
export interface GateHistoryEntry {
    outcome: string;
    by: string | null;
    at: string | null;
    /** Only for a negative outcome (staff only). */
    reason: string | null;
    vote_number: string | null;
}

export interface GateRow {
    key: 'technical' | 'funding' | 'hardcopy';
    label: string;
    done: boolean;
    state: string;
    reviewers: GateReviewer[];
    /** Every outcome on this desk, oldest first; empty for the hardcopy row. */
    history: GateHistoryEntry[];
    received_on: string | null;
    recorded_by: string | null;
    recorded_at: string | null;
}

/** Gate tracker (slice 10b). All states come from the server. */
export interface GateState {
    rows: GateRow[];
    open: boolean;
    missing: string[];
}

export interface ReviewForm {
    track: 'technical' | 'funding';
    label: string;
    outcomes: { value: string; label: string; positive: boolean }[];
    current: {
        outcome: string;
        label: string;
        /** Kyle, 2026-12-03: the CAB tick boxes (funding only). */
        ticks: FundingTicks | null;
        reason: string | null;
        vote_number: string | null;
        recorded_at: string | null;
    } | null;
}

/** Kyle, 2026-12-03 (Group E): the CAB officer's three tick boxes, any combination. */
export interface FundingTicks {
    funds_available: boolean;
    verified_by_accounts: boolean;
    virement_required: boolean;
}

export interface StaffDocument {
    id: string;
    display_name: string;
    purpose_label: string;
    version: number;
    uploaded_at: string | null;
    uploaded_by: string | null;
    visibility: 'Internal' | 'External';
    can_download: boolean;
    /** Kyle, 2026-12-09: how the View pop-up shows it; null when it can only be downloaded. */
    view_as: 'pdf' | 'image' | null;
}

export interface TimelineEntry {
    id: number;
    from_label: string | null;
    to_label: string;
    actor: string | null;
    acting_for: string | null;
    reason: string | null;
    at: string | null;
    /** Kyle, 2026-12-04: a divider drawn before this row (the retraction), else null. */
    divider: string | null;
    /** Kyle, 2026-12-08: the application as submitted before this retraction (PDF), else null. */
    copy_url?: string | null;
}

export interface AssignmentEntry {
    id: number;
    role_label: string;
    user: string | null;
    state: 'Active' | 'Completed' | 'Cancelled';
    assigned_at: string | null;
    completed_at: string | null;
}

/** Slice 10e: one destination in the Send onward panel. Everything comes from the server. */
export interface RouteDestination {
    value: 'technocrats' | 'legal' | 'ps';
    label: string;
    consequence: string;
    /** The confirm button, naming the destination. */
    button: string;
    /** False when the destination cannot be used now (for example no Legal officer assigned). */
    available: boolean;
}

/** Slice 10e: the Send onward side panel, present only for a user who may route the case now. */
export interface RoutePanel {
    destinations: RouteDestination[];
    suggested: RouteDestination['value'] | null;
    suggested_line: string | null;
    note_min: number;
    note_max: number;
    /** Last 8 history rows, newest first. */
    timeline: TimelineEntry[];
}

/** Slice 10f: the recorded letter (staff only). Dates are Y-m-d; recorded_at is ISO. */
export interface LetterRecord {
    date: string;
    reference: string | null;
    emailed_on: string | null;
    hardcopy_sent_on: string | null;
    recorded_by: string | null;
    recorded_at: string | null;
    /** Kyle, 2026-12-11: the PDF that was sent, for View Letter; null for a letter recorded by hand. */
    document_id: string | null;
}

/** NEXT-STEP-1: the server's confirmation text for one action (title, what happens, the confirm button). */
export interface ActionConfirm {
    title: string;
    body: string;
    button: string;
}

/** NEXT-STEP-1: one action this user may take now. Every string comes from the server. */
export interface NextStepAction {
    /** Which form the card opens; never shown. */
    key: string;
    label: string;
    /** Where the file goes; null when it stays with the current desk. */
    destination: string | null;
    enabled: boolean;
    disabled_reason: string | null;
    /** For a returned case: the destination value the Send Onward panel starts with. */
    route: RouteDestination['value'] | null;
    primary: boolean;
    confirm: ActionConfirm;
}

/** NEXT-STEP-1: one row of the blocker checklist. */
export interface NextStepItem {
    key: string;
    label: string;
    done: boolean;
    /** Kyle, 2026-11-26: the desk recorded an outcome (or the hardcopy is in): a green tick, whatever the outcome. */
    finished?: boolean;
    state: string;
    holder: string;
    people: string[];
    /** The inline Date Received form, only for a user who may record the hardcopy now. */
    hardcopy_form: { today: string; earliest: string | null } | null;
}

/** NEXT-STEP-1: the Next Step card at the top of the staff case page. */
export interface NextStepView {
    stage: string;
    holder: string | null;
    assigned: string[];
    since: string | null;
    since_label: string | null;
    instruction: string;
    checklist: NextStepItem[];
    actions: NextStepAction[];
    /** OVERNIGHT-2 (D4): open queries; action is the button label (forward or answer), else waiting_on says who. */
    queries: { id: string; title: string; status_label: string; waiting_on: string | null; action: string | null }[];
}

/** Kyle, 2026-12-16: a file sent with a query message (QueryView::attachments). */
export interface QueryAttachment {
    id: string;
    name: string;
    size_label: string;
    /** Null once checked; otherwise shown to its uploader only, with no link. */
    status_label: string | null;
    url: string | null;
}

/** OVERNIGHT-2 (D2): one query message as staff see it (all text from the server). */
export interface StaffQueryMessage {
    id: string;
    author: string | null;
    from_label: string;
    to_label: string;
    body: string;
    sent_on: string | null;
    held: boolean;
    state: string;
    external: boolean;
    attachments: QueryAttachment[];
    /** WORKFLOW-2 (Step 4): the author's office, Internal or External, and a plain time. */
    author_office: string;
    visibility_label: 'Internal' | 'External';
    sent_at: string | null;
    /** Only for the CMO's desk while the message is held. */
    forward: { label: string; title: string; body: string } | null;
}

export interface StaffQuery {
    id: string;
    title: string;
    /** Kyle, 2026-12-08: the subject the raiser typed, or null. */
    subject: string | null;
    route_label: string;
    status_label: string;
    status_tone: StatusTone;
    raised_by: string | null;
    raised_on: string | null;
    waiting_on: string | null;
    read_only: boolean;
    can_reply: boolean;
    /** D4: the query waits on this user's answer (the same rule as To Do and the sidebar count). */
    needs_my_answer: boolean;
    /** D4: this user (the CMO's desk) has a held message to forward. */
    needs_my_forward: boolean;
    reply_label: string;
    can_close: boolean;
    /** WORKFLOW-2 (Step 4): the thread stated plainly, worded on the server. */
    thread: StaffQueryThread;
    messages: StaffQueryMessage[];
}

export interface StaffQueryThread {
    from: string;
    to: string;
    route: string;
    via_cmo: boolean;
    /** Who holds the query now; null once closed. */
    holder: string | null;
    next_action: string;
}

export interface StaffQueries {
    queries: StaffQuery[];
    /** The routes this user may raise a query on; null when none. */
    raise: { routes: { id: number; label: string; to_vendor?: boolean }[] } | null;
}
