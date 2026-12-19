import { InfoPopover } from '@/components/ui/info-popover';
import { FieldGrid, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

/** The Tender Variation template's note on the recommendation, word for word. */
const RECOMMENDATION_NOTE =
    'State whether the requested variation is recommended, not recommended, or recommended subject to conditions. Provide reasons.';

/**
 * Kyle, 2026-11-30: section "Technical Evaluation and Recommendation" of the
 * Tender Variation template (Change of Manufacturer/Country of Origin only):
 * NIPDEC's recommendation (required, with the template's note behind its (i)
 * button) and the optional proposed conditions or controls.
 */
export function VariationRecommendationSection({ api }: { api: FormApi }) {
    const max = api.config.max_lengths;
    const infoId = `${fieldId.requisition('variation_recommendation')}-info`;
    const label = "NIPDEC's Recommendation";

    return (
        <FieldGrid>
            <TextAreaField
                width="full"
                id={fieldId.requisition('variation_recommendation')}
                label={label}
                describedById={infoId}
                labelAside={
                    <InfoPopover id={infoId} label={label}>
                        <p>{RECOMMENDATION_NOTE}</p>
                    </InfoPopover>
                }
                rows={4}
                maxLength={max.variation_recommendation}
                optional={api.optional('variation_recommendation', 'variation_recommendation')}
                value={text(api.state.requisition.variation_recommendation)}
                onChange={(value) => api.setField('variation_recommendation', value)}
                error={api.fieldError('variation_recommendation')}
                hint={`Recommended, not recommended, or subject to conditions, with reasons. Up to ${max.variation_recommendation} characters.`}
            />
            <TextAreaField
                width="full"
                id={fieldId.requisition('variation_conditions')}
                label="Proposed Conditions / Controls"
                rows={4}
                maxLength={max.variation_conditions}
                optional={api.optional('variation_recommendation', 'variation_conditions')}
                value={text(api.state.requisition.variation_conditions)}
                onChange={(value) => api.setField('variation_conditions', value)}
                error={api.fieldError('variation_conditions')}
                hint="Conditions, implementation date, document requirements, monitoring or limitations."
            />
        </FieldGrid>
    );
}
