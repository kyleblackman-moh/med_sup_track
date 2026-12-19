// Props of the AD_HOC single-page form (slice F2). Display only: the server
// validates every save, computes every figure and decides what is complete.

import { type ApplicationOption, type DocumentGroup, type OptionList, type RequestDetail, type Row, type UploadRules } from './requests';

export type ChildSection = 'tender_awards' | 'purchase_orders' | 'stock_expiries' | 'quotations' | 'variation_rows' | 'requested_variations';

export interface SectionIssue {
    /** Readiness key, for example "tender_awards.0.unit_cost". */
    key: string;
    /** The key without the row index, for example "tender_awards.unit_cost". */
    field: string;
    /** The saved row the issue is about, or null. */
    row_id: number | null;
    message: string;
}

/** Server-computed AD_HOC figures (RequestDetailResource "figures"). */
export interface AdHocFigures {
    suppliers_awarded: number;
    quotations_received: number;
    quotations_considered: number;
    recommended_unit_price: string | null;
    total_cost: string | null;
    price_change_vs_tender_percent: string | null;
    price_change_vs_previous_percent: string | null;
}

export type AdHocDetail = Omit<RequestDetail, 'requisition'> & {
    requisition: RequestDetail['requisition'];
    figures: AdHocFigures | null;
    /** V2-5: "Was a request previously made in this current tender cycle?"; null = not answered. */
    previous_request_in_cycle: boolean | null;
    /** V2-5: Subsequently Approved by MoH, in saved order. */
    variation_rows: Row[];
    /** Kyle, 2026-11-30: Details of Variation Requested (Change of Manufacturer), in saved order. */
    requested_variations: Row[];
};

export interface AdHocConfig {
    /** V2-3: no tender outcome; awards and orders never depend on it. */
    options: {
        rfq_audience: OptionList;
        delivery_state: OptionList;
        variation_kind: OptionList;
        /** Kyle, 2026-11-30: is_price marks the Change of Price types. */
        variation_type: (OptionList[number] & { is_price?: boolean })[];
    };
    row_caps: Record<ChildSection, number>;
    /** Kyle, 2026-12-14: Tender Excess: one quotation per award, these columns copied (quotation column => award column). */
    quotations_from_awards: { types: string[]; locked: Record<string, string> };
    max_lengths: Record<string, number>;
    uploads: UploadRules;
    /** FORM-SAVE-1: fixed notices worded by the server (FormWording). */
    messages: { leave_unsaved: string; type_saved_others_pending: string };
}

/** The "saved" flash after an autosave: new row ids by client key, and the saved rows' ids. */
/** FORM-SAVE-1: a field a draft save left out (RequestController, FormWording::notSaved), in form order. */
export interface NotSavedItem {
    /** The payload key ("requisition.quantity_requested", "quotations.0.unit_price"). */
    key: string;
    section: FormSectionKey;
    section_label: string;
    message: string;
}

export interface SavedFlash {
    id_map: Record<string, number>;
    row_ids: Partial<Record<ChildSection, number[]>>;
    saved_at: string;
    /** FORM-SAVE-1 (A2): what this save left out; empty when everything was saved. */
    not_saved?: NotSavedItem[];
    /** The server's status line for a partial save ("Saved. 2 fields need attention and were not saved yet."), else null. */
    status?: string | null;
    /** The server's summary heading for what was left out ("2 Things Need Fixing Before You Can Submit"), else null. */
    heading?: string | null;
}

/** V2-1 "request_sections": the sections the draft's type shows, in order (RequestSections). */
export interface RequestSectionStatus {
    key: FormSectionKey;
    label: string;
    optional: boolean;
    /** V2-1c: "Choose a request type" while the section waits for the type, else null. */
    note: string | null;
    anchor: string;
    complete: boolean;
    issues: SectionIssue[];
}

