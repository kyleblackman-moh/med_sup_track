<?php

namespace App\Submissions;

use App\Models\ProcurementType;
use Illuminate\Support\Str;

/**
 * FORM-ERR-1 (C): the validation messages for a request save, in the words the
 * form shows. A field is named by its label ("Qty Requested"); a row
 * column by the row and the column header exactly as the table shows them
 * ("Quotation Row 1: Quantity needs to be a number, for example 2800."). No
 * dotted key and no snake_case reaches the user (RequisitionMessagesTest).
 *
 * Messages are keyed by rule, with "*" for the row index; Laravel fills in
 * ":position" (the 1-based row number) and ":max".
 */
final class RequisitionMessages
{
    /** Each row section's row label, as the table shows it ("Quotation Row 1", "Batch 1"). */
    public const ROW_LABELS = [
        'quotations' => 'Quotation Row',
        'tender_awards' => 'Supplier Row',
        'purchase_orders' => 'Order Row',
        'previous_orders' => 'Tender Excess Order Row', // Kyle, 2026-11-27
        'stock_expiries' => 'Item', // Kyle, 2026-11-26: "Item 1" (was "Batch 1")
        'variation_rows' => 'Variation Row',
        'requested_variations' => 'Requested Variation Row', // Kyle, 2026-11-30
    ];

    /** Each row section as a whole, for list-level messages. */
    public const SECTION_LABELS = [
        'quotations' => 'Quotations',
        'tender_awards' => 'Awarded Suppliers',
        'purchase_orders' => 'Purchase Orders Under the Original Tender', // Kyle, 2026-11-27 (was Orders)
        'previous_orders' => 'Approved Tender Excesses', // Kyle, 2026-11-27
        'stock_expiries' => 'Stock Items', // Kyle, 2026-11-26
        'variation_rows' => 'Subsequently Approved by MoH', // Kyle, 2026-11-29: throughout
        'requested_variations' => 'Details of Variation Requested', // Kyle, 2026-11-30
    ];

    /** Request field labels, as the form shows them. Anything not listed is named from its key (label()). */
    public const FIELD_LABELS = [
        'din' => 'DIN',
        'drug_registered' => 'Is the Drug Registered?',
        'item_description' => 'Item Description', // Kyle, 2026-12-03 (was Item Name; the column keeps its name)
        'quantity_requested' => 'Qty Requested',
        'unit_of_measure' => 'Unit of Measure',
        'clinical_note' => 'Clinical Importance (Purpose of Drugs)',
        'tender_reference' => 'Contract Reference',
        'tender_issue_explanation' => 'Issues Affecting the Tender Qty',
        'tender_cycle_start' => 'Tender Cycle Start',
        'tender_cycle_end' => 'Tender Cycle End',
        'quantity_on_order' => 'Qty on Order',
        'quantity_on_hand' => 'Qty on Hand', // Kyle, 2026-11-24: typed (was the batch total)
        'stock_location' => 'Location',
        'average_monthly_consumption' => 'Average Monthly Consumption',
        'rfq_audience' => 'RFQ Sent To',
        'variation_kind' => 'Variation Requested',
        'quantity_to_purchase' => 'Qty to Purchase',
        'quoted_price_acceptable' => 'Quoted Price Is Acceptable',
        'price_note' => 'Notes on Bid', // Kyle, 2026-12-02 (was Note on the Price)
        'rha_stock' => 'RHA Stock',
        'rfq_date' => 'RFQ Date',
        // Kyle, 2026-11-27: printed by the request letter.
        'purpose_of_request' => 'Purpose of Request',
        'purpose_summary' => 'Purpose Summary',
        'outstanding_order_note' => 'Outstanding Order Note',
        'additional_notes' => 'Additional Notes',
        'previous_case_id' => 'Previous Ad Hoc Application', // Kyle, 2026-12-16
        'variation_reason' => 'Reason Provided by Supplier', // Kyle, 2026-11-30
        'variation_assessment' => 'Assessment of the Proposed Variation',
        'variation_recommendation' => "NIPDEC's Recommendation",
        'variation_conditions' => 'Proposed Conditions / Controls',
        'basis_of_recommendation' => 'Basis of Recommendation',
        'rfq_number' => 'RFQ Number',
    ];

