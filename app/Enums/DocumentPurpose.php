<?php

namespace App\Enums;

/**
 * procurement_type_documents.purpose and documents.purpose: the category of a
 * document. Values are lowercase.
 *
 * bids, regulatory and evidence are the AD_HOC drop-zone categories (slice F1).
 * The other values belong to the old types and stay so existing documents and
 * configuration keep loading.
 */
enum DocumentPurpose: string
{
    case bids = 'bids';
    case regulatory = 'regulatory';
    case evidence = 'evidence';

    case original_rfq = 'original_rfq';
    case supplier_quotations = 'supplier_quotations';
    case evaluation_report = 'evaluation_report';
    case technical_evidence = 'technical_evidence';
    case signed_request = 'signed_request';
    case stock_evidence = 'stock_evidence';
    case product_specifications = 'product_specifications';
    case rha_sample_confirmation = 'rha_sample_confirmation';
    case supplier_correspondence = 'supplier_correspondence';
    case supplier_confirmation = 'supplier_confirmation';
    case tender_pricing_confirmation = 'tender_pricing_confirmation';
    case purchase_orders_delivery = 'purchase_orders_delivery';
    case outstanding_order_status = 'outstanding_order_status';
    case other_supporting = 'other_supporting';

    // Kyle, 2026-12-16: an earlier Ad Hoc application, uploaded in Previous Ad Hoc Purchase.
    case previous_application = 'previous_application';

    // Kyle, 2026-12-10: uploaded by the CMO's Office, never part of the vendor's request.
    case non_objection_letter = 'non_objection_letter';
    case hardcopy_request = 'hardcopy_request';

    // Kyle, 2026-12-16: a file attached to a query message (documents.query_message_id), never part of the request.
    case query_attachment = 'query_attachment';

    /** @return list<string> the purposes only the CMO's Office uploads */
    public static function ministry(): array
    {
        return [self::non_objection_letter->value, self::hardcopy_request->value];
    }

    /** @return list<string> the purposes that are not the vendor's request documents */
    public static function notOfRequest(): array
    {
        return [...self::ministry(), self::query_attachment->value];
    }
}
