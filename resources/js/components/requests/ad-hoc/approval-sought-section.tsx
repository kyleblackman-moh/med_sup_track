import { type OptionList } from '@/types/requests';
import { text, type FormApi } from './form-api';
import { type FormState } from './form-state';

export interface ApprovalRow {
    key: string;
    itemName: string;
    din: string;
    supplier: string;
    variation: string;
    applicablePo: string;
    effective: string;
}

const COLUMNS: { key: Exclude<keyof ApprovalRow, 'key'>; label: string }[] = [
    { key: 'itemName', label: 'Item Description' },
    { key: 'din', label: 'DIN' },
    { key: 'supplier', label: 'Supplier' },
    { key: 'variation', label: 'Variation Approved' },
    { key: 'applicablePo', label: 'Applicable Quantity / PO(s)' },
    { key: 'effective', label: 'Effective Period / Date' },
];

const EMPTY = '—';

/** 'YYYY-MM-DD' as the server shows dates ("1 Jan 2027"); a dash when not chosen. */
function day(value: string): string {
    return value
        ? new Date(`${value}T12:00:00Z`).toLocaleDateString('en-GB', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' })
        : EMPTY;
}

/**
 * Kyle, 2026-11-30: one line per requested variation, from the item and
 * Details of Variation Requested, as typed (the server's
 * RequestSummary::approvalSought builds the same lines for review and print).
 */
export function approvalRows(state: FormState, types: OptionList): ApprovalRow[] {
    const or = (value: string) => value.trim() || EMPTY;
    const itemName = or(text(state.requisition.item_description));
    const din = or(text(state.requisition.din));

    return state.rows.requested_variations.map((row) => {
        const code = text(row.values.variation_type);
        const type =
            code === 'OTHER' ? text(row.values.variation_type_other).trim() || 'Other' : (types.find((t) => t.value === code)?.label ?? code);
        // Kyle, 2026-11-30: "from Allergan Inc. to AbbVie Ltd." (CaseVariationRow::changeText).
        const existing = text(row.values.existing_detail).trim();
        const proposed = text(row.values.proposed_detail).trim();
        const change = existing && proposed ? `from ${existing} to ${proposed}` : proposed || (existing ? `from ${existing}` : '');
        const variation = [type, change].filter(Boolean).join(': ');

        return {
            key: row.key,
            itemName,
            din,
            supplier: or(text(row.values.supplier_name)),
            variation: variation || EMPTY,
            applicablePo: or(text(row.values.applicable_po)),
            effective: day(text(row.values.effective_date)),
        };
    });
}

/**
 * Kyle, 2026-11-30: section "Approval Sought" of the Tender Variation template.
 * Read-only and never saved: worked out live from sections 1 and 4.
 */
export function ApprovalSoughtSection({ api }: { api: FormApi }) {
    const rows = approvalRows(api.state, api.config.options.variation_type).filter((row) => row.supplier !== EMPTY || row.variation !== EMPTY);

    if (rows.length === 0) {
        return <p className="text-base-content/70 text-sm">Add a requested variation to see it here.</p>;
    }

    return (
        <div className="border-base-300 rounded-box overflow-x-auto border">
            <table className="table-sm table">
                <caption className="sr-only">Approval Sought</caption>
                <thead>
                    <tr className="capitalize">
                        {COLUMNS.map((column) => (
                            <th key={column.key} scope="col">
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.key}>
                            {COLUMNS.map((column) => (
                                <td key={column.key} className="break-words tabular-nums">
                                    {row[column.key]}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