    /** Row column headers per section, exactly as each table shows them. */
    public const COLUMN_LABELS = [
        'quotations' => [
            'supplier_name' => 'Supplier',
            'quantity_offered' => 'Qty (Bid)', // Kyle, 2026-12-15
            'unit_price' => 'Unit Price',
            'lead_time_days' => 'Lead Time (Days)',
            'quantity_available_now' => 'Ex Stock',
            'is_recommended' => 'Recommended',
            'recommended_quantity' => 'Qty Recommended', // Kyle, 2026-12-15
            'reason_accepted_excluded' => 'Reason for Justification', // Kyle, 2026-11-26: on the recommended quotation
            'vat_rate' => 'VAT %', // Kyle, 2026-12-02: typed per quotation
            'country_of_manufacture' => 'Country of Manufacture',
        ],
        'tender_awards' => [
            'supplier_name' => 'Supplier',
            'percentage_awarded' => '% Awarded', // 2026-11-24: typed
            'quantity_awarded' => 'Qty Awarded', // 2026-11-25: "Qty" throughout the vendor form
            'country_of_manufacture' => 'Country of Manufacture', // Kyle, 2026-12-02
        ],
        'purchase_orders' => [
            'award_id' => 'Supplier',
            'po_number' => 'P.O #', // Kyle, 2026-11-26
            'ordered_on' => 'Date Ordered',
            'delivery_eta' => 'Delivery Date',
            'delivery_state' => 'Delivery Status',
            'delivery_date' => 'Delivery Date',
            'delivery_note' => 'Delivery Note No.', // 2026-11-25
            'remarks' => 'Remarks', // Kyle, 2026-12-11
            'delivery_status' => 'Other Delivery Status', // 2026-11-25: the description of Other
            'quantity_ordered' => 'Qty Ordered',
            'quantity_delivered' => 'Qty Delivered',
        ],
        'stock_expiries' => ['item_name' => 'Drug Name', 'expiry_date' => 'Expiry Date', 'quantity' => 'Qty', 'batch_number' => 'Batch/Lot Number'],
        // Kyle, 2026-11-30: the template's columns (Details of Variation Requested has the same).
        'variation_rows' => [
            'supplier_name' => 'Supplier Name',
            'correspondence_date' => 'Correspondence Date',
            'variation_type' => 'Variation Type',
            'variation_type_other' => 'Other Variation Type',
            'existing_detail' => 'Existing Detail', // Kyle, 2026-11-30: the "from" of the change
            'proposed_detail' => 'Proposed Variation Detail',
            'effective_date' => 'Effective Date',
            'applicable_po' => 'Applicable PO/Order',
            'remarks' => 'Remarks',
            // Rows saved before 2026-11-30.
            'effective_detail' => 'Effective Date / Application P.O.',
        ],
    ];

    /** Words kept in capitals when a label is made from a key. */
    private const ACRONYMS = ['din' => 'DIN', 'rha' => 'RHA', 'rfq' => 'RFQ', 'vat' => 'VAT', 'po' => 'PO', 'eta' => 'ETA'];

