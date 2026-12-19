import { EntrySheet } from '@/components/ui/entry-sheet';
import { RowErrorList } from '@/components/ui/entry-table';
import { QuotationTotals } from '@/components/ui/quotation-totals';
import { withDollar } from '@/lib/money';
import { quantityNumber } from '@/lib/quantity-text';
import { quotationPrice } from '@/lib/quotation-price';
import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';
import { collectRowErrors, EntryInlineCheck } from './entry-fields';
import { FieldGrid, FieldHint, Figure, GridRow, inputClass, selectClass, TableError, TextAreaField, TextField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';
import { MoneyInput } from './money-input';
import { PriceSection } from './price-section';
import { AddRowButton, RemoveRowButton, RowsNote } from './row-controls';

/**
 * Backlog v0.4 (2026-11-25): each quotation is one supplier block, a small
 * table, in the comparison order: the Supplier in the header (with the narrow
 * Considered and Recommended controls and remove), then two table lines, each
 * a row of column headers over a row of fields:
 *   Quantity | Unit Price | Ex Stock | Lead Time | Brand | Manufacturer | Country of Origin
 *   Remarks (the whole line)
 * Kyle, 2026-11-25: Subtotal, VAT and Total Price Incl. VAT sit under the
 * table as the block's totals (QuotationTotals), read-only and worked out live
 * (lib/quotation-price.ts). The layout is EntrySheet
 * (components/ui/entry-sheet.tsx); the test reads SHEET_LINES.
 *
 * Kyle, 2026-11-26: no Considered tick (every quotation is considered; the
 * save sends it so). The recommended quotation asks for its Reason for
 * Justification under its totals, required by the server.
 *
 * Kyle, 2026-11-29: Lead Time is free text ("2-3 weeks"); labelled Lead Time (Days) since 2026-12-15.
 *
 * Kyle, 2026-12-15: Recommended is a checkbox on every quotation, so more than one may be
 * recommended; each then asks for its Qty Recommended and its reason.
 *
 * Kyle, 2026-12-02: VAT is typed as a percentage on each quotation (VAT %; the
 * tick is gone): VAT = Subtotal x VAT % / 100, none when blank. Country of
 * Manufacture beside Country of Origin. The RFQ always goes to all registered
 * suppliers, so it is a fixed line, not a choice.
 */
const SHEET_LINES: { key: string; label: string; span: number }[][] = [
    // Kyle, 2026-12-09: one line: the narrow number columns, then where it is made; Remarks on its own line.
    [
        { key: 'quantity_offered', label: 'Qty (Bid)', span: 1 },
        { key: 'unit_price', label: 'Unit Price', span: 1 },
        { key: 'vat_rate', label: 'VAT %', span: 1 },
        { key: 'quantity_available_now', label: 'Ex Stock', span: 1 },
        { key: 'lead_time_days', label: 'Lead Time (Days)', span: 1 },
        { key: 'brand', label: 'Brand', span: 1 },
        { key: 'manufacturer', label: 'Manufacturer', span: 1 },
        { key: 'country_of_origin', label: 'Country of Origin', span: 1 },
        { key: 'country_of_manufacture', label: 'Country of Manufacture', span: 1 },
    ],
    [{ key: 'remarks', label: 'Remarks', span: 1 }],
];

/** Kyle, 2026-12-10: what is being quoted, read from Item Details as it is typed there. */
const ITEM_FACTS = [
    { name: 'din', label: 'DIN', width: 'sm' },
    { name: 'dosage_form', label: 'Dosage Form', width: 'sm' },
    { name: 'strength', label: 'Strength', width: 'sm' },
    { name: 'unit_of_measure', label: 'Unit of Measure', width: 'sm' },
    { name: 'clinical_note', label: 'Clinical Importance (Purpose of Drugs)', width: 'full' },
] as const;

/** Every message of an entry in one list under it, in the order the block shows the fields. */
const ERROR_ORDER = [
    'id',
    'supplier_name',
    'is_recommended',
    'recommended_quantity',
    'quantity_offered',
    'unit_price',
    'vat_rate',
    'quantity_available_now',
    'lead_time_days',
    'brand',
    'manufacturer',
    'country_of_origin',
    'country_of_manufacture',
    'remarks',
    'reason_accepted_excluded',
];

/**
 * V2-2 section "Quotation comparison": who received the RFQ, one supplier
 * block per quotation (the Reason for Justification under the recommended
 * one's table), and the server's total cost. The optional price comparison
 * (fields of this section on the server) follows. Presentation only: the
 * server requires one recommended quotation and its justification.
 */
export function QuotationSection({ api }: { api: FormApi }) {
    const { state, config } = api;
    const rows = state.rows.quotations;
    const optional = (name: string) => api.optional('quotation_comparison', name);
    const cap = config.row_caps.quotations;
    const tableError = [api.tableError('quotations'), api.tableError('quotations.recommended')].filter(Boolean).join(' ');
    // Kyle, 2026-12-15: the number in the typed Qty Requested ("500 Boxes of 10" => 500).
    const requested = quantityNumber(text(state.requisition.quantity_requested));
    const qtyHintId = 'quotations-qty-hint';
    // Kyle, 2026-12-14: Tender Excess: the awards' quotations, their supplier details copied and read-only.
    const fromAwards = api.quotationsFromAwards;
    // Kyle, 2026-12-15: the vendor types each quotation's Qty, except on a Tender Excess, where it is the Qty Requested
    // (Kyle, 2026-12-10: the Tender Variation template has no Qty Requested, so it is typed there too).
    const qtyTyped = !fromAwards || api.optional('item_tender', 'quantity_requested') === undefined;
    const lockedHintId = 'quotations-locked-hint';
    // Kyle, 2026-12-16: the awarded suppliers, one quotation each; the brand tells two awards of one supplier apart.
    const supplierOf = (row: (typeof rows)[number]) => text(row.values.supplier_name).trim();
    const supplierOptions = rows
        .map((row) => {
            const name = supplierOf(row) || 'Not named yet';
            const brand = text(row.values.brand).trim();
            const repeated = rows.filter((other) => supplierOf(other).toLowerCase() === supplierOf(row).toLowerCase()).length > 1;

            return { key: row.key, label: repeated && brand ? `${name} (${brand})` : name };
        })
        .sort((a, b) => a.label.localeCompare(b.label));
    const isLocked = (name: string) => fromAwards && name in config.quotations_from_awards.locked;

    return (
        <FieldGrid>
            <GridRow>
                <FieldGrid as="dl">
                    {ITEM_FACTS.map(({ name, label, width }) => (
                        <Figure
                            key={name}
                            width={width}
                            label={label}
                            value={<span className="break-words whitespace-pre-line">{text(state.requisition[name]).trim() || '—'}</span>}
                        />
                    ))}
                </FieldGrid>
            </GridRow>

            {/* Kyle, 2026-12-02: one audience only, so a fixed line (the server records it). */}
            <GridRow>
                <dl className="flex flex-wrap gap-x-2 text-sm">
                    <dt className="font-semibold capitalize">RFQ Sent To:</dt>
                    <dd>{config.options.rfq_audience[0]?.label}</dd>
                </dl>
            </GridRow>

            <GridRow>
                <div id={fieldId.table('quotations')} tabIndex={-1} className="grid gap-2 outline-none">
                    <FieldHint>
                        {fromAwards
                            ? 'One block per awarded supplier. Tick Recommended on each quotation you recommend, then give the quantity and the reason.'
                            : 'One block per supplier. Tick Recommended on each quotation you recommend, then give the quantity and the reason.'}
                    </FieldHint>
                    {fromAwards && (
                        <FieldHint hintId={lockedHintId}>
                            Unit Price, Brand, Manufacturer and both countries come from Awarded Supplier. Change them there. Each awarded supplier
                            has one block; choosing another supplier swaps the two.
                        </FieldHint>
                    )}
                    <FieldHint hintId={qtyHintId}>
                        {qtyTyped ? 'Enter the Qty each supplier quoted for.' : "Each quotation's Qty is the Qty Requested in Item Details."}
                    </FieldHint>
                    <TableError message={tableError || undefined} />
                    <div role="group" aria-label="Quotations Received" className="divide-accent grid divide-y">
                        {rows.length === 0 && (
                            <div className="border-base-300 rounded-box border border-dashed">
                                <RowsNote>{fromAwards ? 'Add an awarded supplier first.' : 'No quotations yet.'}</RowsNote>
                            </div>
                        )}
                        {rows.map((row, index) => {
                            const rowLabel = `Quotation Row ${index + 1}`;
                            const id = (name: string) => fieldId.cell('quotations', row.key, name);
                            // FORM-ERR-1 (A): every message of the entry in one list, at the bottom of its block.
                            const errorsId = fieldId.rowErrors('quotations', row.key);
                            const errors = collectRowErrors(ERROR_ORDER, (name) => api.cellError('quotations', row, index, name));
                            const labelOf = (name: string) =>
                                SHEET_LINES.flat().find((c) => c.key === name)?.label ??
                                (name === 'recommended_quantity' ? 'Qty Recommended' : 'Supplier');
                            const input = (name: string, kind: 'text' | 'decimal' | 'integer' = 'text', maxLength?: number) => {
                                const error = api.cellError('quotations', row, index, name);
                                if (isLocked(name)) {
                                    return lockedInput(name);
                                }

                                return (
                                    <input
                                        id={id(name)}
                                        type="text"
                                        // FORM-ERR-1 (E): a keyboard hint only; the server validates and owns the message.
                                        inputMode={kind === 'decimal' ? 'decimal' : kind === 'integer' ? 'numeric' : undefined}
                                        maxLength={maxLength}
                                        value={text(row.values[name])}
                                        className={inputClass(Boolean(error))}
                                        aria-label={`${labelOf(name)}, ${rowLabel}`}
                                        aria-required={optional(`quotations.${name}`) === false ? true : undefined}
                                        aria-invalid={error ? true : undefined}
                                        aria-describedby={error ? errorsId : undefined}
                                        onChange={(e) => api.setCell('quotations', row.key, name, e.target.value)}
                                    />
                                );
                            };
                            // Kyle, 2026-12-14: copied from the award; read-only, so the value is shown, not typed.
                            const lockedInput = (name: string, display?: string) => (
                                <input
                                    id={id(name)}
                                    type="text"
                                    readOnly
                                    value={display ?? text(row.values[name])}
                                    className={cn(inputClass(false), 'bg-base-200', name === 'unit_price' && 'tabular-nums')}
                                    aria-label={`${labelOf(name)}, ${rowLabel}`}
                                    aria-describedby={lockedHintId}
                                />
                            );
                            const recommended = row.values.is_recommended === true;
                            // Live as the vendor types: the server's rule (quotation-price.ts), at the VAT % typed.
                            const vatPercent = text(row.values.vat_rate).trim();
                            // Kyle, 2026-12-02: the Qty is the Qty Requested (the server copies it on save), not typed.
                            const price = quotationPrice(
                                qtyTyped ? text(row.values.quantity_offered).trim() : requested,
                                text(row.values.unit_price),
                                vatPercent,
                            );
                            const cells: Record<string, ReactNode> = {
                                quantity_offered: qtyTyped ? (
                                    input('quantity_offered', 'decimal')
                                ) : (
                                    <input
                                        id={id('quantity_offered')}
                                        type="text"
                                        readOnly
                                        value={requested}
                                        placeholder="Qty Requested"
                                        className={cn(inputClass(false), 'bg-base-200 tabular-nums')}
                                        aria-label={`${labelOf('quantity_offered')}, ${rowLabel}`}
                                        aria-describedby={qtyHintId}
                                    />
                                ),
                                unit_price: isLocked('unit_price') ? (
                                    lockedInput('unit_price', withDollar(text(row.values.unit_price)))
                                ) : (
                                    <MoneyInput
                                        id={id('unit_price')}
                                        value={text(row.values.unit_price)}
                                        className={cn(inputClass(Boolean(api.cellError('quotations', row, index, 'unit_price'))), 'tabular-nums')}
                                        aria-label={`${labelOf('unit_price')}, ${rowLabel}`}
                                        aria-required={optional('quotations.unit_price') === false ? true : undefined}
                                        aria-invalid={api.cellError('quotations', row, index, 'unit_price') ? true : undefined}
                                        aria-describedby={api.cellError('quotations', row, index, 'unit_price') ? errorsId : undefined}
                                        onChange={(value) => api.setCell('quotations', row.key, 'unit_price', value)}
                                    />
                                ),
                                vat_rate: input('vat_rate', 'decimal'),
                                quantity_available_now: input('quantity_available_now', 'decimal'),
                                lead_time_days: input('lead_time_days', 'text', config.max_lengths.lead_time_days),
                                brand: input('brand', 'text', 200),
                                manufacturer: input('manufacturer', 'text', 200),
                                country_of_origin: input('country_of_origin', 'text', 100),
                                country_of_manufacture: input('country_of_manufacture', 'text', 100),
                                remarks: input('remarks', 'text', 255),
                            };

                            return (
                                <EntrySheet
                                    key={row.key}
                                    label={rowLabel}
                                    // Kyle, 2026-11-26: the coloured edge; full colour on the recommended quotation.
                                    accent={recommended ? 'strong' : 'soft'}
                                    badge={`Quotation ${index + 1}`}
                                    title={
                                        <>
                                            <label htmlFor={id('supplier_name')} className="shrink-0 text-sm font-semibold capitalize">
                                                Supplier
                                            </label>
                                            {fromAwards ? (
                                                <select
                                                    id={id('supplier_name')}
                                                    className={selectClass(false)}
                                                    value={row.key}
                                                    aria-label={`Supplier, ${rowLabel}`}
                                                    aria-describedby={lockedHintId}
                                                    onChange={(e) => api.swapQuotationSuppliers(row.key, e.target.value)}
                                                >
                                                    {supplierOptions.map((option) => (
                                                        <option key={option.key} value={option.key}>
                                                            {option.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            ) : (
                                                input('supplier_name', 'text', 200)
                                            )}
                                        </>
                                    }
                                    controls={
                                        <div role="group" aria-label={`Choices, ${rowLabel}`} className="flex flex-wrap items-center gap-x-4">
                                            <EntryInlineCheck
                                                id={id('is_recommended')}
                                                label="Recommended"
                                                rowLabel={rowLabel}
                                                type="checkbox"
                                                checked={recommended}
                                                onChange={(checked) => api.setCell('quotations', row.key, 'is_recommended', checked)}
                                            />
                                        </div>
                                    }
                                    remove={
                                        // Kyle, 2026-12-14: on a Tender Excess a quotation goes with its award.
                                        !fromAwards && (
                                            <RemoveRowButton
                                                label={`Remove Quotation Row ${index + 1}`}
                                                onClick={() => api.removeRow('quotations', row.key)}
                                            />
                                        )
                                    }
                                    lines={SHEET_LINES.map((line) =>
                                        line.map((column) => ({
                                            ...column,
                                            htmlFor: id(column.key),
                                            content: cells[column.key],
                                        })),
                                    )}
                                    below={
                                        <>
                                            <QuotationTotals label={rowLabel} price={price} chargesVat={vatPercent !== ''} />
                                            {
                                                // Kyle, 2026-11-26: only for the recommended quotation; no space otherwise.
                                                recommended && (
                                                    <FieldGrid>
                                                        <TextField
                                                            width="sm"
                                                            id={id('recommended_quantity')}
                                                            label="Qty Recommended"
                                                            inputMode="decimal"
                                                            value={text(row.values.recommended_quantity)}
                                                            onChange={(value) => api.setCell('quotations', row.key, 'recommended_quantity', value)}
                                                            error={api.cellError('quotations', row, index, 'recommended_quantity')}
                                                            optional={optional('quotations.recommended_quantity')}
                                                            hint="Leave blank to recommend the whole Qty (Bid)."
                                                        />
                                                        <TextAreaField
                                                            width="full"
                                                            id={id('reason_accepted_excluded')}
                                                            label="Reason for Justification"
                                                            srLabelSuffix={`, ${rowLabel}`}
                                                            rows={2}
                                                            maxLength={config.max_lengths.reason_accepted_excluded}
                                                            value={text(row.values.reason_accepted_excluded)}
                                                            onChange={(value) =>
                                                                api.setCell('quotations', row.key, 'reason_accepted_excluded', value)
                                                            }
                                                            error={api.cellError('quotations', row, index, 'reason_accepted_excluded')}
                                                            errorListId={errorsId}
                                                            optional={optional('quotations.reason_accepted_excluded')}
                                                            hint={`Why this quotation is recommended. Up to ${config.max_lengths.reason_accepted_excluded} characters.`}
                                                        />
                                                    </FieldGrid>
                                                )
                                            }
                                            {/* FORM-ERR-1 (A): the entry's one error list. */}
                                            <RowErrorList id={errorsId} errors={errors} />
                                        </>
                                    }
                                />
                            );
                        })}
                        {/* Kyle, 2026-12-14: no Add Quotation on a Tender Excess (one per award). */}
                        {!fromAwards && (
                            <div className="pt-3">
                                <AddRowButton
                                    label="Add Quotation"
                                    disabled={rows.length >= cap}
                                    cap={cap}
                                    onClick={() => api.addRow('quotations')}
                                />
                            </div>
                        )}
                    </div>
                </div>
            </GridRow>

            <GridRow>
                <PriceSection api={api} />
            </GridRow>
        </FieldGrid>
    );
}
