// Shapes of the vendor request props (app/Http/Resources/Requests). Display only:
// the server decides what is allowed and validates every save.

import { type QueryAttachment, type StatusTone } from './cases';

export type Section = 'quotations' | 'tender_awards' | 'purchase_orders' | 'stock_expiries';

export type OptionList = { value: string; label: string }[];

export interface ProcurementTypeSummary {
    code: string;
    name: string;
    category: 'PHARM' | 'NON_PHARM' | 'AD_HOC' | null; // null for the tender types and an unselected draft
    /** V2-1b: false until the vendor chooses a type ("Not selected"). */
    selected: boolean;
    /** Kyle, 2026-12-09: the type's colour (ProcurementTypeProfile::TONES), for TypeBadge; sent on the list rows. */
    tone?: string;
}

/** V2-1b: a type a request-form draft may change to (RequestDetailResource type_options). */
export interface RequestTypeOption {
    code: string;
    label: string;
    /** "Ad Hoc" for the three Ad Hoc types, else null. */
    group: string | null;
    /** V2-2c: a lucide icon name for the type card, or null. */
    icon: string | null;
    /**
     * Kyle, 2026-12-14: the reasons a combined type stands for (Emergency and Tender Unable to Supply both
     * ticked), empty for the rest. A combined type is never a card of its own: its reasons are chosen.
     */
    combines: string[];
    /**
     * Kyle, 2026-12-16: how the choice is offered under its group card: a checkbox, a radio, or 'variation' (the
     * type saved when a variation kind is chosen with nothing ticked; never shown itself). Null for the rest.
     */
    pick: 'check' | 'radio' | 'variation' | null;
}

export interface RequestSummary {
    id: string;
    reference_no: string | null;
    /** Kyle, 2026-12-09: the request pages' address key ("panadol-500mg-<id>"). */
    url_key: string;
    status_label: string;
    status_group: string;
    /** UI-4: the pill's tone, decided by the server (CaseStatus::vendorTone). */
    status_tone: StatusTone;
    /** Kyle, 2026-12-04: the vendor retracted it; edit and re-submit. */
    retracted: boolean;
    /** Kyle, 2026-12-04: it was re-submitted after a retraction (the Re-submitted badge). */
    resubmitted: boolean;
    /** Kyle, 2026-12-09: still waiting on the hardcopy (the Hardcopy Due badge). */
    hardcopy_due?: boolean;
    procurement_type: ProcurementTypeSummary;
    item_description: string | null;
    vendor_reference: string | null;
    updated_at: string | null;
    can: { edit: boolean; delete: boolean };
}

export type FieldValue = string | number | boolean | null;

export type Row = Record<string, FieldValue> & { id?: number; derived?: Record<string, string | null> };

/** V2-4 Stage B: the case hero, built by the server (CaseHero::for). Display only. */
export interface CaseHeroView {
    /** The reference number; null on a draft (the hero shows "Draft"). */
    reference: string | null;
    /** The item description, or null. */
    title: string | null;
    /** V2-4b: the page's h1: the item description, else "New Request". */
    heading: string;
    /** The type's label and lucide icon name; null while no type is chosen. */
    /** Kyle, 2026-12-09: tone is the type's colour (TypeBadge). */
    type: { label: string; icon: string; tone: string } | null;
    /** Shown in place of the type while it is null ("Not chosen yet"). */
    type_unset_label: string;
    status_label: string;
    status_tone: StatusTone;
    resubmitted: boolean;
    /** "Last saved" on a draft, "Submitted on" once submitted; the value is formatted by the server. */
    date: { label: string; value: string };
}

export interface RequestDetail extends RequestSummary {
    /** V2-4 Stage B: the case hero. */
    hero: CaseHeroView;
    requisition: Record<string, FieldValue> & { derived: { stock_on_hand: string | null; coverage_months: string | null } };
    quotations: Row[];
    tender_awards: Row[];
    purchase_orders: Row[];
    stock_expiries: Row[];
    totals: Record<Section, Record<string, string | null>>;
    /** Calendar date (Y-m-d) the Ministry received the hardcopy, or null. */
    hardcopy_received_on: string | null;
    /** Slice 10f: once the letter is issued, its date (Y-m-d) and reference; null before. */
    letter: {
        date: string;
        reference: string | null;
        /** Kyle, 2026-12-10: the signed letter to download, when it was sent here. */ document_id: string | null;
    } | null;
    /** V2-1b: request-form drafts only. The current type code and the types it may change to. */
    request_type?: string;
    type_options?: RequestTypeOption[];
}

