import { InfoPopover } from '@/components/ui/info-popover';
import { FieldGrid, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

/** Kyle, 2026-12-08: the template's guidance, shortened (the same seven points). */
const LEAD = 'Describe the assessment, covering what applies:';

const CONSIDERATIONS = [
    'Quality, formulation, safety, efficacy or intended use.',
    'Compliance with the tender specifications.',
    'Approvals or registrations for the new manufacturer, site, origin or brand.',
    'Packaging, labelling, storage, shelf life or distribution.',
    'Price, lead time, availability or continuity of supply.',
    'Samples, technical evaluation or end-user assessment.',
    'Any other clinical, regulatory, contractual or procurement points.',
];

/**
 * Kyle, 2026-11-30: section "Assessment of the Proposed Variation" of the
 * Tender Variation template (Change of Manufacturer/Country of Origin only):
 * one text box, required by the server, with the template's seven
 * considerations behind its (i) button.
 */
export function VariationAssessmentSection({ api }: { api: FormApi }) {
    const max = api.config.max_lengths.variation_assessment;
    const infoId = `${fieldId.requisition('variation_assessment')}-info`;
    const label = 'Assessment of the Proposed Variation';

    return (
        <FieldGrid>
            <TextAreaField
                width="full"
                id={fieldId.requisition('variation_assessment')}
                label={label}
                describedById={infoId}
                labelAside={
                    <InfoPopover id={infoId} label={label}>
                        <p>{LEAD}</p>
                        <ul className="grid gap-1.5">
                            {CONSIDERATIONS.map((item) => (
                                <li key={item} className="flex gap-2">
                                    <span aria-hidden="true">•</span>
                                    <span>{item}</span>
                                </li>
                            ))}
                        </ul>
                    </InfoPopover>
                }
                rows={4}
                maxLength={max}
                optional={api.optional('variation_assessment', 'variation_assessment')}
                value={text(api.state.requisition.variation_assessment)}
                onChange={(value) => api.setField('variation_assessment', value)}
                error={api.fieldError('variation_assessment')}
                hint={`See (i) for what to cover. Up to ${max} characters.`}
            />
        </FieldGrid>
    );
}
