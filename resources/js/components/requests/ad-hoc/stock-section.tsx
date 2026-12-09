import { EntryRow, EntryTable, type EntryColumn } from '@/components/ui/entry-table';
import { sumPercent } from '@/lib/quotation-price';
import { type FormExpiry } from '@/types/ad-hoc';
import { TriangleAlert } from 'lucide-react';
import { collectRowErrors, EntryInput, EntryValue } from './entry-fields';
import { FieldGrid, Figure, GridRow, TableError, TextField } from './fields';
import { rowDisplay, text, type FormApi } from './form-api';
import { fieldId } from './form-state';
import { AddRowButton, RemoveRowButton, RowsNote } from './row-controls';

/** A typed quantity that is zero ("0", "0.00"); empty is not zero. */
const isZero = (value: string) => /^\s*0*(\.0*)?\s*$/.test(value) && /\d/.test(value);

/**
 * V2-2 section "Stock". Kyle, 2026-11-24:
 * - The average monthly consumption is a plain number (no unit after it).
 * - The quantity on hand is typed (requisition.quantity_on_hand; the server
 *   takes it as typed since 3a7acc3), a plain number like the consumption.
 * - Backlog v0.4 (2026-11-25): no tick box. "No Stock on Hand" is a read-only
 *   status, shown when the quantity on hand is 0 (the server records it then,
 *   StockOnHand).
 * Kyle, 2026-11-26:
 * - Days on Hand = (Qty on Hand / Average Monthly Consumption) x 30, to 2
 *   decimal places (the server's, after a save), beside the Qty on Hand.
 * - Each stock item row is its drug name and expiry date (a narrow fixed
 *   date column), with "May expire before usage" at the end of the row when
 *   the server finds that item at risk. Items, not batches: "Item 1", "Add Item".
 * Kyle, 2026-12-02: each row also has its batch number and the quantity
 * expiring on that date, and shows the days left before it expires (the
 * server's, after a save). The quantities should add up to the Qty on Hand: a
 * prompt when they do not, never an error.
 * The expiry warning never blocks a submit.
 */
