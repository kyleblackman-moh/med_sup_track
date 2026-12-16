<?php

namespace App\Support;

/**
 * Kyle, 2026-12-08: the request form's document categories: the heading of
 * Other Supporting is "Additional Documents", and each category's
 * description (shown under its heading). Used by ProcurementTypeSeeder and
 * the data migration that brings existing rows in line.
 */
final class FormDocumentText
{
    public const ADDITIONAL_LABEL = 'Additional Documents';

    /** Purpose => description. */
    public const HINTS = [
        'bids' => 'The RFQ, the bid comparison sheet and every supplier quotation received.',
        'regulatory' => 'Drug registration, licences, certificates and product specifications.',
        'evidence' => 'Stock and usage records, supplier correspondence and sample or test reports.',
        'other_supporting' => 'Anything else that supports the request.',
        // Kyle, 2026-12-09.
        'signed_request' => 'The request signed by the applicant.',
        // Kyle, 2026-12-16: in Previous Ad Hoc Purchase.
        'previous_application' => 'For a purchase made before this system, or any supporting copy.',
    ];

    /** Kyle, 2026-12-09: the signed request's heading on the request form (was "Signed Document"). */
    public const SIGNED_LABEL = 'Upload Signed Documents';

    /** Kyle, 2026-12-16: the upload in Previous Ad Hoc Purchase, on the Ad Hoc types that offer a variation. */
    public const PREVIOUS_LABEL = 'Previous Application';

    public const PREVIOUS_TYPES = ['AD_HOC_EMERGENCY', 'AD_HOC_TENDER_UNABLE', 'AD_HOC_EMERGENCY_TENDER_UNABLE', 'AD_HOC_VARIATION'];

    /** The heading it had before (2026_12_09_000003 renames it). */
    public const OLD_SIGNED_LABEL = 'Signed Document';
}
