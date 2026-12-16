// Local state of the AD_HOC form (slice F2). The page's local state is the
// source of truth while editing; a save sends all of it, and only the ids the
// server returns (by client key) are merged back, so edits made during a save
// are never overwritten. No maths and no formatting happen here.

import { type AdHocDetail, type ChildSection, type SavedFlash } from '@/types/ad-hoc';
import { type FieldValue, type Row } from '@/types/requests';

/** A form value: text, a checkbox, or null for "never touched" (an optional yes/no). */
export type Value = string | boolean | null;

export type Values = Record<string, Value>;

export interface LocalRow {
    /** Stable local key, also sent as client_key so a new row's id can be attached. */
    key: string;
    id: number | null;
    values: Values;
}

export interface FormState {
    requisition: Values;
    /** V2-5: the variation rows are one of the row sections (sent on every save; kept while hidden, until submit). */
    rows: Record<ChildSection, LocalRow[]>;
    /** V2-5: the previous-request answer; null until answered (nothing is preselected). */
    previousRequest: boolean | null;
}

export const CHILD_SECTIONS: ChildSection[] = [
    'tender_awards',
    'purchase_orders',
    'stock_expiries',
    'quotations',
    'variation_rows',
    'requested_variations',
];

/** Request fields, in form order. Booleans stay booleans; the rest are text. */
export const REQUISITION_FIELDS = [
    'item_description',
    'strength',
    'dosage_form',
    'din',
    // Kyle, 2026-12-08: a checkbox (boolean).
    'drug_registered',
    'quantity_requested',
    'unit_of_measure',
    'tender_reference',
    'tender_cycle_start',
    'tender_cycle_end',
    'clinical_note',
    // V2-2: the tender outcome is not on the form any more (not sent, so a saved value is kept).
    'tender_issue_explanation',
    'quantity_on_order',
    'stock_location',
    'average_monthly_consumption',
    // Kyle, 2026-11-24: typed; no_stock_on_hand is set by the server from it (0 = none); never sent.
    'quantity_on_hand',
    'rfq_audience',
    'tender_price',
    'previous_price',
    'quoted_price_acceptable',
    'price_note',
    // Kyle, 2026-11-29: Tender Variation only (the server says whether it shows).
    'variation_kind',
    // Kyle, 2026-12-16: an Ad Hoc Price or Other Variation's linked earlier application (the server says whether it shows).
    'previous_case_id',
    // Kyle, 2026-11-30: every type.
    'additional_notes',
    // Kyle, 2026-11-30: Change of Manufacturer only (the server says whether it shows).
    'variation_reason',
    'variation_assessment',
    'variation_recommendation',
    'variation_conditions',
] as const;

/** Kyle, 2026-11-30: both variation tables' columns (the template's). */
const VARIATION_COLUMNS: Record<string, Value> = {
    supplier_name: '',
    correspondence_date: '',
    variation_type: '',
    variation_type_other: '',
    // Kyle, 2026-11-30: the "from" of the change; the award's on Details of Variation Requested.
    existing_detail: '',
    proposed_detail: '',
    effective_date: '',
    applicable_po: '',
    remarks: '',
};

