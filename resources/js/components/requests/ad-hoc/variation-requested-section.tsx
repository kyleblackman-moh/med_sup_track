import { CostImpactSummary } from './cost-impact-summary';
import { FieldGrid, GridRow, TextAreaField } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';
import { VariationTable } from './variation-section';

/**
 * Kyle, 2026-11-30: section "Details of Variation Requested" of the Tender
 * Variation template (Change of Manufacturer/Country of Origin and Change of Price): the
 * variation the supplier asks for now, in the same table as Subsequently
 * Approved by MoH, then the supplier's reason. The server requires one complete
 * row and the reason (RequestSections).
 */
export function VariationRequestedSection({ api }: { api: FormApi }) {
    const max = api.config.max_lengths.variation_reason;
    const isPrice = text(api.state.requisition.variation_kind) === 'PRICE';

    return (
        <FieldGrid>
            <GridRow>
                <VariationTable
                    api={api}
                    rowsKey="requested_variations"
                    sectionKey="variation_requested"
                    caption="Details of Variation Requested"
                    rowWord="Requested Variation Row"
                    fromAward
                    // Kyle, 2026-11-30: Change of Price offers the price types; Change of Manufacturer the others.
                    priceTypes={isPrice}
                />
            </GridRow>
            {isPrice && (
                <GridRow>
                    <CostImpactSummary state={api.state} />
                </GridRow>
            )}
            <TextAreaField
                width="full"
                id={fieldId.requisition('variation_reason')}
                label="Reason Provided by Supplier"
                rows={4}
                maxLength={max}
                optional={api.optional('variation_requested', 'variation_reason')}
                value={text(api.state.requisition.variation_reason)}
                onChange={(value) => api.setField('variation_reason', value)}
                error={api.fieldError('variation_reason')}
                hint={`The supplier's explanation and the circumstances behind the request. Up to ${max} characters.`}
            />
        </FieldGrid>
    );
}
