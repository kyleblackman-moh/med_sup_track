import { DatePicker, todayInPortOfSpain } from '@/components/ui/date-picker';
import { EntryCell, EntryRow, EntryTable, type EntryColumn, type EntryWidth } from '@/components/ui/entry-table';
import { ENTRY_INPUT_PAD } from '@/components/ui/field-width';
import { cn } from '@/lib/utils';
import type { ChildSection } from '@/types/ad-hoc';
import { X } from 'lucide-react';
import { useEffect } from 'react';
import { collectRowErrors, EntryInput, EntryTextArea } from './entry-fields';
import { FieldHint, inputClass, selectClass, TableError } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId, type LocalRow } from './form-state';
import { AddRowButton, RemoveRowButton, RowsNote } from './row-controls';

/** Text limits of the columns (RequisitionRules, variation rows). */
const MAX = { supplier_name: 200, variation_type_other: 200, existing_detail: 500, proposed_detail: 500, applicable_po: 100, remarks: 255 };

/** Kyle, 2026-11-30: both variation tables share the template's columns, in this order. */
const columns: EntryColumn[] = [
    { key: 'supplier_name', label: 'Supplier Name' },
    { key: 'correspondence_date', label: 'Correspondence Date', width: 'date' },
    { key: 'variation_type', label: 'Variation Type' },
    // Kyle, 2026-11-30: the change in two parts, what it is now and what it becomes.
    { key: 'existing_detail', label: 'Existing Detail' },
    { key: 'proposed_detail', label: 'Proposed Variation Detail' },
    { key: 'effective_date', label: 'Effective Date', width: 'date' },
    { key: 'applicable_po', label: 'Applicable PO/Order', width: 'xs' },
    { key: 'remarks', label: 'Remarks' },
];

type VariationRows = Extract<ChildSection, 'variation_rows' | 'requested_variations'>;

/** The award column each variation type changes (RequestSections::AWARD_COLUMN_FOR_TYPE). */
const AWARD_COLUMN: Record<string, string> = {
    MANUFACTURER: 'manufacturer',
    COUNTRY_OF_ORIGIN: 'country_of_origin',
    COUNTRY_OF_MANUFACTURE: 'country_of_manufacture', // Kyle, 2026-12-16
    BRAND: 'brand',
    // Kyle, 2026-11-30: a price change starts from the awarded unit cost ("$80.00").
    PRICE_INCREASE: 'unit_cost',
    PRICE_DECREASE: 'unit_cost',
};

/** What the award columns are called there (Awarded Supplier). */
const AWARD_LABEL: Record<string, string> = {
    manufacturer: 'Manufacturer',
    country_of_origin: 'Country of Origin',
    country_of_manufacture: 'Country of Manufacture',
    brand: 'Brand',
};

/** "80" or "80.0000" → "$80.00", as the server's Display::money. */
function priceText(value: string): string | null {
    const amount = Number(value.replace(/[$,\s]/g, ''));
    if (value.trim() === '' || !Number.isFinite(amount)) return null;
    const [whole, cents] = amount.toFixed(2).split('.');

    return `$${whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${cents}`;
}

/**
 * Kyle, 2026-11-30: what the award says now for a variation type, as the server
 * works it out (RequestSections::awardDetail): the award row of the same supplier,
 * else the only award row. Null for another type, no match or a blank value.
 */
export function awardDetail(type: string, supplier: string, awards: LocalRow[]): string | null {
    const column = AWARD_COLUMN[type];
    if (!column) return null;
    const named = awards.filter((a) => text(a.values.supplier_name).trim() !== '');
    const key = supplier.trim().toLowerCase();
    const award = named.find((a) => text(a.values.supplier_name).trim().toLowerCase() === key) ?? (named.length === 1 ? named[0] : undefined);
    const value = award ? text(award.values[column]).trim() : '';
    if (column === 'unit_cost') return priceText(value);

    return value || null;
}