/** Row columns per section, in table order, with the value a new row starts with. */
export const ROW_COLUMNS: Record<ChildSection, Record<string, Value>> = {
    tender_awards: {
        supplier_name: '',
        manufacturer: '',
        brand: '',
        country_of_origin: '',
        // Kyle, 2026-12-02: beside Country of Origin (they can differ).
        country_of_manufacture: '',
        quantity_awarded: '',
        unit_cost: '',
        // Kyle, 2026-11-24: typed (was the server's figure).
        percentage_awarded: '',
    },
    purchase_orders: {
        award_id: '',
        po_number: '',
        quantity_ordered: '',
        ordered_on: '',
        quantity_delivered: '',
        // 2026-11-23: the Delivery Status dropdown and the delivery date (delivery_eta / free-text status retired).
        delivery_state: '',
        // Kyle, 2026-11-25: what "Other" means (the older free-text column, written for Other only).
        delivery_status: '',
        delivery_date: '',
        delivery_note: '',
        // Kyle, 2026-12-11: asked for with a tick on the row.
        remarks: '',
    },
    // Kyle, 2026-11-26: a stock item is its drug name and expiry date. Kyle, 2026-12-02: with its
    // batch number and the quantity expiring on that date.
    stock_expiries: { item_name: '', batch_number: '', expiry_date: '', quantity: '' },
    quotations: {
        considered: true,
        is_recommended: false,
        recommended_quantity: '', // Kyle, 2026-12-15
        supplier_name: '',
        quantity_offered: '',
        unit_price: '',
        quantity_available_now: '',
        lead_time_days: '',
        brand: '',
        manufacturer: '',
        country_of_origin: '',
        country_of_manufacture: '', // Kyle, 2026-12-02
        // Kyle, 2026-12-02: the VAT % NIPDEC types (was a VAT tick at a fixed rate).
        vat_rate: '',
        remarks: '',
        reason_accepted_excluded: '',
    },
    // V2-5: Subsequently Approved by MoH.
    // Kyle, 2026-11-30: the template's columns.
    variation_rows: VARIATION_COLUMNS,
    // Kyle, 2026-11-30: Details of Variation Requested, the same columns.
    requested_variations: VARIATION_COLUMNS,
};

let counter = 0;

/** A random local key. Not crypto: the page may be served without a secure context. */
export function newKey(): string {
    counter += 1;

    return `r${Date.now().toString(36)}${counter.toString(36)}${Math.random().toString(36).slice(2, 8)}`;
}

export function newRow(section: ChildSection): LocalRow {
    return { key: newKey(), id: null, values: { ...ROW_COLUMNS[section] } };
}

function toValue(value: FieldValue | undefined, template: Value): Value {
    if (typeof template === 'boolean') {
        return typeof value === 'boolean' ? value : template;
    }
    if (value === null || value === undefined) {
        return template === null ? null : '';
    }

    return String(value);
}

/** The form's starting state from the saved request. Each table starts with one row. */
export function initialState(detail: AdHocDetail): FormState {
    const requisition: Values = {};
    for (const field of REQUISITION_FIELDS) {
        // Kyle, 2026-12-15: Qty Requested shows as typed ("500 Boxes of 10"); older requests have only the number.
        const value =
            field === 'quantity_requested' ? (detail.requisition.quantity_requested_text ?? detail.requisition[field]) : detail.requisition[field];
        if (field === 'quoted_price_acceptable' || field === 'drug_registered') {
            requisition[field] = typeof value === 'boolean' ? value : null;
        } else {
            requisition[field] = value === null || value === undefined ? '' : String(value);
        }
    }

    const rows = {} as Record<ChildSection, LocalRow[]>;
    for (const section of CHILD_SECTIONS) {
        const template = ROW_COLUMNS[section];
        const saved = (detail[section] as Row[]).map((row) => ({
            key: newKey(),
            id: typeof row.id === 'number' ? row.id : null,
            values: Object.fromEntries(Object.entries(template).map(([name, start]) => [name, toValue(row[name], start)])),
        }));
        rows[section] = saved.length > 0 ? saved : [newRow(section)];
    }

    return { requisition, rows, previousRequest: detail.previous_request_in_cycle ?? null };
}

const blankToNull = (value: Value) => (typeof value === 'string' && value.trim() === '' ? null : value);

/** The save payload: every field and every row (rows missing from it are deleted by the server). */
export function toPayload(state: FormState): Record<string, unknown> {
    const requisition = Object.fromEntries(Object.entries(state.requisition).map(([name, value]) => [name, blankToNull(value)]));

    const payload: Record<string, unknown> = { requisition, previous_request_in_cycle: state.previousRequest };
    for (const section of CHILD_SECTIONS) {
        payload[section] = state.rows[section].map((row) => {
            const values: Record<string, unknown> = Object.fromEntries(Object.entries(row.values).map(([name, value]) => [name, blankToNull(value)]));
            // Kyle, 2026-11-26: no Considered tick any more; every quotation is considered.
            if (section === 'quotations') {
                values.considered = true;
            }
            if ('award_id' in values) {
                values.award_id = values.award_id === null ? null : Number(values.award_id);
            }

            return { ...(row.id !== null ? { id: row.id } : {}), client_key: row.key, ...values };
        });
    }

    return payload;
}

