import { InfoPopover } from '@/components/ui/info-popover';
import { FieldGrid, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

/** The Tender Variation template's guidance for the assessment, word for word. */
const LEAD = 'Describe the assessment undertaken and address the relevant considerations below, as applicable:';

const CONSIDERATIONS = [
    'Whether the proposed change affects the item’s quality, formulation, safety, efficacy, performance or intended use.',
    'Whether the proposed item remains compliant with the tender specifications and applicable requirements.',
    'Whether the proposed manufacturer, manufacturing site, country of origin, brand or product has the required approvals / registrations.',
    'Whether the proposed change affects packaging, labelling, storage conditions, shelf life or distribution requirements.',
    'Whether the proposed change affects the price, delivery lead time, availability or continuity of supply.',
    'Whether samples, technical evaluation or end-user / institutional assessment are required or have been completed.',
    'Any other operational, clinical, regulatory, contractual or procurement considerations.',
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
                hint={`The assessment undertaken. Use the (i) button for what to consider. Up to ${max} characters.`}
            />
        </FieldGrid>
    );
}