/**
 * Kyle, 2026-12-01: the result of the latest approved change (Subsequently
 * Approved by MoH) of the same supplier and kind, as the server works it out
 * (RequestSections::approvedDetail): latest by Effective Date (none counts as
 * earliest), a tie going to the lower row. Null when there is none.
 */
export function approvedDetail(type: string, supplier: string, approved: LocalRow[]): string | null {
    const column = AWARD_COLUMN[type];
    const key = supplier.trim().toLowerCase();
    if (!column || key === '') return null;
    const matches = approved
        .map((row, i) => ({ row, i, date: text(row.values.effective_date) }))
        .filter(
            ({ row }) =>
                AWARD_COLUMN[text(row.values.variation_type)] === column &&
                text(row.values.supplier_name).trim().toLowerCase() === key &&
                text(row.values.proposed_detail).trim() !== '',
        )
        .sort((x, y) => (x.date === y.date ? x.i - y.i : x.date < y.date ? -1 : 1));
    const latest = matches.at(-1);
    if (!latest) return null;
    const value = text(latest.row.values.proposed_detail).trim();

    return column === 'unit_cost' ? (priceText(value) ?? value) : value;
}

const sameSupplier = (a: string, b: string) => a.trim().toLowerCase() === b.trim().toLowerCase();

/** A stable empty list (an effect dependency). */
const NO_ROWS: LocalRow[] = [];

interface VariationTableProps {
    api: FormApi;
    /** The payload's row section: Subsequently Approved (variation_rows) or Details of Variation Requested. */
    rowsKey: VariationRows;
    /** The form section whose required flags apply. */
    sectionKey: 'variation_details' | 'variation_requested';
    caption: string;
    /** "Variation Row", "Requested Variation Row": the row's name in labels (RequisitionMessages::ROW_LABELS). */
    rowWord: string;
    /** Kyle, 2026-11-30: Existing Detail comes from the award table (Details of Variation Requested). */
    fromAward?: boolean;
    /** Kyle, 2026-11-30: offer only price types (true) or only the others (false); undefined offers all. */
    priceTypes?: boolean;
}

/**
 * V2-5 section "Subsequently Approved by MoH" (shown when the previous-request
 * answer is Yes) and, Kyle, 2026-11-30, the table of "Details of Variation
 * Requested": one entry per variation, one line per entry once the card is
 * 65rem wide (FORM-ERR-1, 8px gaps), wrapping below. The Variation Type is a
 * list; Other turns it into a text box for what it means (required by the
 * server), and its X goes back to the list. Rows are saved by the autosave on
 * their row id.
 */