    private const SMALL_WORDS = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'in', 'of', 'on', 'or', 'the', 'to', 'with'];

    /** FORM-SAVE-1: the cross-field date rule at save (RequisitionRules::crossFieldErrors); only the end date carries it. */
    public const CYCLE_END_BEFORE_START = 'Tender Cycle End needs to be on or after Tender Cycle Start.';

    /** Shown for a row the page cannot have produced (a stale or forged id): the fix is a reload. */
    public const ROW_RELOAD = 'could not be saved. Reload the page and try again.';

    /** @return array<string, string> rule key => message */
    public static function for(ProcurementType $type): array
    {
        $messages = [
            'requisition.array' => 'The request '.self::ROW_RELOAD,
            'previous_request_in_cycle.boolean' => 'Answer Yes or No: was a request previously made in this current tender cycle?',
            'previous_request_in_cycle.missing' => 'This question is not part of this request type.',
        ];

        foreach (RequisitionRules::requisitionFields($type->code) as $field => $spec) {
            $messages += self::forField("requisition.{$field}", self::fieldLabel($field), $spec);
        }

        $formSections = ProcurementTypeProfile::for($type)->isAdHocForm() ? RequisitionRules::FORM_SECTIONS : [];

        foreach ([...ProcurementTypeProfile::SECTIONS, ...$formSections] as $section) {
            $title = self::SECTION_LABELS[$section];
            $row = self::ROW_LABELS[$section].' :position';

            $messages += [
                "{$section}.array" => "{$title} ".self::ROW_RELOAD,
                "{$section}.list" => "{$title} ".self::ROW_RELOAD,
                "{$section}.max" => "{$title}: add no more than :max rows.",
                "{$section}.missing" => "{$title} are not part of this request type.",
                "{$section}.*.array" => "{$row} ".self::ROW_RELOAD,
            ];

            foreach (RequisitionRules::rowFields($section, $type->code) as $column => $spec) {
                if ($column === 'id' || $column === 'client_key') {
                    // Never typed: only a stale page or a forged payload gets these wrong.
                    foreach (['integer', 'min', 'string', 'max', 'distinct'] as $rule) {
                        $messages["{$section}.*.{$column}.{$rule}"] = "{$row} ".self::ROW_RELOAD;
                    }

                    continue;
                }

                $messages += self::forField("{$section}.*.{$column}", "{$row}: ".self::columnLabel($section, $column), $spec);
            }
        }

        // The narrower DIN wording kept from V2-5.
        return [...$messages, ...RequisitionRules::MESSAGES];
    }

    /** "Quotation Row 3": a row label by section and 0-based index (SaveRequisition's own errors). */
    public static function rowLabel(string $section, int $index): string
    {
        return (self::ROW_LABELS[$section] ?? 'Row').' '.($index + 1);
    }

    public static function fieldLabel(string $field): string
    {
        return self::FIELD_LABELS[$field] ?? self::label($field);
    }

    public static function columnLabel(string $section, string $column): string
    {
        // Kyle, 2026-11-27: the Approved Tender Excesses table has the original tender orders' columns.
        // Kyle, 2026-11-30: Details of Variation Requested has Subsequently Approved's columns.
        $columns = self::COLUMN_LABELS[match ($section) {
            'previous_orders' => 'purchase_orders',
            'requested_variations' => 'variation_rows',
            default => $section,
        }] ?? [];

        return $columns[$column] ?? self::fieldLabel($column);
    }

    /** "average_monthly_consumption" => "Average Monthly Consumption"; acronyms stay capitals, small words lowercase. */
    private static function label(string $key): string
    {
        $words = explode('_', $key);

        return implode(' ', array_map(
            fn (string $word, int $i) => self::ACRONYMS[$word] ?? ($i > 0 && in_array($word, self::SMALL_WORDS, true) ? $word : Str::ucfirst($word)),
            $words,
            array_keys($words),
        ));
    }

    /**
     * Messages for every rule rulesFor() gives a field of this spec.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, string>
     */
    private static function forField(string $path, string $name, array $spec): array
    {
        $common = [
            "{$path}.required" => "{$name} is required.",
            "{$path}.missing" => "{$name} is not part of this request type.",
        ];

        return $common + match ($spec['type']) {
            'string', 'text' => [
                "{$path}.string" => "{$name} needs to be text.",
                "{$path}.max" => "{$name} needs to be :max characters or fewer.",
            ],
            'digits' => [
                "{$path}.string" => "{$name} needs to be text.",
                "{$path}.max" => "{$name} needs to be :max characters or fewer.",
                "{$path}.regex" => "{$name} needs to contain digits only.",
            ],
            'din' => [
                "{$path}.string" => "{$name} needs to be text.",
                "{$path}.max" => "{$name} needs to be :max characters or fewer.",
            ],

            'qtytext' => [
                "{$path}.string" => "{$name} needs to be text.",
                "{$path}.max" => "{$name} needs to be :max characters or fewer.",
                "{$path}.regex" => "{$name} needs to include the quantity in numbers, with up to 2 decimal places, for example 500 Boxes of 10.",
            ],
            'qty' => [
                "{$path}.numeric" => "{$name} needs to be a number, for example 2800.",
                "{$path}.regex" => "{$name} needs to be 0 or more, with up to 2 decimal places, for example 2800.",
            ],
            'price' => [
                "{$path}.numeric" => "{$name} needs to be a number, for example 12.50.",
                "{$path}.regex" => "{$name} needs to be 0 or more, with up to 4 decimal places, for example 12.50.",
            ],
            'rate' => [
                "{$path}.numeric" => "{$name} needs to be a number, for example 12.5.",
                "{$path}.regex" => "{$name} needs to be from 0 to 100, with up to 2 decimal places, for example 12.5.",
                "{$path}.max" => "{$name} needs to be from 0 to 100, with up to 2 decimal places, for example 12.5.",
            ],
            'smallint' => [
                "{$path}.integer" => "{$name} needs to be a whole number, for example 14.",
                "{$path}.between" => "{$name} needs to be a whole number from 0 to 32767.",
            ],
            'date' => [
                "{$path}.date_format" => "{$name} needs to be a date.",
            ],
            'enum' => [
                "{$path}.enum" => "{$name} needs to be one of the options.",
            ],
            'bool' => [
                "{$path}.boolean" => "{$name} needs to be Yes or No.",
            ],
            'currency' => [
                "{$path}.string" => "{$name} needs to be text.",
                "{$path}.regex" => "{$name} needs to be a 3-letter currency code, for example TTD.",
            ],
            'rowid' => [
                // award_id: the order's supplier, chosen from the award rows.
                "{$path}.integer" => "{$name} needs to be one of the awarded suppliers.",
                "{$path}.min" => "{$name} needs to be one of the awarded suppliers.",
            ],
            'caseid' => [
                // previous_case_id: an earlier application, chosen from a list.
                "{$path}.string" => "{$name} needs to be one of the options.",
                "{$path}.ulid" => "{$name} needs to be one of the options.",
            ],
        };
    }
}
