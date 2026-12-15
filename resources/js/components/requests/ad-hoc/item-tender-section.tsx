import { FIELD_WIDTH } from '@/components/ui/field-width';
import { RadioGroup } from '@/components/ui/radio-group';
import { FieldError, FieldGrid, TextAreaField, TextField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

/** Kyle, 2026-12-08: a Yes/No question; optional. */
export const DRUG_REGISTERED_QUESTION = 'Is the drug registered?';

const ANSWERS = [
    { value: 'yes', label: 'Yes' },
    { value: 'no', label: 'No' },
];

/**
 * V2-2 section "Item Details" (Kyle, 2026-12-10; was "Item and Tender Details"). Field order (edit here if the order
 * changes) is the visual, DOM and tab order. aria-required only where the
 * server says the field may stay empty for this type.
 */
export function ItemTenderSection({ api }: { api: FormApi }) {
    const field = (name: string) => ({
        id: fieldId.requisition(name),
        value: text(api.state.requisition[name]),
        onChange: (next: string) => api.setField(name, next),
        error: api.fieldError(name),
        optional: api.optional('item_tender', name),
    });
    // Kyle, 2026-11-30: the server leaves a field out of the section's map where the form hides it
    // (the Tender Variation template has no quantity requested or clinical importance).
    const shown = (name: string) => api.optional('item_tender', name) !== undefined;

    const registeredValue = api.state.requisition.drug_registered;
    const registered = typeof registeredValue === 'boolean' ? registeredValue : null;
    const registeredError = api.fieldError('drug_registered');
    const registeredErrorId = `${fieldId.requisition('drug_registered')}-error`;

    // V2-2b order: DIN, Item description, Strength / Dosage form, Quantity requested,
    // Unit of measure, Is the drug registered? / Clinical importance. FORM-COMPACT-1: one
    // grid on the width scale; from a 56rem card that is two rows of fields, then the text area.
    return (
        <FieldGrid>
            <TextField {...field('din')} width="sm" label="DIN" maxLength={32} />
            <TextField {...field('item_description')} width="lg" label="Item Description" maxLength={500} />
            <TextField {...field('strength')} width="sm" label="Strength" maxLength={100} />
            <TextField {...field('dosage_form')} width="sm" label="Dosage Form" maxLength={100} />
            {/* Kyle, 2026-12-15: text, with the quantity in numbers ("500 Boxes of 10"); the server reads the number. */}
            {shown('quantity_requested') && (
                <TextField
                    {...field('quantity_requested')}
                    width="sm"
                    label="Qty Requested"
                    maxLength={100}
                    hint="The total quantity required, with the number in digits (e.g. 500 Boxes of 10)."
                />
            )}
            <TextField
                {...field('unit_of_measure')}
                width="sm"
                label="Unit of Measure"
                maxLength={32}
                hint="The smallest unit of issue, for example: tablet, vial, each."
            />
            {/* V2-5: the tender cycle moved to section 1, Request Type. */}
            {/* Kyle, 2026-12-10: swapped with Contract Reference (now in Request Type). */}
            <RadioGroup
                id={fieldId.requisition('drug_registered')}
                name="drug_registered"
                legend={DRUG_REGISTERED_QUESTION}
                legendCase="sentence"
                options={ANSWERS}
                value={registered === null ? null : registered ? 'yes' : 'no'}
                onChange={(next) => api.setField('drug_registered', next === 'yes')}
                describedBy={registeredError ? registeredErrorId : undefined}
                inline
                className={FIELD_WIDTH.sm}
            >
                <FieldError id={registeredErrorId} message={registeredError} />
            </RadioGroup>

            {shown('clinical_note') && (
                <TextAreaField
                    {...field('clinical_note')}
                    width="full"
                    label="Clinical Importance (Purpose of Drugs)"
                    maxLength={api.config.max_lengths.clinical_note}
                    hint={`Why the item is needed and what it is used for. Up to ${api.config.max_lengths.clinical_note} characters.`}
                />
            )}
        </FieldGrid>
    );
}