export function VariationTable({ api, rowsKey, sectionKey, caption, rowWord, fromAward = false, priceTypes }: VariationTableProps) {
    // Kyle, 2026-12-16: Details of Variation Requested offers Other again, except on a Price Variation.
    const offersOther = priceTypes !== true;
    const typeOptions = api.config.options.variation_type.filter((option) =>
        option.value === 'OTHER' ? offersOther : priceTypes === undefined || Boolean(option.is_price) === priceTypes,
    );
    const rows = api.state.rows[rowsKey];
    // Kyle, 2026-12-16: awards left over in a draft do not count where the form has no Awarded Supplier.
    const awards = api.awardsShown ? api.state.rows.tender_awards : NO_ROWS;
    // Kyle, 2026-12-01: earlier approved changes count only while that table shows (answer Yes).
    const approved = api.state.previousRequest === true ? api.state.rows.variation_rows : NO_ROWS;
    const derived = (row: (typeof rows)[number]) => {
        if (!fromAward) return null;
        const type = text(row.values.variation_type);
        const supplier = text(row.values.supplier_name);

        return approvedDetail(type, supplier, approved) ?? awardDetail(type, supplier, awards);
    };

    // Kyle, 2026-12-11: the awarded suppliers entered above, once each, for the Supplier Name list.
    const suppliers = awards
        .map((award) => text(award.values.supplier_name).trim())
        .filter((name, i, all) => name !== '' && all.findIndex((other) => sameSupplier(other, name)) === i);

    // Kyle, 2026-12-16: the manufacturer, brand and countries are only ever pulled from above, never typed; Other is
    // typed. What is still missing for a row to have its detail, or null when it has it or may be typed.
    const pulledOnly = fromAward && api.awardsShown && priceTypes !== true;
    const missing = (row: (typeof rows)[number]): string | null => {
        const type = text(row.values.variation_type);
        if (!pulledOnly || type === 'OTHER' || derived(row) !== null) return null;
        if (type === '') return 'Choose the variation type first.';
        const supplier = text(row.values.supplier_name).trim();
        if (supplier === '' && suppliers.length > 1) return 'Choose the supplier first.';

        return suppliers.length === 0
            ? 'Add an awarded supplier first.'
            : `Enter the ${AWARD_LABEL[AWARD_COLUMN[type]] ?? 'detail'} in Awarded Supplier.`;
    };

    // Kyle, 2026-12-01: Existing Detail follows the latest approved change, else the award.
    useEffect(() => {
        for (const row of rows) {
            const value = derived(row) ?? (missing(row) !== null && text(row.values.variation_type) !== '' ? '' : null);
            if (value !== null && value !== text(row.values.existing_detail)) {
                api.setCell(rowsKey, row.key, 'existing_detail', value);
            }
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fromAward, rows, awards, approved]);

    const optional = (name: string) => api.optional(sectionKey, `${rowsKey}.${name}`);
    const cap = api.config.row_caps[rowsKey];
    const tableError = api.tableError(rowsKey);
    const today = todayInPortOfSpain();
    const label = (key: string) => columns.find((c) => c.key === key)?.label ?? key;
    const widthOf = (key: string): EntryWidth => columns.find((c) => c.key === key)?.width ?? 'md';

    return (
        <div id={fieldId.table(rowsKey)} tabIndex={-1} className="grid gap-2 outline-none">
            <TableError message={tableError || undefined} />
            <EntryTable
                caption={caption}
                columns={columns}
                breakpoint="72rem"
                narrowRowLabel
                empty={rows.length === 0 && <RowsNote>No variation yet.</RowsNote>}
                addAction={
                    <AddRowButton
                        label="Add Another Variation"
                        variant="text"
                        disabled={rows.length >= cap}
                        cap={cap}
                        onClick={() => api.addRow(rowsKey)}
                    />
                }
            >
                {rows.map((row, index) => {
                    const rowLabel = `${rowWord} ${index + 1}`;
                    const supplier = text(row.values.supplier_name);
                    // FORM-ERR-1 (A): every message of the row in one list under it, in column order.
                    const errorsId = fieldId.rowErrors(rowsKey, row.key);
                    const errorOf = (name: string) => api.cellError(rowsKey, row, index, name);
                    const errors = collectRowErrors(['id', ...columns.map((c) => c.key), 'variation_type_other'], errorOf);
                    const set = (name: string, value: string) => {
                        api.setCell(rowsKey, row.key, name, value);
                        // Kyle, 2026-12-16: a detail filled in for the last type or supplier goes when the new choice has none of its own.
                        if ((name === 'variation_type' || name === 'supplier_name') && derived(row) !== null) {
                            if (derived({ ...row, values: { ...row.values, [name]: value } }) === null) {
                                api.setCell(rowsKey, row.key, 'existing_detail', '');
                            }
                        }
                        // Kyle, 2026-12-11: only one supplier was awarded, so the row is about them.
                        if (fromAward && name !== 'supplier_name' && value !== '' && suppliers.length === 1 && supplier.trim() === '') {
                            api.setCell(rowsKey, row.key, 'supplier_name', suppliers[0]);
                        }
                    };
                    const cell = (name: keyof typeof MAX) => ({
                        id: fieldId.cell(rowsKey, row.key, name),
                        label: label(name),
                        rowLabel,
                        maxLength: MAX[name],
                        value: text(row.values[name]),
                        onChange: (value: string) => set(name, value),
                        error: errorOf(name),
                        errorListId: errorsId,
                        required: optional(name) === false,
                        width: widthOf(name),
                    });
                    const date = (name: 'correspondence_date' | 'effective_date', max?: string) => {
                        const id = fieldId.cell(rowsKey, row.key, name);
                        const error = errorOf(name);

                        return (
                            <EntryCell label={label(name)} htmlFor={id} width={widthOf(name)}>
                                <DatePicker
                                    id={id}
                                    value={text(row.values[name])}
                                    placeholder="Choose a date"
                                    ariaLabel={`${label(name)}, ${rowLabel}`}
                                    className={ENTRY_INPUT_PAD.date}
                                    required={optional(name) === false}
                                    max={max}
                                    invalid={Boolean(error)}
                                    describedBy={error ? errorsId : undefined}
                                    onChange={(next) => set(name, next)}
                                />
                            </EntryCell>
                        );
                    };
                    const typeId = fieldId.cell(rowsKey, row.key, 'variation_type');
                    const otherId = fieldId.cell(rowsKey, row.key, 'variation_type_other');
                    const type = text(row.values.variation_type);
                    const isOther = type === 'OTHER';
                    const typeText = typeOptions.find((option) => option.value === type)?.label ?? '';
                    const typeError = errorOf('variation_type');
                    const otherError = errorOf('variation_type_other');

                    return (
                        <EntryRow
                            key={row.key}
                            // Kyle, 2026-11-26: the coloured edge, as on the order rows.
                            accent
                            label={rowLabel}
                            short={String(index + 1)}
                            errors={errors}
                            errorsId={errorsId}
                            remove={<RemoveRowButton label={`Remove ${rowLabel}`} onClick={() => api.removeRow(rowsKey, row.key)} />}
                        >
                            {fromAward && api.awardsShown ? (
                                <SupplierSelect {...cell('supplier_name')} suppliers={suppliers} />
                            ) : (
                                <EntryInput {...cell('supplier_name')} />
                            )}
                            {/* The supplier's letter is dated today or earlier (server: the same rule). */}
                            {date('correspondence_date', today)}
                            <EntryCell label={label('variation_type')} htmlFor={isOther ? otherId : typeId} width={widthOf('variation_type')}>
                                {isOther ? (
                                    <label className={cn(inputClass(Boolean(otherError)), 'pe-1')}>
                                        <input
                                            id={otherId}
                                            type="text"
                                            maxLength={MAX.variation_type_other}
                                            placeholder="Other: describe"
                                            value={text(row.values.variation_type_other)}
                                            className="min-w-0 grow"
                                            aria-label={`Other Variation Type, ${rowLabel}`}
                                            aria-required="true"
                                            aria-invalid={otherError ? true : undefined}
                                            aria-describedby={otherError ? errorsId : undefined}
                                            onChange={(e) => set('variation_type_other', e.target.value)}
                                        />
                                        <button
                                            type="button"
                                            className="btn btn-ghost btn-xs btn-square shrink-0"
                                            aria-label={`Back to the variation type list, ${rowLabel}`}
                                            title="Back to the variation type list"
                                            onClick={() => {
                                                set('variation_type', '');
                                                set('variation_type_other', '');
                                                requestAnimationFrame(() => document.getElementById(typeId)?.focus());
                                            }}
                                        >
                                            <X aria-hidden="true" className="size-4" />
                                        </button>
                                    </label>
                                ) : (
                                    <select
                                        id={typeId}
                                        className={selectClass(Boolean(typeError))}
                                        value={type}
                                        aria-label={`Variation Type, ${rowLabel}`}
                                        aria-required={optional('variation_type') === false ? true : undefined}
                                        aria-invalid={typeError ? true : undefined}
                                        aria-describedby={typeError ? errorsId : undefined}
                                        onChange={(e) => {
                                            set('variation_type', e.target.value);
                                            // The description belongs to Other only.
                                            if (e.target.value !== 'OTHER' && text(row.values.variation_type_other) !== '') {
                                                set('variation_type_other', '');
                                            }
                                            // Other: the list becomes the text box, ready to type in.
                                            if (e.target.value === 'OTHER') {
                                                requestAnimationFrame(() => document.getElementById(otherId)?.focus());
                                            }
                                        }}
                                    >
                                        <option value="">Type…</option>
                                        {typeOptions.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                )}
                                {/* Kyle, 2026-12-16: the two countries read the same when the list cuts them off, so the choice is written out. */}
                                {typeText.length > 22 && <FieldHint>{typeText}</FieldHint>}
                            </EntryCell>
                            {(() => {
                                const fixed = derived(row);
                                const needs = missing(row);
                                if (fixed === null && needs === null) {
                                    return <EntryTextArea {...cell('existing_detail')} rows={2} />;
                                }
                                const id = fieldId.cell(rowsKey, row.key, 'existing_detail');

                                // From the latest approved change or the award: read-only, so the "from" always matches what is on record.
                                return (
                                    <EntryCell label={label('existing_detail')} htmlFor={id} width={widthOf('existing_detail')}>
                                        <input
                                            id={id}
                                            type="text"
                                            readOnly
                                            value={fixed ?? ''}
                                            title={needs ?? 'From the award table'}
                                            className={cn(inputClass(Boolean(errorOf('existing_detail'))), 'bg-base-200')}
                                            aria-label={`${label('existing_detail')} (from the latest approved change or the award), ${rowLabel}`}
                                            aria-describedby={
                                                [needs ? `${id}-hint` : null, errorOf('existing_detail') ? errorsId : null]
                                                    .filter(Boolean)
                                                    .join(' ') || undefined
                                            }
                                        />
                                        {needs && <FieldHint hintId={`${id}-hint`}>{needs}</FieldHint>}
                                    </EntryCell>
                                );
                            })()}
                            <EntryTextArea {...cell('proposed_detail')} rows={2} />
                            {date('effective_date')}
                            <EntryInput {...cell('applicable_po')} />
                            <EntryInput {...cell('remarks')} />
                        </EntryRow>
                    );
                })}
            </EntryTable>
        </div>
    );
}

/**
 * Kyle, 2026-12-11: Supplier Name on Details of Variation Requested is a list
 * of the awarded suppliers entered above; the choice fills Existing Detail. A
 * saved name that is no longer among them stays in the list until changed.
 */
function SupplierSelect({
    id,
    label,
    rowLabel,
    value,
    onChange,
    error,
    errorListId,
    required,
    width,
    suppliers,
}: {
    id: string;
    label: string;
    rowLabel: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    errorListId: string;
    required: boolean;
    width: EntryWidth;
    suppliers: string[];
}) {
    const match = suppliers.find((name) => sameSupplier(name, value));
    const options = match === undefined && value.trim() !== '' ? [...suppliers, value] : suppliers;
    const none = options.length === 0;

    return (
        <EntryCell label={label} htmlFor={id} width={width}>
            <select
                id={id}
                className={selectClass(Boolean(error))}
                value={match ?? value}
                disabled={none}
                aria-label={`${label}, ${rowLabel}`}
                aria-required={required ? true : undefined}
                aria-invalid={error ? true : undefined}
                aria-describedby={[none ? `${id}-hint` : null, error ? errorListId : null].filter(Boolean).join(' ') || undefined}
                onChange={(e) => onChange(e.target.value)}
            >
                <option value="">Choose…</option>
                {options.map((name) => (
                    <option key={name} value={name}>
                        {name}
                    </option>
                ))}
            </select>
            {none && <FieldHint hintId={`${id}-hint`}>Add an awarded supplier first.</FieldHint>}
        </EntryCell>
    );
}

/** V2-5 section "Subsequently Approved by MoH": the earlier request MoH approved (Kyle, 2026-11-30). */
export function VariationSection({ api }: { api: FormApi }) {
    return (
        <VariationTable
            api={api}
            rowsKey="variation_rows"
            sectionKey="variation_details"
            caption="Subsequently Approved by MoH"
            rowWord="Variation Row"
        />
    );
}
