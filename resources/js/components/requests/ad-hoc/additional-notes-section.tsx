import { FieldGrid, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

/**
 * Kyle, 2026-11-30: section "Additional Notes", on every request type, just
 * before Documents. One optional text box, saved by the autosave like the other
 * request fields; the server checks its length (RequisitionRules).
 */
export function AdditionalNotesSection({ api }: { api: FormApi }) {
    const max = api.config.max_lengths.additional_notes;

    return (
        <FieldGrid>
            <TextAreaField
                width="full"
                id={fieldId.requisition('additional_notes')}
                label="Additional Notes"
                rows={4}
                maxLength={max}
                optional={api.optional('additional_notes', 'additional_notes')}
                value={text(api.state.requisition.additional_notes)}
                onChange={(value) => api.setField('additional_notes', value)}
                error={api.fieldError('additional_notes')}
                hint={`Anything else the reviewers should know. Up to ${max} characters.`}
            />
        </FieldGrid>
    );
}