/**
 * Merges a save's result into the current local state: attaches new ids by
 * client key, and clears the id of a row the server no longer has (a blank
 * row it dropped). Values are never touched.
 */
export function mergeSaved(state: FormState, saved: SavedFlash): FormState {
    const rows = { ...state.rows };
    for (const section of CHILD_SECTIONS) {
        const kept = saved.row_ids[section];
        rows[section] = state.rows[section].map((row) => {
            let id: number | null = row.id ?? saved.id_map[row.key] ?? null;
            if (id !== null && kept !== undefined && !kept.includes(id)) {
                id = null; // dropped as blank (or removed): the next save inserts it again if it gets values
            }

            return id === row.id ? row : { ...row, id };
        });
    }

    return { ...state, rows };
}

/** DOM id of a field: request fields, row cells and table-level targets. */
export const fieldId = {
    requisition: (name: string) => `f-requisition-${name}`,
    cell: (section: ChildSection, key: string, name: string) => `f-${section}-${key}-${name}`,
    /** FORM-ERR-1: a row's one error list (RowErrorList). */
    rowErrors: (section: ChildSection, key: string) => `f-${section}-${key}-errors`,
    table: (section: ChildSection | 'documents') => `f-${section}`,
};

/**
 * Kyle, 2026-12-14: a Tender Excess's quotations are its awards': one per award, with the locked
 * columns copied from it (quotation column => award column; Unit Price is the award's Unit Cost).
 * With one award its quotation is recommended. The server does the same on every save
 * (ExcessQuotations). Kyle, 2026-12-15: no Tender Price any more (no Price Comparison).
 *
 * Kyle, 2026-12-16: a quotation belongs to its supplier, not to a position: first the award with all
 * the same copied values, then the same supplier name, then whichever is left (a renamed supplier).
 */
export function quotationsFromAwards(state: FormState, locked: Record<string, string>): FormState {
    const columns = Object.entries(locked);
    const free = [...state.rows.tender_awards];
    const single = free.length === 1;
    const textOf = (value: Value | undefined) => String(value ?? '');
    const nameOf = (row: LocalRow) => textOf(row.values.supplier_name).trim().toLowerCase();
    const rules: ((quotation: LocalRow, award: LocalRow) => boolean)[] = [
        (quotation, award) => columns.every(([column, from]) => textOf(quotation.values[column]) === textOf(award.values[from])),
        (quotation, award) => nameOf(quotation) !== '' && nameOf(quotation) === nameOf(award),
        () => true,
    ];
    const awardOf = new Map<string, LocalRow>();
    for (const matches of rules) {
        for (const quotation of state.rows.quotations) {
            if (awardOf.has(quotation.key)) continue;
            const at = free.findIndex((award) => matches(quotation, award));
            if (at >= 0) awardOf.set(quotation.key, free.splice(at, 1)[0]);
        }
    }

    const copy = (row: LocalRow, award: LocalRow): LocalRow => {
        const values: Values = { ...row.values };
        for (const [column, from] of columns) {
            values[column] = award.values[from] ?? '';
        }
        if (single) {
            values.is_recommended = true;
        }

        return { ...row, values };
    };
    const quotations = [
        ...state.rows.quotations.flatMap((row) => {
            const award = awardOf.get(row.key);

            return award ? [copy(row, award)] : [];
        }),
        ...free.map((award) => copy(newRow('quotations'), award)),
    ];

    return { ...state, rows: { ...state.rows, quotations } };
}

/** Kyle, 2026-12-16: choosing another awarded supplier on a Tender Excess quotation swaps the two suppliers; what was typed stays in place. */
export function swapSuppliers(state: FormState, locked: Record<string, string>, key: string, otherKey: string): FormState {
    const one = state.rows.quotations.find((row) => row.key === key);
    const other = state.rows.quotations.find((row) => row.key === otherKey);
    if (!one || !other || one === other) return state;
    const take = (row: LocalRow, from: LocalRow): LocalRow => ({
        ...row,
        values: { ...row.values, ...Object.fromEntries(Object.keys(locked).map((column) => [column, from.values[column] ?? ''])) },
    });
    const quotations = state.rows.quotations.map((row) => (row === one ? take(one, other) : row === other ? take(other, one) : row));

    return { ...state, rows: { ...state.rows, quotations } };
}