export interface AdHocPageProps {
    case: AdHocDetail;
    request_sections: RequestSectionStatus[];
    /** V2-2: numbered sections, display strings and the expiry warning. */
    form: RequestFormView;
    config: AdHocConfig;
    documents: DocumentGroup[];
    /** Kyle, 2026-12-16: the vendor's own sent Ad Hoc applications, and the upload of an earlier one (null: the type has none). */
    previous_purchases: ApplicationOption[];
    previous_upload: DocumentGroup | null;
    saved: SavedFlash | null;
    hardcopy_notice: string;
    /** Kyle, 2026-12-15: DRF-2026-019, until the request has a reference number. */
    draft_number: string | null;
    can: { edit: boolean; delete: boolean; submit: boolean; requests: boolean };
    errors: Record<string, string>;
}

/** V2-2: the request form's sections, in form order (RequestFormView). */
export type FormSectionKey =
    | 'request_type'
    | 'item_tender'
    | 'variation_details'
    | 'awarded_supplier'
    | 'existing_arrangement'
    // Kyle, 2026-12-16: an Ad Hoc Price or Other Variation, instead of the awards and the orders.
    | 'previous_purchase'
    | 'stock'
    | 'quotation_comparison'
    // Kyle, 2026-11-30: Tender Variation, Change of Manufacturer/Country of Origin.
    | 'variation_requested'
    | 'variation_assessment'
    | 'variation_recommendation'
    | 'approval_sought'
    | 'additional_notes'
    | 'documents';

export type FormSectionState = 'complete' | 'incomplete' | 'optional' | 'blocked';

export interface FormSectionView {
    key: FormSectionKey;
    label: string;
    /** Position among the visible sections; null when hidden. */
    number: number | null;
    visible: boolean;
    state: FormSectionState;
    /** Why the section is blocked ("Choose a request type"), else null. */
    note: string | null;
    /** Field key => must be filled in to submit. True: the control carries aria-required (V2-4b: no "(optional)" label). */
    required: Record<string, boolean>;
}

/** V2-2: server-formatted values (RequestFormView "display"). */
export interface FormDisplay {
    stock_total: string;
    days_on_hand: string;
    awards_total: string;
    /** The recommended quotation(s)' Total Price, VAT included (server formatted). */
    total_cost: string;
    /** V2-3: "12.50%", or a dash. */
    price_change_vs_tender: string;
    price_change_vs_previous: string;
    rows: {
        tender_awards: { id: number; percentage: string; line_cost: string }[];
        purchase_orders: { id: number; quantity_outstanding: string }[];
        quotations: { id: number; subtotal: string; vat: string; total_price: string }[];
        /** Kyle, 2026-11-26: "May expire before usage" or "Expired" at the end of the row, else null. */
        /** Kyle, 2026-12-02: days_remaining is "45 days", "Expires today" or "Expired". */
        stock_expiries: { id: number; expiry_date: string; days_remaining: string; note: string | null }[];
    };
}

/** V2-2: the expiry warning (ExpiryRisk), as display strings. */
export interface FormExpiry {
    days_on_hand: string;
    at_risk: { batch: string; quantity: string; expiry_date: string; cover_days: string; days_to_expiry: string }[];
    expired: { batch: string; quantity: string; expiry_date: string }[];
}

export interface RequestFormView {
    sections: FormSectionView[];
    display: FormDisplay;
    expiry: FormExpiry;
    /** FORM-SAVE-1 (A5d): "3 Things Need Fixing Before You Can Submit", or null when nothing blocks. */
    issue_heading: string | null;
    /**
     * Kyle, 2026-12-09: the sections each request type would show (the server's own lists), so the form
     * switches the moment a type or the previous-request answer changes. Keyed by type code ('' = none),
     * then "yes" (previous request answered Yes) or "other".
     */
    layouts?: Record<string, Record<'yes' | 'other', FormLayout>>;
    /** Kyle, 2026-12-16: type => variation kind => the key of `layouts` that pair uses, where it is not the type's own. */
    layout_codes?: Record<string, Record<string, string>>;
}

/** One type's sections, in form order (RequestFormView::layouts). */
export interface FormLayout {
    sections: { key: FormSectionKey; label: string; optional: boolean; note: string | null; required: Record<string, boolean> }[];
    shows_previous_orders: boolean;
}
