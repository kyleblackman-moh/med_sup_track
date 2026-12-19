import { todayInPortOfSpain } from '@/components/ui/date-picker';
import { FIELD_WIDTH, type FieldWidth } from '@/components/ui/field-width';
import { RadioGroup } from '@/components/ui/radio-group';
import { type RequestTypeOption } from '@/types/requests';
import { FieldError, FieldGrid, FieldHint, TextField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';
import { TypeCards } from './type-cards';

/** The question, in sentence case (V2-5 decision 3). */
export const PREVIOUS_REQUEST_QUESTION = 'Was a request previously made in this current tender cycle?';

/** Id of the question's fieldset (the jump-link target of its readiness issue). */
export const PREVIOUS_REQUEST_ID = 'f-previous_request_in_cycle';

const ANSWERS = [
    { value: 'yes', label: 'Yes' },
    { value: 'no', label: 'No' },
];

interface RequestTypeSectionProps {
    api: FormApi;
    /** The type cards: present for a draft of the request form (RequestDetailResource type_options). */
    typeChoice?: {
        value: string;
        options: RequestTypeOption[];
        /** `kind`: the variation kind saved with the type ('' for none); left out, it stays. */
        onChange: (code: string, kind?: string) => void;
        disabled: boolean;
        error?: string;
        showHiddenNote: boolean;
    };
    /** Shown once after the answer changes from Yes to No. */
    showVariationHiddenNote: boolean;
}

/**
 * V2-5 section 1 "Request Type": the type cards (Kyle, 2026-12-07: four main cards, the
 * Ad Hoc reasons and Variation Requested opening underneath), then the
 * tender cycle start and end, the contract reference and the Yes/No question beside it, in one row once the
 * card is 64rem wide (FORM-COMPACT-1, FieldGrid), in two rows below that and stacked on a phone. Every value is saved by the form's autosave; the server decides
 * what the answer shows (Subsequently Approved by MoH only when Yes).
 */
export function RequestTypeSection({ api, typeChoice, showVariationHiddenNote }: RequestTypeSectionProps) {
    const field = (name: string) => ({
        id: fieldId.requisition(name),
        value: text(api.state.requisition[name]),
        onChange: (next: string) => api.setField(name, next),
        error: api.fieldError(name),
        optional: api.optional('request_type', name),
    });
    const today = todayInPortOfSpain();
    // Kyle, 2026-11-29: Tender Variation, required. Kyle, 2026-12-15: the Ad Hoc types too, optional. The server leaves it out of the section's map where hidden.
    const variationKind = api.optional('request_type', 'variation_kind');
    const kindError = api.fieldError('variation_kind');
    const kindErrorId = `${fieldId.requisition('variation_kind')}-error`;

    // Kyle, 2026-12-16: under Ad Hoc the kinds are radios beside Not Awarded (TypeCards), not a question of their own.
    const inCards = typeChoice?.options.find((option) => option.code === typeChoice.value)?.group != null;

    // Kyle, 2026-12-07: Variation Requested opens under the Variation of Tender card.
    const variationQuestion =
        variationKind !== undefined && !inCards ? (
            <RadioGroup
                id={fieldId.requisition('variation_kind')}
                name="variation_kind"
                legend="Variation Requested"
                options={api.config.options.variation_kind}
                value={text(api.state.requisition.variation_kind) || null}
                onChange={api.setVariationKind}
                describedBy={kindError ? kindErrorId : undefined}
                required={variationKind === false}
                tabIndex={-1}
                // Kyle, 2026-12-07: Change of Price and Change of Manufacturer side by side.
                inline
                className={FIELD_WIDTH.lg}
                intro={variationKind ? <FieldHint>Optional. Choose one if this request also involves a variation.</FieldHint> : undefined}
            >
                <FieldError id={kindErrorId} message={kindError} />
                {variationKind && text(api.state.requisition.variation_kind) !== '' && (
                    <button
                        type="button"
                        className="btn btn-ghost btn-sm justify-self-start capitalize max-md:h-11"
                        onClick={() => api.setVariationKind('')}
                    >
                        Clear Choice
                    </button>
                )}
            </RadioGroup>
        ) : null;

    return (
        <div className="grid grid-cols-1 gap-4">
            {typeChoice ? (
                <TypeCards
                    {...typeChoice}
                    followUp={variationQuestion}
                    variation={{
                        id: fieldId.requisition('variation_kind'),
                        options: api.config.options.variation_kind,
                        value: text(api.state.requisition.variation_kind),
                        error: <FieldError id={kindErrorId} message={kindError} />,
                        describedBy: kindError ? kindErrorId : undefined,
                    }}
                />
            ) : (
                variationQuestion
            )}

            {/* Kyle, 2026-12-17: the question and its Yes / No boxes beside the Contract Reference. The row has its own
                widths on the scale (cycle, reference, question), so all four fit and nothing drops to a line alone. */}
            <FieldGrid>
                {/* Kyle, 2026-11-24: the start may not be in the future (the server checks it too).
                    Kyle, 2026-12-16: no limit on the end. */}
                <TextField {...field('tender_cycle_start')} width="cycle" label="Tender Cycle Start" type="date" max={today} />
                <TextField {...field('tender_cycle_end')} width="cycle" label="Tender Cycle End" type="date" />
                {/* Kyle, 2026-12-10: swapped with Is the drug registered? (now in Item Details). */}
                <TextField
                    {...field('tender_reference')}
                    width="reference"
                    label="Contract Reference"
                    maxLength={120}
                    hint="For example TENDER-2026-14."
                />
                <PreviousRequestQuestion
                    width="question"
                    value={api.state.previousRequest}
                    onChange={api.setPreviousRequest}
                    error={api.tableError('previous_request_in_cycle')}
                    required={api.optional('request_type', 'previous_request_in_cycle') === false}
                    showHiddenNote={showVariationHiddenNote}
                />
            </FieldGrid>
        </div>
    );
}

interface PreviousRequestQuestionProps {
    value: boolean | null;
    onChange: (value: boolean) => void;
    error?: string;
    required: boolean;
    showHiddenNote: boolean;
    width: FieldWidth;
}

/**
 * The shared RadioGroup (RADIO-1): the question as its legend (sentence
 * case) and the two answers side by side (Kyle, 2026-11-30). Nothing is preselected (null =
 * not answered). The fieldset takes focus from the readiness jump link.
 */
function PreviousRequestQuestion({ value, onChange, error, required, showHiddenNote, width }: PreviousRequestQuestionProps) {
    const errorId = `${PREVIOUS_REQUEST_ID}-error`;
    const noteId = `${PREVIOUS_REQUEST_ID}-note`;
    const legendId = `${PREVIOUS_REQUEST_ID}-legend`;
    const describedBy = [error ? errorId : null, showHiddenNote ? noteId : null].filter(Boolean).join(' ') || undefined;
    // null matches neither answer, so nothing is checked until the vendor answers.
    const answer = value === null ? null : value ? 'yes' : 'no';

    return (
        <RadioGroup
            id={PREVIOUS_REQUEST_ID}
            name="previous_request_in_cycle"
            legend={PREVIOUS_REQUEST_QUESTION}
            legendId={legendId}
            legendCase="sentence"
            options={ANSWERS}
            value={answer}
            onChange={(next) => onChange(next === 'yes')}
            describedBy={describedBy}
            required={required}
            tabIndex={-1}
            // Kyle, 2026-11-30: Yes and No side by side, in a narrower box.
            inline
            className={FIELD_WIDTH[width]}
        >
            <FieldError id={errorId} message={error} />
            {showHiddenNote && (
                <div role="status">
                    <FieldHint hintId={noteId}>
                        Changing the answer to No hides the Subsequently Approved by MoH section (except on a Tender Variation). What you entered
                        there is kept until you submit.
                    </FieldHint>
                </div>
            )}
        </RadioGroup>
    );
}
