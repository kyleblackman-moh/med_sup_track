import { SupportingDocuments } from '@/components/requests/supporting-documents';
import { cn } from '@/lib/utils';
import { applicationLabel, type ApplicationOption, type DocumentGroup } from '@/types/requests';
import { FieldError, FieldGrid, FieldHint, GridRow, selectClass } from './fields';
import { text, type FormApi } from './form-api';
import { fieldId } from './form-state';

interface Props {
    api: FormApi;
    /** The vendor's own Ad Hoc applications already sent to the Ministry. */
    applications: ApplicationOption[];
    /** The Previous Application upload; null until the request type is saved. */
    upload: DocumentGroup | null;
    reloadProps: string[];
}

/**
 * Kyle, 2026-12-16: section "Previous Ad Hoc Purchase" of an Ad Hoc Price or
 * Other Variation, instead of the awards and the orders: the earlier application,
 * chosen from a list like Retract's (it is only linked, never changed), an
 * uploaded PDF of one, or both. The server needs at least one to submit.
 */
export function PreviousPurchaseSection({ api, applications, upload, reloadProps }: Props) {
    const id = fieldId.requisition('previous_case_id');
    const error = api.fieldError('previous_case_id');
    const none = applications.length === 0;

    return (
        <FieldGrid>
            <GridRow className="grid gap-1.5">
                <label id={`${id}-label`} htmlFor={id} className="text-base-content text-sm font-medium capitalize">
                    Previous Ad Hoc Application
                </label>
                <select
                    id={id}
                    aria-labelledby={`${id}-label`}
                    className={cn(selectClass(Boolean(error)), 'w-full')}
                    value={text(api.state.requisition.previous_case_id)}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${id}-hint ${id}-error` : `${id}-hint`}
                    onChange={(e) => api.setField('previous_case_id', e.target.value)}
                >
                    <option value="">{none ? 'No Ad Hoc applications sent yet' : 'Choose an application…'}</option>
                    {applications.map((application) => (
                        <option key={application.id} value={application.id}>
                            {applicationLabel(application)}
                        </option>
                    ))}
                </select>
                <FieldHint hintId={`${id}-hint`}>
                    {none
                        ? 'Upload the previous application below.'
                        : 'Choose the earlier application, upload it below, or do both. Choosing it does not change it.'}
                </FieldHint>
                <FieldError id={`${id}-error`} message={error} />
            </GridRow>
            {upload && (
                <GridRow>
                    <SupportingDocuments
                        caseId={api.detail.id}
                        groups={[upload]}
                        rules={api.config.uploads}
                        reloadProps={reloadProps}
                        embedded
                        title="Upload a Previous Application"
                        headingId="previous-upload-heading"
                    />
                </GridRow>
            )}
        </FieldGrid>
    );
}