export function StockSection({ api }: { api: FormApi }) {
    const { state, config, form } = api;
    const rows = state.rows.stock_expiries;
    const onHand = text(state.requisition.quantity_on_hand);
    const noStock = isZero(onHand);
    const optional = (name: string) => api.optional('stock', name);
    const cap = config.row_caps.stock_expiries;
    const tableError = api.tableError('stock_expiries');

    const field = (name: string) => ({
        id: fieldId.requisition(name),
        value: text(state.requisition[name]),
        onChange: (value: string) => api.setField(name, value),
        error: api.fieldError(name),
        optional: optional(name),
    });

    const columns: EntryColumn[] = [
        { key: 'item_name', label: 'Drug Name' },
        { key: 'batch_number', label: 'Batch Number', width: 'sm' },
        { key: 'expiry_date', label: 'Expiry Date', width: 'date' },
        { key: 'quantity', label: 'Qty', width: 'num' },
        { key: 'days_remaining', label: 'Days to Expiry', width: 'value' },
        { key: 'note', label: 'Note', width: 'sm' },
    ];
    const inputColumns = columns.filter((column) => column.key !== 'note' && column.key !== 'days_remaining');
    // Live, exact to 2 dp: the listed quantities against the Qty on Hand (both null until entered).
    const listed = sumPercent(rows.map((row) => text(row.values.quantity)));
    const onHandTotal = sumPercent([onHand]);
    const mismatch = listed !== null && onHandTotal !== null && listed !== onHandTotal;
    const plain = (value: string) => value.replace(/\.00$/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    // The items list shows when the server's map has it (Kyle, 2026-12-09: every type, the Tender Variation template too).
    const showItems = optional('stock_expiries.item_name') !== undefined;

    return (
        <FieldGrid>
            <TextField
                {...field('stock_location')}
                width="md"
                label="Location"
                maxLength={200}
                hint="Where the stock is held, for example Central stores."
            />
            <TextField
                {...field('average_monthly_consumption')}
                width="sm"
                label="Average Monthly Consumption"
                inputMode="decimal"
                hint="Enter 0 if the item has not been used."
            />
            <TextField {...field('quantity_on_hand')} width="xs" label="Qty on Hand" inputMode="decimal" hint="Enter 0 if there is none." />
            {/* Kyle, 2026-11-26: beside the Qty on Hand it is worked out from; the list box adds no box of its own, so the figure is a grid cell. */}
            <dl className="contents">
                <Figure width="xs" label="Days on Hand" value={form.expiry.days_on_hand} />
            </dl>
            {showItems && (
                <GridRow>
                    <div id={fieldId.table('stock_expiries')} tabIndex={-1} className="grid gap-2 outline-none">
                        <TableError message={tableError || undefined} />
                        <EntryTable
                            caption="Stock Items"
                            breakpoint="65rem"
                            columns={columns}
                            narrowRowLabel
                            empty={rows.length === 0 && <RowsNote>No items yet.</RowsNote>}
                            addAction={
                                <AddRowButton label="Add Item" disabled={rows.length >= cap} cap={cap} onClick={() => api.addRow('stock_expiries')} />
                            }
                        >
                            {rows.map((row, index) => {
                                const rowLabel = `Item ${index + 1}`;
                                const shown = rowDisplay(form.display.rows.stock_expiries, row.id);
                                const note = shown?.note ?? null;
                                // FORM-ERR-1 (A): every message of the row in one list under it, in column order.
                                const errorsId = fieldId.rowErrors('stock_expiries', row.key);
                                const errors = collectRowErrors(['id', ...inputColumns.map((c) => c.key)], (name) =>
                                    api.cellError('stock_expiries', row, index, name),
                                );

                                return (
                                    <EntryRow
                                        key={row.key}
                                        label={rowLabel}
                                        short={String(index + 1)}
                                        errors={errors}
                                        errorsId={errorsId}
                                        remove={
                                            <RemoveRowButton
                                                label={`Remove Item ${index + 1}`}
                                                onClick={() => api.removeRow('stock_expiries', row.key)}
                                            />
                                        }
                                    >
                                        {inputColumns.map((column) => (
                                            <EntryInput
                                                key={column.key}
                                                id={fieldId.cell('stock_expiries', row.key, column.key)}
                                                label={column.label}
                                                rowLabel={rowLabel}
                                                kind={column.key === 'expiry_date' ? 'date' : column.key === 'quantity' ? 'decimal' : 'text'}
                                                maxLength={column.key === 'item_name' ? 200 : column.key === 'batch_number' ? 64 : undefined}
                                                width={column.width}
                                                value={text(row.values[column.key])}
                                                onChange={(value) => api.setCell('stock_expiries', row.key, column.key, value)}
                                                error={api.cellError('stock_expiries', row, index, column.key)}
                                                errorListId={errorsId}
                                                required={optional(`stock_expiries.${column.key}`) === false}
                                            />
                                        ))}
                                        <EntryValue label="Days to Expiry" rowLabel={rowLabel} value={shown?.days_remaining ?? '—'} />
                                        <EntryValue
                                            label="Note"
                                            rowLabel={rowLabel}
                                            width="sm"
                                            value={
                                                note === null ? (
                                                    <span className="text-base-content/70 font-normal">—</span>
                                                ) : (
                                                    <span className="badge badge-soft badge-warning badge-sm h-auto py-0.5 capitalize">{note}</span>
                                                )
                                            }
                                        />
                                    </EntryRow>
                                );
                            })}
                        </EntryTable>
                        {mismatch && (
                            <div role="status" className="alert alert-warning alert-soft py-2 text-sm">
                                <span>
                                    The quantities listed add up to {plain(listed)}, but the Qty on Hand is {plain(onHandTotal)}. They should be
                                    equal.
                                </span>
                            </div>
                        )}
                    </div>
                </GridRow>
            )}

            {showItems && (
                <GridRow>
                    <FieldGrid as="dl">
                        <Figure width="xs" label="No Stock on Hand" value={onHand.trim() === '' ? '—' : noStock ? 'Yes' : 'No'} />
                    </FieldGrid>
                    {noStock && (
                        <p role="status" className="mt-3 flex items-center gap-2 text-sm">
                            <span className="badge badge-soft badge-warning badge-sm capitalize">No stock on hand</span>
                        </p>
                    )}
                </GridRow>
            )}

            {showItems && <ExpiryBanner expiry={form.expiry} />}
        </FieldGrid>
    );
}

/** The expiry warning (warning tone, not blocking), the whole grid row. Every word of it comes from the server's items. */
function ExpiryBanner({ expiry }: { expiry: FormExpiry }) {
    if (expiry.at_risk.length === 0 && expiry.expired.length === 0) {
        return null;
    }

    return (
        <GridRow>
            <div role="status" className="alert alert-warning alert-soft items-start text-sm">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <div className="space-y-1">
                    <p className="font-semibold">Some stock may expire before it is used</p>
                    <ul className="space-y-0.5">
                        {expiry.at_risk.map((item) => (
                            <li key={`risk-${item.batch}`}>
                                {item.batch} expiring {item.expiry_date}: about {item.cover_days} days of cover, expires in {item.days_to_expiry} days
                            </li>
                        ))}
                        {expiry.expired.map((item) => (
                            <li key={`expired-${item.batch}`}>
                                {item.batch} expiring {item.expiry_date} has expired
                            </li>
                        ))}
                    </ul>
                    <p>You can still submit this request.</p>
                </div>
            </div>
        </GridRow>
    );
}
