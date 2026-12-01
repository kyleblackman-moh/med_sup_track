import { FieldGrid, GridRow, RadioGroupField, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

const ANSWERS = [
    { value: 'YES', label: 'Yes' },
    { value: 'NO', label: 'No' },
    { value: 'NA', label: 'N/A' },
];

const ANSWER_LABEL: Record<string, string> = { YES: 'Yes', NO: 'No' };

/**
 * Kyle, 2026-11-30: section "Assessment of the Proposed Variation" of the
 * Tender Variation template (Change of Manufacturer/Country of Origin and
 * Change of Price). The template's seven considerations are questions
 * answered Yes, No or N/A, side by side. The answer that needs a reason
 * (a No for "still compliant" and "has the approvals", a Yes for the rest)
 * opens a short Explanation box. The server requires every answer and those
 * explanations (VariationChecks), and sends the questions in order. The text
 * box at the end is the overall assessment, optional.
 */
export function VariationAssessmentSection({ api }: { api: FormApi }) {
    const max = api.config.max_lengths.variation_assessment;
    const noteMax = api.config.max_lengths.assessment_note;

    return (
        <FieldGrid>
            {api.config.assessment_checks.map((check) => {
                const answerField = `assess_${check.key}`;
                const noteField = `assess_${check.key}_note`;
                const answer = text(api.state.requisition[answerField]);
                const needsNote = answer !== '' && answer === check.explain_on;

                return (
                    <GridRow key={check.key} className="border-base-300 rounded-box grid gap-2 border p-3">
                        <RadioGroupField
                            width="full"
                            id={fieldId.requisition(answerField)}
                            legend={check.question}
                            legendCase="sentence"
                            options={ANSWERS}
                            value={answer}
                            onChange={(value) => api.setField(answerField, value)}
                            error={api.fieldError(answerField)}
                            required={api.optional('variation_assessment', answerField) === false}
                            row
                        />
                        {needsNote && (
                            <TextAreaField
                                width="full"
                                id={fieldId.requisition(noteField)}
                                label={`Explain the ${ANSWER_LABEL[check.explain_on]} answer`}
                                rows={2}
                                maxLength={noteMax}
                                optional={false}
                                value={text(api.state.requisition[noteField])}
                                onChange={(value) => api.setField(noteField, value)}
                                error={api.fieldError(noteField)}
                                hint={`Up to ${noteMax} characters.`}
                            />
                        )}
                    </GridRow>
                );
            })}
            <TextAreaField
                width="full"
                id={fieldId.requisition('variation_assessment')}
                label="Overall Assessment"
                rows={3}
                maxLength={max}
                optional={api.optional('variation_assessment', 'variation_assessment')}
                value={text(api.state.requisition.variation_assessment)}
                onChange={(value) => api.setField('variation_assessment', value)}
                error={api.fieldError('variation_assessment')}
                hint={`Anything the answers above don't cover. Up to ${max} characters.`}
            />
        </FieldGrid>
    );
}