export interface ReadinessItem {
    key: string;
    message: string;
}

export interface Readiness {
    errors: ReadinessItem[];
    warnings: ReadinessItem[];
    pending: string[];
    is_ready: boolean;
}

export interface FormConfig {
    procurement_type: ProcurementTypeSummary;
    is_pharm: boolean;
    allowed_sections: Section[];
    required_sections: Section[];
    row_caps: Partial<Record<Section, number>>;
    options: Record<'need_classification' | 'tender_outcome' | 'rfq_audience' | 'previous_price_maintained', OptionList>;
}

export interface RequestDocument {
    id: string;
    display_name: string;
    size_bytes: number;
    uploaded_at: string | null;
    version: number;
    status_label: 'Scanning' | 'Ready' | 'Rejected';
    can_download: boolean;
    can_replace: boolean;
    can_withdraw: boolean;
}

export interface DocumentGroup {
    purpose: string;
    label: string;
    hint?: string | null;
    is_required: boolean;
    /** Documents outside the type's categories ("Earlier uploads"): readable, never editable. */
    read_only?: boolean;
    documents: RequestDocument[];
}

export interface UploadRules {
    extensions: string[];
    max_size_kb: number;
}

export interface Flash {
    success: string | null;
    error: string | null;
    info: string | null;
}

/** OVERNIGHT-2 (B1): one milestone on the vendor's Progress timeline (all text from the server). */
export interface ProgressMilestone {
    key: string;
    label: string;
    /** Y-m-d, Port of Spain. */
    date: string;
    date_label: string;
}

export type VendorHistoryKind = 'action' | 'notification' | 'completed';

/** Kyle, 2026-12-16: one row of the vendor's History page (VendorHistory::days; all text from the server). */
export interface VendorHistoryEntry {
    id: string;
    kind: VendorHistoryKind;
    /** What the row was, for its icon (VendorHistory::icon). */
    icon: string;
    label: string;
    /** The document's kind, or how a completed application ended; null otherwise. */
    detail: string | null;
    /** Who in the vendor's organisation did it; null on a notification or a completion. */
    actor: string | null;
    /** How many identical events this row stands for (Group Repeated Edits); 1 when it is one event. */
    count: number;
    /** The reference, or the draft's number (DRF-2026-019) before it is submitted. */
    number: string | null;
    /** The application, or null when it no longer exists. */
    url: string | null;
    url_label: string;
    /** UTC ISO 8601. */
    at: string;
    /** Port of Spain, for display; a session's span when the row stands for several ("2:32–2:53 pm"). */
    time_label: string;
}

/** The History page's filters, as the server read them from the address. */
export interface VendorHistoryFilters {
    show: string;
    app: string | null;
    q: string;
    grouped: boolean;
}

/** One draft or application in History's "Filter By Application" list. */
export interface VendorHistoryApplication {
    id: string;
    number: string;
    item: string | null;
    /** Has a reference or an item; the others are listed as unnamed drafts. */
    named: boolean;
    status_label: string;
    status_tone: StatusTone;
    /** Events, not rows. */
    count: number;
    href: string;
    active: boolean;
}

/** One page of History, its rows grouped by day. */
export interface VendorHistoryPage {
    days: { key: string; label: string; entries: VendorHistoryEntry[] }[];
    current_page: number;
    last_page: number;
    total: number;
    /** The events this page's rows stand for. */
    events: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

/** OVERNIGHT-2 (D3): a query from the Ministry, as the vendor sees it (external, delivered messages only). */
export interface VendorQuery {
    id: string;
    title: string;
    status_label: string;
    raised_on: string | null;
    can_reply: boolean;
    /** `mine`: written by the vendor's organisation (Kyle, 2026-12-13: drawn apart from the Ministry's). */
    messages: { id: string; from_label: string; body: string; sent_on: string | null; mine: boolean; attachments: QueryAttachment[] }[];
}

/** One of the vendor's own applications in a list to choose from (Retract, Previous Ad Hoc Purchase). */
export interface ApplicationOption {
    id: string;
    reference: string | null;
    item: string | null;
    din: string | null;
    vendor_status_label: string;
}

/** "{reference} – {item}", with " (DIN {din})" when the application has one. */
export function applicationLabel(c: ApplicationOption): string {
    return `${c.reference ?? 'No reference'} – ${c.item ?? 'Not described yet'}${c.din ? ` (DIN ${c.din})` : ''}`;
}
