<?php

namespace App\Submissions;

use App\Enums\DeliveryState;
use App\Enums\DocumentPurpose;
use App\Enums\ScanStatus;
use App\Enums\VariationChange;
use App\Enums\VariationKind;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Support\Decimal;
use App\Support\Display;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The one request form (slice V2-1): per request type, the sections it shows
 * (in order) and what must be filled in before it can be submitted. The single
 * source for SubmissionReadiness, SubmitCase's discard of hidden data, the
 * review summary and the visible-sections list sent to the form.
 *
 * Interim rules until the CMO's office confirms them. Read-only.
 *
 * Errors are keyed like the payload ("requisition.din", "tender_awards",
 * "quotations.0.unit_price", "variation_rows.0.effective_detail"), so the form can link
 * to the field; sectionOf() maps a key to its section. Rows are re-indexed
 * from 0 in saved order. A completely blank row never reaches here
 * (SaveRequisition drops it); every saved row must be complete.
 */
final class RequestSections
{
    /** Every section, in form order. */
    public const ORDER = [
        'request_type', // V2-5: the type cards, the tender cycle and the previous-request question
        'item_tender',
        'variation_details',
        'awarded_supplier',
        'existing_arrangement',
        'previous_purchase', // Kyle, 2026-12-16: an Ad Hoc Price or Other Variation only, instead of the two above
        'stock',
        'quotation_comparison',
        // Kyle, 2026-11-30: Change of Manufacturer/Country of Origin only (ORDER_FOR).
        'variation_requested',
        'variation_assessment',
        'variation_recommendation',
        'approval_sought',
        // Kyle, 2026-11-30: one optional text box on every type, just before Documents.
        'additional_notes',
        'documents',
    ];

    /**
     * Kyle, 2026-11-30: form codes with their own order (the Tender Variation
     * template). Every other code uses ORDER. Subsequently Approved by MoH is
     * listed where it shows on a Yes; isVisible() still decides.
     *
     * @var array<string, list<string>>
     */
    private const TEMPLATE_ORDER = [
        // Kyle, 2026-12-01: the approved changes sit just before the change requested now.
        // Kyle, 2026-12-10: Quotation Comparison shows on every request type, the Tender Variation too (optional there).
        'request_type', 'item_tender', 'awarded_supplier', 'existing_arrangement', 'previous_purchase', 'stock', 'quotation_comparison',
        'variation_details', 'variation_requested', 'variation_assessment', 'variation_recommendation', 'approval_sought',
        'additional_notes', 'documents',
    ];

    private const ORDER_FOR = [
        ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER => self::TEMPLATE_ORDER,
        // Kyle, 2026-11-30: Change of Price follows the same template.
        ProcurementTypeProfile::TENDER_VARIATION_PRICE => self::TEMPLATE_ORDER,
        ProcurementTypeProfile::AD_HOC_NOT_AWARDED => self::NO_AWARDS_ORDER,
        // Kyle, 2026-12-16: Not Awarded with a ticked reason, and an Ad Hoc Price or Other Variation.
        ProcurementTypeProfile::AD_HOC_EMERGENCY_NOT_AWARDED => self::NO_AWARDS_ORDER,
        ProcurementTypeProfile::AD_HOC_UNABLE_NOT_AWARDED => self::NO_AWARDS_ORDER,
        ProcurementTypeProfile::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => self::NO_AWARDS_ORDER,
        ProcurementTypeProfile::AD_HOC_VARIATION => self::NO_AWARDS_ORDER,
    ];

    /**
     * Kyle, 2026-12-11: nothing was awarded, so Ad Hoc - Not Awarded has no
     * Awarded Supplier and no orders. It is ORDER without those two. Kyle,
     * 2026-12-16: an Ad Hoc Price Variation or Other Variation has neither too.
     */
    private const NO_AWARDS_ORDER = [
        'request_type', 'item_tender', 'variation_details', 'previous_purchase', 'stock', 'quotation_comparison',
        'variation_requested', 'variation_assessment', 'variation_recommendation', 'approval_sought',
        'additional_notes', 'documents',
    ];

    /**
     * Section labels that differ on a form code. Kyle, 2026-12-16: a Tender Excess asks for the
     * excess quantity from each awarded supplier, so its quotations have their own heading.
     *
     * @var array<string, array<string, string>>
     */
    private const LABELS_FOR = [
        ProcurementTypeProfile::TENDER_EXCESS => ['quotation_comparison' => 'Excess Quantity Required'],
    ];

    /**
     * Kyle, 2026-11-30: the fields (and row columns, as "<section>.<column>", or
     * whole row sections) the Tender Variation template leaves out. Never
     * required; SubmitCase discards them at submit.
     *
     * @var array<string, list<string>>
     */
    private const HIDDEN_FOR = [
        ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER => self::TEMPLATE_HIDDEN,
        ProcurementTypeProfile::TENDER_VARIATION_PRICE => self::TEMPLATE_HIDDEN,
        // Kyle, 2026-12-11: the hidden orders section's two notes.
        ProcurementTypeProfile::AD_HOC_NOT_AWARDED => self::NO_AWARDS_HIDDEN,
        ProcurementTypeProfile::AD_HOC_EMERGENCY_NOT_AWARDED => self::NO_AWARDS_HIDDEN,
        ProcurementTypeProfile::AD_HOC_UNABLE_NOT_AWARDED => self::NO_AWARDS_HIDDEN,
        ProcurementTypeProfile::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => self::NO_AWARDS_HIDDEN,
        ProcurementTypeProfile::AD_HOC_VARIATION => self::NO_AWARDS_HIDDEN,
    ];

    private const NO_AWARDS_HIDDEN = ['tender_issue_explanation', 'outstanding_order_note'];

    private const TEMPLATE_HIDDEN = [
        // Kyle, 2026-11-30 (the PDF letter): Clinical Importance, the award's Country of
        // Origin and the orders table are shown again; the letter prints them.
        // Kyle, 2026-12-09: the stock items table (and No Stock on Hand) is shown again.
        'quantity_requested', 'purpose_of_request', 'purpose_summary', 'quantity_on_order',
        // The orders section's notes.
        'tender_issue_explanation', 'outstanding_order_note',
    ];

    /** Kyle, 2026-11-30: the hidden sections whose saved data SubmitCase can discard (the orders before the awards they point at). */
    private const DISCARDABLE = [
        'variation_details', 'existing_arrangement', 'awarded_supplier', 'quotation_comparison',
        'variation_requested', 'variation_assessment', 'variation_recommendation',
    ];

    public const LABELS = [
        'request_type' => 'Request Type',
        'item_tender' => 'Item Details', // Kyle, 2026-12-10 (was Item and Tender Details)
        // Kyle, 2026-11-29: "Subsequently Approved by MoH" throughout. Kyle, 2026-11-30: shown only
        // when the previous-request answer is Yes.
        'variation_details' => 'Subsequently Approved by MoH',
        'awarded_supplier' => 'Awarded Supplier',
        'existing_arrangement' => 'Orders Placed with Awarded Suppliers',
        'previous_purchase' => 'Previous Ad Hoc Purchase', // Kyle, 2026-12-16
        'stock' => 'Stock',
        'quotation_comparison' => 'Quotation Comparison',
        // Kyle, 2026-11-30: the Tender Variation template's sections.
        'variation_requested' => 'Details of Variation Requested',
        'variation_assessment' => 'Assessment of the Proposed Variation',
        'variation_recommendation' => 'Technical Evaluation and Recommendation',
        'approval_sought' => 'Approval Sought',
        'additional_notes' => 'Additional Notes',
        'documents' => 'Documents',
    ];

    /**
     * Kyle, 2026-11-24: sections shown only for some types. Hidden ones are not
     * checked, stay in the draft (the type may change back) and are discarded at
     * submit, like the variation details.
     *
     * @var array<string, list<string>> section => the types that show it
     */
    public const SECTIONS_FOR_TYPES = [
        // Kyle, 2026-11-25: Orders Placed with Awarded Suppliers shows for every type again (as the spec).
        // Kyle, 2026-11-30: Subsequently Approved by MoH shows only when the previous-request
        // answer is Yes, on every type (isVisible); no type shows it always. Kept here, empty, so a
        // No discards its rows at submit (discardedAtSubmit).
        'variation_details' => [],
        'previous_purchase' => ProcurementTypeProfile::PREVIOUS_PURCHASE_FORMS,
        'variation_requested' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'variation_assessment' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'variation_recommendation' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'approval_sought' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
    ];

    /**
     * Kyle, 2026-11-27: types that always show the Approved Tender Excesses
     * table in Orders Placed with Awarded Suppliers; every other type shows it when
     * the previous-request answer is Yes. Its rows are optional, like the
     * original tender orders.
     */
    private const PREVIOUS_ORDERS_FOR_TYPES = [ProcurementTypeProfile::TENDER_EXCESS];

    /** The Approved Tender Excesses table's payload section, as discardedAtSubmit() names it. */
    public const PREVIOUS_ORDERS = 'previous_orders';

    /**
     * What each type requires beyond the rules every type shares.
     * Documents are configured per type in procurement_type_documents.
     *
     * V2-5: the variation details are no longer per type; they are required
     * whenever the previous-request answer is Yes.
     *
     * @var array<string, array{contract_reference: bool, awarded_supplier: bool, stock: bool, quotations: bool}>
     */
    private const REQUIRES = [
        ProcurementTypeProfile::AD_HOC_EMERGENCY => ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::AD_HOC_TENDER_UNABLE => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => true, 'quotations' => true],
        // Kyle, 2026-12-14: both reasons ticked: what each asks for, so as Tender Unable to Supply (the stricter).
        ProcurementTypeProfile::AD_HOC_EMERGENCY_TENDER_UNABLE => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::AD_HOC_NOT_AWARDED => ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        // Kyle, 2026-12-16: without awards; the contract reference is still asked for where Tender Unable to Supply is ticked.
        ProcurementTypeProfile::AD_HOC_EMERGENCY_NOT_AWARDED => ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::AD_HOC_UNABLE_NOT_AWARDED => ['contract_reference' => true, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => ['contract_reference' => true, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::AD_HOC_VARIATION => ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::TENDER_EXCESS => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => true, 'quotations' => true],
        ProcurementTypeProfile::TENDER_VARIATION => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => false, 'quotations' => false],
        // Kyle, 2026-11-30: the template asks for the stock (Qty on Hand and Average Monthly Consumption).
        ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => true, 'quotations' => false],
        ProcurementTypeProfile::TENDER_VARIATION_PRICE => ['contract_reference' => true, 'awarded_supplier' => true, 'stock' => true, 'quotations' => false],
        // Kyle, 2026-11-29: interim, as Ad Hoc - Emergency, until the CMO's office confirms.
        ProcurementTypeProfile::SPECIAL_REQUEST => ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => true, 'quotations' => true],
    ];

    /** Section => the request fields and child sections shown in it. */
    public const SECTION_FIELDS = [
        // V2-5: the type, the tender cycle and the previous-request question.
        'request_type' => ['request_type', 'variation_kind', 'tender_cycle_start', 'tender_cycle_end', 'previous_request_in_cycle', 'tender_reference'],
        'item_tender' => [
            'item_description', 'strength', 'dosage_form', 'din', 'quantity_requested', 'unit_of_measure',
            'clinical_note', 'drug_registered', 'tender_issue_explanation',
            'purpose_of_request', 'purpose_summary', // Kyle, 2026-11-27
            'tender_outcome', // unused since V2-1; the old screen still shows it until V2-2
        ],
        'variation_details' => ['variation_rows'],
        'awarded_supplier' => ['tender_awards'],
        'existing_arrangement' => ['purchase_orders', 'previous_orders', 'quantity_on_order', 'outstanding_order_note'],
        'previous_purchase' => ['previous_case_id'],
        'stock' => ['stock_location', 'average_monthly_consumption', 'quantity_on_hand', 'no_stock_on_hand', 'stock_expiries'],
        'quotation_comparison' => [
            'rfq_audience', 'quotations', 'quantity_to_purchase',
            'tender_price', 'previous_price', 'quoted_price_acceptable', 'price_note',
            'basis_of_recommendation', 'rfq_number', // Kyle, 2026-11-27
        ],
        // Kyle, 2026-11-30: the template's sections (filled in by their tasks).
        'variation_requested' => ['requested_variations', 'variation_reason'],
        'variation_assessment' => ['variation_assessment'],
        'variation_recommendation' => ['variation_recommendation', 'variation_conditions'],
        'approval_sought' => [],
        'additional_notes' => ['additional_notes'],
        'documents' => ['documents'],
    ];

    /**
     * The columns each saved row must have: section => [row label, [field => what to enter]].
     *
     * @var array<string, array{0: string, 1: array<string, string>}>
     */
    public const ROW_FIELDS = [
        'tender_awards' => ['Award row', [
            'supplier_name' => 'enter the supplier',
            'quantity_awarded' => 'enter the quantity awarded',
            'unit_cost' => 'enter the unit cost',
        ]],
        // Kyle, 2026-11-23: the delivery status too (the delivery date is required unless
        // the status is Not delivered: orders()).
        'purchase_orders' => ['Order row', [
            'award_id' => 'choose the supplier from the award rows',
            'po_number' => 'enter the P.O #',
            'quantity_ordered' => 'enter the quantity ordered',
            'delivery_state' => 'choose the delivery status',
        ]],
        // Kyle, 2026-11-27: Approved Tender Excesses, the same columns.
        'previous_orders' => ['Tender excess order row', [
            'award_id' => 'choose the supplier from the award rows',
            'po_number' => 'enter the P.O #',
            'quantity_ordered' => 'enter the quantity ordered',
            'delivery_state' => 'choose the delivery status',
        ]],
        // Kyle, 2026-11-26: a stock item is its drug name and expiry date (the quantity on hand is one typed field).
        'stock_expiries' => ['Stock item', [
            'item_name' => 'enter the drug name',
            'expiry_date' => 'enter the expiry date',
            'quantity' => 'enter the quantity', // Kyle, 2026-12-02: the quantity expiring on that date
        ]],
        'quotations' => ['Quotation', [
            'supplier_name' => 'enter the supplier',
            'unit_price' => 'enter the unit price',
            // Kyle, 2026-12-02: no Qty here: on a Tender Excess it is the Qty Requested, copied by
            // QuotationQuantity; Kyle, 2026-12-15: elsewhere it is typed and required (quotations()).
        ]],
        // V2-5: a variation row's columns are required once the row is entered. Kyle, 2026-11-30:
        // the template's columns (Remarks optional; Other's description: variations()).
        'variation_rows' => ['Variation row', self::VARIATION_ROW_FIELDS],
        'requested_variations' => ['Requested variation row', self::VARIATION_ROW_FIELDS],
    ];

    /** V2-5: when the answer is Yes, at least one complete variation row. */
    public const VARIATION_ROW_NEEDED = 'Add at least one variation.';

    /** Kyle, 2026-11-30: Change of Manufacturer needs at least one complete requested variation. */
    public const REQUESTED_VARIATION_NEEDED = 'Add at least one requested variation.';

    public const VARIATION_REASON_NEEDED = 'Enter the reason provided by the supplier.';

    public const VARIATION_RECOMMENDATION_NEEDED = "Enter NIPDEC's recommendation.";

    public const REQUEST_TYPE_NEEDED = 'Choose a request type';

    /** Kyle, 2026-12-16: a draft saved while the Ad Hoc ticks could go with Not Awarded or a variation. */
    public const AD_HOC_ONE_CHOICE = 'Choose Emergency and/or Tender Unable to Supply, or Not Awarded, or Price Variation, or Other Variation.';

    /** V2-5: the previous-request question (every type) must be answered to submit. */
    public const PREVIOUS_REQUEST_NEEDED = 'Answer whether a request was previously made in this tender cycle.';

    private const VARIATION_KIND_REQUIRED = [
        ProcurementTypeProfile::TENDER_VARIATION, ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER, ProcurementTypeProfile::TENDER_VARIATION_PRICE,
        ProcurementTypeProfile::AD_HOC_VARIATION, 'AD_HOC_VARIATION:PRICE', 'AD_HOC_VARIATION:MANUFACTURER_ORIGIN',
    ];

    /**
     * Kyle, 2026-12-15: the Ad Hoc types offer Price Variation and Other Variation. Kyle, 2026-12-16: one choice
     * with Not Awarded, so never on a Not Awarded type; chosen, it replaces Awarded Supplier and the orders with
     * Previous Ad Hoc Purchase, and Other Variation adds the variation template's sections (formCode).
     */
    private const VARIATION_KIND_OPTIONAL = [
        ProcurementTypeProfile::AD_HOC_EMERGENCY, ProcurementTypeProfile::AD_HOC_TENDER_UNABLE,
        ProcurementTypeProfile::AD_HOC_EMERGENCY_TENDER_UNABLE,
        'AD_HOC_EMERGENCY:PRICE', 'AD_HOC_TENDER_UNABLE:PRICE', 'AD_HOC_EMERGENCY_TENDER_UNABLE:PRICE',
        'AD_HOC_EMERGENCY:MANUFACTURER_ORIGIN', 'AD_HOC_TENDER_UNABLE:MANUFACTURER_ORIGIN', 'AD_HOC_EMERGENCY_TENDER_UNABLE:MANUFACTURER_ORIGIN',
    ];

    /** Kyle, 2026-12-16: a link to an earlier application, an uploaded one, or both. */
    public const PREVIOUS_PURCHASE_NEEDED = 'Choose the previous Ad Hoc application, or upload it as a PDF.';

    public const PREVIOUS_PURCHASE_SCANNING = 'The previous application you uploaded is still being virus-checked. Try again in a few minutes.';

    /** Kyle, 2026-11-29: a Tender Variation names what changes. */
    public const VARIATION_KIND_NEEDED = 'Choose Price Variation or Other Variation.';

    /** Section states (the form's progress strip and section headers): see state(). */
    public const COMPLETE = 'complete';

    public const INCOMPLETE = 'incomplete';

    public const OPTIONAL = 'optional';

    public const BLOCKED = 'blocked';

    /**
     * Slice V2-1c: the sections whose requirement depends on the type. Until a
     * type is chosen (NOT_SELECTED, or the old AD_HOC) they are never Complete
     * or Optional: not complete, with the note REQUEST_TYPE_NEEDED.
     * Orders Placed with Awarded Suppliers is optional for every type, but is held too so an
     * empty unselected draft shows no section as done.
     */
    public const TYPE_DEPENDENT = [
        'awarded_supplier', 'existing_arrangement', 'stock', 'quotation_comparison', 'documents',
    ];

    /** Kyle, 2026-11-30: the required columns of both variation tables. */
    private const VARIATION_ROW_FIELDS = [
        'supplier_name' => 'enter the supplier',
        'correspondence_date' => 'enter the correspondence date',
        'variation_type' => 'choose the variation type',
        // Kyle, 2026-11-30: the change as two parts, what it is now and what it becomes.
        'existing_detail' => 'enter the existing detail',
        'proposed_detail' => 'enter the proposed variation detail',
        'effective_date' => 'enter the effective date',
        'applicable_po' => 'enter the applicable PO or order',
    ];

    /** Kyle, 2026-11-30: both variation tables' columns, in table order. */
    public const VARIATION_COLUMNS = [
        'supplier_name', 'correspondence_date', 'variation_type', 'variation_type_other',
        'existing_detail', 'proposed_detail', 'effective_date', 'applicable_po', 'remarks',
    ];

    /**
     * Kyle, 2026-11-30: the award column a variation type changes. A requested
     * variation of one of these takes its Existing Detail from the award.
     */
    public const AWARD_COLUMN_FOR_TYPE = [
        'MANUFACTURER' => 'manufacturer',
        'COUNTRY_OF_ORIGIN' => 'country_of_origin',
        'COUNTRY_OF_MANUFACTURE' => 'country_of_manufacture', // Kyle, 2026-12-16
        'BRAND' => 'brand',
        // Kyle, 2026-11-30: a price change starts from the awarded unit cost ("$80.00").
        'PRICE_INCREASE' => 'unit_cost',
        'PRICE_DECREASE' => 'unit_cost',
    ];

    /** Kyle, 2026-11-30: a variation type that doesn't belong to the chosen variation kind. */
    public const TYPE_NOT_FOR_KIND = 'Variation Type must be a :kind change.';

    public const EXISTING_NOT_AWARD = 'Existing Detail must match the award (:value).';

    /** Kyle, 2026-12-16: the manufacturer, brand and countries are never typed here; they come from the award. */
    public const EXISTING_FROM_AWARD = 'Existing Detail comes from Awarded Supplier. Enter the supplier\'s :column there.';

    /** Kyle, 2026-12-01: an earlier approved change of the same kind sets what is true now. */
    public const EXISTING_NOT_APPROVED = 'Existing Detail must match the latest approved change (:value).';

    public const VARIATION_ASSESSMENT_NEEDED = 'Enter the assessment of the proposed variation.';

    public const CORRESPONDENCE_IN_FUTURE = 'Correspondence date must be today or earlier.';

    public const AWARD_ROW_NEEDED = 'Add at least one awarded supplier.';

    /**
     * Kyle, 2026-11-23: request fields shown only for some types. Hidden ones are
     * not required, stay in the draft (the type may change back) and are cleared
     * at submit (SubmitCase), like the variation details.
     *
     * @var array<string, list<string>> field => the types that show it
     */
    public const FIELDS_FOR_TYPES = [
        // Kyle, 2026-12-15: no Price Comparison on Tender Excess, its only type, so no type shows them.
        'tender_price' => [],
        'previous_price' => [],
        // Kyle, 2026-11-29: what the variation changes. Kyle, 2026-12-15: on the Ad Hoc types too, where it is optional.
        'variation_kind' => [...self::VARIATION_KIND_REQUIRED, ...self::VARIATION_KIND_OPTIONAL],
        // Kyle, 2026-11-30: the Tender Variation template's text boxes (Change of Manufacturer only).
        'variation_reason' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'variation_assessment' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'variation_recommendation' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'variation_conditions' => ProcurementTypeProfile::TEMPLATE_VARIATIONS,
        'previous_case_id' => ProcurementTypeProfile::PREVIOUS_PURCHASE_FORMS, // Kyle, 2026-12-16
        // Kyle, 2026-11-25: tender_issue_explanation lives in Orders Placed with Awarded Suppliers, which
        // shows for every type again, so it is no longer limited.
    ];

    /* Kyle, 2026-11-23: the quantity and date rules. ":n" and ":x" are filled with display quantities. */
    public const QUANTITY_OVER_REQUESTED = 'Quantity cannot be more than the quantity requested (:n).';

    /** Kyle, 2026-12-03: a quotation row's Qty is the Qty Requested. */
    public const QUOTE_QUANTITY_NOT_REQUESTED = 'Qty must be the Qty Requested (:n).';

    public const ORDERED_IN_FUTURE = 'Date ordered must be today or earlier.';

    /** Kyle, 2026-12-08. */
    public const PO_NUMBER_REPEATED = 'This P.O # is already used on another order. Each P.O # must be unique.';

    public const DELIVERY_IN_FUTURE = 'Delivery date must be today or earlier.';

    public const DELIVERY_BEFORE_ORDERED = 'Delivery date cannot be before the date ordered.';

    /** The form's time zone: "today" for the date rules. */
    public const LOCAL_TIMEZONE = 'America/Port_of_Spain';

    public const QUOTATION_NEEDED = 'Add at least one quotation.';

    public const RECOMMEND_ONE = 'Tick Recommended on at least one quotation.';

    /** Kyle, 2026-12-15. */
    public const RECOMMENDED_OVER_BID = 'Qty Recommended cannot be more than the Qty (Bid) (:n).';

    public const CYCLE_END_BEFORE_START = 'The tender cycle end cannot be before its start.';

    /**
     * Kyle, 2026-11-24: the tender cycle may not start in the future (Port of Spain).
     * Kyle, 2026-12-16: no limit on the end date (it was capped at today); it only stays on or after the start.
     */
    public const CYCLE_START_AFTER_TODAY = 'The tender cycle cannot start after today.';

    /**
     * The sections a type shows, in form order, with whether each is optional
     * for that type. Unknown types (the old AD_HOC) show every shared section.
     *
     * Slice V2-1c: while no type is chosen, a type-dependent section is never
     * optional and carries the note "Choose a request type" (else note null).
     *
     * Documents are optional when the type requires no file ($documentsRequired,
     * from procurement_type_documents: see documentsRequired()).
     *
     * V2-5: $previousRequest is the case's previous-request answer (null =
     * not answered). Kyle, 2026-11-30: Subsequently Approved by MoH shows only when
     * it is Yes; a Yes also shows the Approved
     * Tender Excesses table (showsPreviousOrders).
     *
     * @return list<array{key: string, label: string, optional: bool, note: string|null}>
     */
    public static function visible(string $code, bool $documentsRequired = true, ?bool $previousRequest = null): array
    {
        $sections = [];
        foreach (self::orderFor($code) as $key) {
            if (self::isVisible($code, $key, $previousRequest)) {
                $waiting = self::awaitsType($code, $key);
                $sections[] = [
                    'key' => $key,
                    'label' => self::label($code, $key),
                    'optional' => ! $waiting && self::isOptional($code, $key, $documentsRequired),
                    'note' => $waiting ? self::REQUEST_TYPE_NEEDED : null,
                ];
            }
        }

        return $sections;
    }

    /**
     * Slice V2-2: per section, whether each field the form shows must be filled
     * in before a draft of $code can be submitted (true) or may stay empty
     * (false; the form marks true fields aria-required). Read from the same REQUIRES
     * and ROW_FIELDS that errors() checks. Row columns are keyed
     * "<section>.<column>" and are required whenever a row is entered (V2-5:
     * the variation rows too, "variation_rows.<column>"). Until a type is
     * chosen (V2-1c) nothing that depends on the type is optional.
     *
     * Two fields sit in a different section on the V2-2 screen than in
     * SECTION_FIELDS: the tender issues text (under Orders Placed with Awarded Suppliers) and
     * the quantity on order (under Stock). Neither has a rule.
     *
     * @return array<string, array<string, bool>>
     */
    /**
     * Kyle, 2026-11-30: the code the section rules read. A Tender Variation of
     * Change of Manufacturer/Country of Origin has its own layout; every other
     * type and kind (Change of Price, no kind yet) is its plain type code.
     * Kyle, 2026-12-16: an Ad Hoc type with a variation kind has its own too, one
     * per kind (no Awarded Supplier, no orders; Previous Ad Hoc Purchase instead).
     */
    public static function formCode(string $code, VariationKind|string|null $variationKind): string
    {
        $kind = $variationKind instanceof VariationKind ? $variationKind->value : $variationKind;

        if ($code !== ProcurementTypeProfile::TENDER_VARIATION) {
            return match ($kind) {
                VariationKind::PRICE->value => ProcurementTypeProfile::AD_HOC_PRICE_FORMS[$code] ?? $code,
                VariationKind::MANUFACTURER_ORIGIN->value => ProcurementTypeProfile::AD_HOC_OTHER_FORMS[$code] ?? $code,
                default => $code,
            };
        }

        return match ($kind) {
            VariationKind::MANUFACTURER_ORIGIN->value => ProcurementTypeProfile::TENDER_VARIATION_MANUFACTURER,
            VariationKind::PRICE->value => ProcurementTypeProfile::TENDER_VARIATION_PRICE,
            default => $code,
        };
    }

    /** The form code of a case: its type and, for a Tender Variation, its variation kind. */
    public static function caseFormCode(ProcurementCase $case): string
    {
        return self::formCode((string) $case->procurementType?->code, $case->requisition?->variation_kind);
    }

    /**
     * Kyle, 2026-11-30: every section a form code can show, in its form order.
     *
     * @return list<string>
     */
    public static function orderFor(string $code): array
    {
        return match (true) {
            in_array($code, ProcurementTypeProfile::AD_HOC_PRICE_FORMS, true) => self::NO_AWARDS_ORDER,
            in_array($code, ProcurementTypeProfile::AD_HOC_OTHER_FORMS, true) => array_values(array_diff(self::TEMPLATE_ORDER, ['awarded_supplier', 'existing_arrangement'])),
            default => self::ORDER_FOR[$code] ?? self::ORDER,
        };
    }

    /**
     * What a form code requires (REQUIRES); null until a type is chosen. Kyle, 2026-12-16: an Ad Hoc variation
     * asks what its type does, without the awards; on Other Variation the quotations are optional, as on the
     * template.
     *
     * @return array{contract_reference: bool, awarded_supplier: bool, stock: bool, quotations: bool}|null
     */
    private static function requires(string $code): ?array
    {
        $price = array_search($code, ProcurementTypeProfile::AD_HOC_PRICE_FORMS, true);
        $other = array_search($code, ProcurementTypeProfile::AD_HOC_OTHER_FORMS, true);
        $type = $price !== false ? $price : $other;

        return $type === false
            ? (self::REQUIRES[$code] ?? null)
            : [...self::REQUIRES[$type], 'awarded_supplier' => false, 'quotations' => $price !== false];
    }

    /** A section's label on a form code. */
    public static function label(string $code, string $section): string
    {
        return self::LABELS_FOR[$code][$section] ?? self::LABELS[$section];
    }

    public static function requiredFields(string $code): array
    {
        $requires = self::requires($code);
        $byType = fn (string $flag): bool => $requires === null || $requires[$flag];
        $rows = function (string $section, array $columns): array {
            $out = [];
            foreach ($columns as $column) {
                $out["{$section}.{$column}"] = array_key_exists($column, self::ROW_FIELDS[$section][1]);
            }

            return $out;
        };

        $map = [
            'request_type' => [
                // Required on a Tender Variation, optional on Ad Hoc; left out of the map where hidden.
                ...array_fill_keys(array_values(array_diff(['variation_kind'], self::hiddenFields($code))), in_array($code, self::VARIATION_KIND_REQUIRED, true)),
                'tender_cycle_start' => true,
                'tender_cycle_end' => true,
                'previous_request_in_cycle' => true,
                'tender_reference' => $byType('contract_reference'), // Kyle, 2026-12-10: swapped with Is the drug registered?
            ],
            'item_tender' => [
                'item_description' => true,
                'strength' => false,
                'dosage_form' => false,
                'din' => false, // V2-5: optional for every type
                'quantity_requested' => true,
                'unit_of_measure' => true,
                'drug_registered' => false, // Kyle, 2026-12-08: Yes/No; optional
                'clinical_note' => false,
                'purpose_of_request' => false, // Kyle, 2026-11-27
                'purpose_summary' => false,
            ],
            // V2-5: shown only when the answer is Yes; every column of an entered row is required.
            'variation_details' => $rows('variation_rows', self::VARIATION_COLUMNS),
            'awarded_supplier' => $rows('tender_awards', ['supplier_name', 'manufacturer', 'brand', 'country_of_origin', 'country_of_manufacture', 'quantity_awarded', 'unit_cost', 'percentage_awarded']),
            'existing_arrangement' => [
                // The delivery date is required unless the status is Not delivered (false here: conditional).
                // The Other status's description is required for Other only (false here: conditional).
                ...$rows('purchase_orders', ['award_id', 'po_number', 'quantity_ordered', 'ordered_on', 'quantity_delivered', 'delivery_state', 'delivery_status', 'delivery_date', 'delivery_note', 'remarks']),
                // Kyle, 2026-11-27: Approved Tender Excesses, the same rule (shown per showsPreviousOrders).
                ...$rows('previous_orders', ['award_id', 'po_number', 'quantity_ordered', 'ordered_on', 'quantity_delivered', 'delivery_state', 'delivery_status', 'delivery_date', 'delivery_note', 'remarks']),
                'tender_issue_explanation' => false,
                'outstanding_order_note' => false,
            ],
            'previous_purchase' => ['previous_case_id' => false], // Kyle, 2026-12-16: or a PDF (SubmissionReadiness)
            'stock' => [
                'stock_location' => false,
                'average_monthly_consumption' => $byType('stock'),
                'quantity_on_order' => false,
                // Kyle, 2026-11-24: typed; optional until the CMO's office says otherwise.
                // Kyle, 2026-11-30: required on the Tender Variation template.
                'quantity_on_hand' => in_array($code, ProcurementTypeProfile::TEMPLATE_VARIATIONS, true),
                ...$rows('stock_expiries', ['item_name', 'batch_number', 'expiry_date', 'quantity']),
            ],
            'quotation_comparison' => [
                'rfq_audience' => false,
                ...$rows('quotations', ['supplier_name', 'quantity_offered', 'recommended_quantity', 'unit_price', 'vat_rate', 'quantity_available_now', 'lead_time_days', 'brand', 'manufacturer', 'country_of_origin', 'country_of_manufacture', 'remarks']),
                // Kyle, 2026-11-26: the Reason for Justification, asked on the recommended quotation only, and then required.
                'quotations.reason_accepted_excluded' => true,
                // Kyle, 2026-11-24: Quantity to Purchase is no longer on the form.
                // Kyle, 2026-11-23: Tender Excess only; left out of the map where hidden.
                ...array_fill_keys(array_values(array_diff(['tender_price', 'previous_price'], self::hiddenFields($code))), false),
                'price_note' => false,
                'basis_of_recommendation' => false, // Kyle, 2026-11-27
                'rfq_number' => false,
            ],
            // Kyle, 2026-11-30: at least one complete row, and the supplier's reason.
            'variation_requested' => [...$rows('requested_variations', self::VARIATION_COLUMNS), 'variation_reason' => true],
            'variation_assessment' => ['variation_assessment' => true],
            'variation_recommendation' => ['variation_recommendation' => true, 'variation_conditions' => false],
            'approval_sought' => [],
            'additional_notes' => ['additional_notes' => false], // Kyle, 2026-11-30
            'documents' => [],
        ];
        // Kyle, 2026-12-15: the vendor types each quotation's Qty (every type but Tender Excess, whose Qty is copied).
        $map['quotation_comparison']['quotations.quantity_offered'] = ! QuotationQuantity::copies($code);

        // Kyle, 2026-11-30: a hidden field, column or row section is left out of the map (not shown).
        $hidden = self::hiddenFields($code);
        $shown = function (string $key) use ($hidden): bool {
            return ! in_array($key, $hidden, true) && ! in_array(explode('.', $key)[0], $hidden, true);
        };

        return array_map(fn (array $fields) => array_filter($fields, $shown, ARRAY_FILTER_USE_KEY), $map);
    }

    /** True for a type-dependent section of a draft whose type is not one of the five (V2-1c). */
    public static function awaitsType(string $code, string $section): bool
    {
        return self::requires($code) === null && in_array($section, self::TYPE_DEPENDENT, true);
    }

    /**
     * Kyle, 2026-11-30: Subsequently Approved by MoH shows on any type when the
     * previous-request answer is Yes, and only then (no longer always on a
     * Tender Variation). Every other section shows for every type.
     */
    public static function isVisible(string $code, string $section, ?bool $previousRequest = null): bool
    {
        // Kyle, 2026-11-30: a section the code's order leaves out (the template's) is hidden.
        if (! in_array($section, self::orderFor($code), true)) {
            return false;
        }

        if ($section === 'variation_details' && $previousRequest === true) {
            return true;
        }

        if (isset(self::SECTIONS_FOR_TYPES[$section])) {
            return in_array($code, self::SECTIONS_FOR_TYPES[$section], true);
        }

        return true;
    }

    /**
     * Every section a case's record could show, in order: the form's own, plus
     * any its form has since left out. shownOnRecord() then decides each.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function recordSections(string $code): array
    {
        // The template keeps its own order (Kyle, 2026-12-16: also where it leaves out the awards and the orders).
        $order = in_array($code, ProcurementTypeProfile::TEMPLATE_VARIATIONS, true) ? self::TEMPLATE_ORDER : self::ORDER;

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::label($code, $key)], $order);
    }

    /**
     * Whether a case's review, print and letter show a section. A draft follows
     * the form (isVisible). A submitted case also keeps its Subsequently
     * Approved by MoH rows on record whatever the answer: until 2026-11-30 they
     * showed on every Tender Variation, so cases answered No (or never) may have them.
     * Kyle, 2026-12-11: the same for the awards and orders of a Not Awarded case
     * submitted before those two sections left its form (2026-12-16: an Ad Hoc
     * variation too).
     */
    public static function shownOnRecord(string $code, string $section, ?bool $previousRequest, bool $draft, bool $hasRows): bool
    {
        if (! $draft && $hasRows && in_array($section, ['variation_details', 'awarded_supplier', 'existing_arrangement'], true)) {
            return true;
        }

        return self::isVisible($code, $section, $previousRequest);
    }

    /**
     * Kyle, 2026-11-27: the Approved Tender Excesses table (in Existing Approved
     * Arrangement) shows for Tender Excess, and for any type when the
     * previous-request answer is Yes. Hidden rows stay in the draft and are
     * discarded at submit, like a hidden section.
     */
    public static function showsPreviousOrders(string $code, ?bool $previousRequest): bool
    {
        // Kyle, 2026-12-11: never where the form has no orders section (Not Awarded).
        return in_array('existing_arrangement', self::orderFor($code), true)
            && ($previousRequest === true || in_array($code, self::PREVIOUS_ORDERS_FOR_TYPES, true));
    }

    /**
     * Hidden sections whose saved data SubmitCase discards at submit. Data in a
     * hidden section stays in the draft until then (the answer may change back).
     *
     * @return list<string>
     */
    public static function discardedAtSubmit(string $code, ?bool $previousRequest = null): array
    {
        return [
            ...array_values(array_filter(self::DISCARDABLE, fn (string $s) => ! self::isVisible($code, $s, $previousRequest))),
            ...(self::showsPreviousOrders($code, $previousRequest) ? [] : [self::PREVIOUS_ORDERS]),
        ];
    }

    /**
     * Kyle, 2026-11-23: the request fields $code does not show (FIELDS_FOR_TYPES).
     * Never required; SubmitCase clears them at submit.
     *
     * @return list<string>
     */
    public static function hiddenFields(string $code): array
    {
        return [
            ...array_keys(array_filter(self::FIELDS_FOR_TYPES, fn (array $types) => ! in_array($code, $types, true))),
            ...match (true) {
                in_array($code, ProcurementTypeProfile::AD_HOC_PRICE_FORMS, true) => self::NO_AWARDS_HIDDEN,
                in_array($code, ProcurementTypeProfile::AD_HOC_OTHER_FORMS, true) => self::TEMPLATE_HIDDEN,
                default => self::HIDDEN_FOR[$code] ?? [],
            },
        ];
    }

    /** A section with nothing in it that blocks submission for this type. */
    private static function isOptional(string $code, string $section, bool $documentsRequired): bool
    {
        $requires = self::requires($code);

        return match ($section) {
            'request_type', 'item_tender' => false,
            'variation_details' => false, // V2-5: shown only when the answer is Yes, and then required
            'awarded_supplier' => ! ($requires['awarded_supplier'] ?? false),
            'existing_arrangement' => true, // orders are always optional
            'previous_purchase' => false, // Kyle, 2026-12-16: a link or a PDF
            'stock' => ! ($requires['stock'] ?? false),
            'quotation_comparison' => ! ($requires['quotations'] ?? false),
            // Kyle, 2026-11-30: the template's sections; Approval Sought is read-only.
            'variation_requested', 'variation_assessment', 'variation_recommendation' => false,
            'approval_sought' => true,
            'additional_notes' => true, // Kyle, 2026-11-30: never required
            'documents' => ! $documentsRequired, // per type (procurement_type_documents); shown either way
        };
    }

    /** Whether the type requires at least one file (procurement_type_documents.is_required). */
    public static function documentsRequired(?int $procurementTypeId): bool
    {
        return $procurementTypeId !== null && ProcurementTypeDocument::where('procurement_type_id', $procurementTypeId)
            ->where('is_required', true)->exists();
    }

    /**
     * The one section-state rule. A section waiting for the type is blocked; one
     * with issues is incomplete. An optional section (nothing in it is required
     * for this type) reports "optional" while it holds no data, and complete
     * only once it holds valid data. A section with required content is
     * complete when that content is satisfied (no issues).
     */
    public static function state(?string $note, bool $hasIssues, bool $optional, bool $hasData): string
    {
        return match (true) {
            $note !== null => self::BLOCKED,
            $hasIssues => self::INCOMPLETE,
            $optional && ! $hasData => self::OPTIONAL,
            default => self::COMPLETE,
        };
    }

    /**
     * Whether the section holds anything the vendor entered, grouped as the
     * form shows it (the tender issues text under Orders Placed with Awarded Suppliers, the
     * quantity on order under Stock). Documents count current, clean files of
     * the type's purposes. Reads the case's relations (loaded or lazily).
     */
    public static function hasData(ProcurementCase $case, string $section): bool
    {
        $r = $case->requisition;
        $filled = fn (array $fields): bool => $r !== null
            && collect($fields)->contains(fn (string $field) => ! self::blank($r->{$field}));

        return match ($section) {
            'request_type' => isset(self::REQUIRES[(string) $case->procurementType?->code])
                || $case->previous_request_in_cycle !== null || $filled(['tender_cycle_start', 'tender_cycle_end', 'tender_reference']),
            'item_tender' => $filled([
                'item_description', 'strength', 'dosage_form', 'din', 'quantity_requested', 'unit_of_measure',
                'clinical_note', 'drug_registered', 'purpose_of_request', 'purpose_summary',
            ]),
            'variation_details' => $case->variationRows->isNotEmpty(),
            'variation_requested' => $case->requestedVariations->isNotEmpty() || $filled(['variation_reason']),
            'variation_assessment' => $filled(['variation_assessment']),
            // Read-only: complete once a requested variation feeds it.
            'approval_sought' => $case->requestedVariations->isNotEmpty(),
            'variation_recommendation' => $filled(['variation_recommendation', 'variation_conditions']),
            'awarded_supplier' => $case->tenderAwards->isNotEmpty(),
            'existing_arrangement' => $case->purchaseOrders->isNotEmpty() || $case->previousOrders->isNotEmpty()
                || $filled(['tender_issue_explanation', 'outstanding_order_note']),
            // Not no_stock_on_hand: the server sets it from the batch total (an empty draft has it).
            'previous_purchase' => $filled(['previous_case_id']) || self::previousUploads((string) $case->getKey())->contains(ScanStatus::CLEAN),
            'stock' => $case->stockExpiries->isNotEmpty()
                || $filled(['stock_location', 'average_monthly_consumption', 'quantity_on_hand', 'quantity_on_order']),
            'quotation_comparison' => $case->quotations->isNotEmpty() || $filled([
                'rfq_audience', 'tender_price', 'previous_price', 'quoted_price_acceptable', 'price_note',
                'basis_of_recommendation', 'rfq_number',
            ]),
            'additional_notes' => $filled(['additional_notes']),
            'documents' => Document::withoutGlobalScopes()->current()
                ->where('case_id', $case->getKey())
                ->where('scan_status', ScanStatus::CLEAN)
                // Kyle, 2026-12-16: the previous application belongs to its own section.
                ->where('purpose', '!=', DocumentPurpose::previous_application->value)
                ->whereIn('purpose', ProcurementTypeDocument::where('procurement_type_id', $case->procurement_type_id)->select('purpose'))
                ->exists(),
            default => false,
        };
    }

    /**
     * Kyle, 2026-12-16: the scan states of the previous applications uploaded on a case (current files).
     *
     * @return Collection<int, ScanStatus>
     */
    public static function previousUploads(string $caseId): Collection
    {
        return Document::withoutGlobalScopes()->current()
            ->where('case_id', $caseId)
            ->where('purpose', DocumentPurpose::previous_application->value)
            ->get()->map(fn (Document $d) => $d->scan_status)->toBase();
    }

    /**
     * Kyle, 2026-12-16: Previous Ad Hoc Purchase needs a linked application or at least one uploaded PDF that
     * passed the virus check. The message, or null when it is satisfied (or not on this form).
     *
     * @param  Collection<int, ScanStatus>  $uploads
     */
    public static function previousPurchaseProblem(string $code, CaseRequisition $r, Collection $uploads): ?string
    {
        if (! self::isVisible($code, 'previous_purchase') || ! self::blank($r->previous_case_id) || $uploads->contains(ScanStatus::CLEAN)) {
            return null;
        }

        return $uploads->contains(ScanStatus::PENDING) ? self::PREVIOUS_PURCHASE_SCANNING : self::PREVIOUS_PURCHASE_NEEDED;
    }

    /** The section a readiness key belongs to; null when it maps to none. */
    public static function sectionOf(string $key): ?string
    {
        $parts = explode('.', $key);
        $field = $parts[0] === 'requisition' ? ($parts[1] ?? '') : $parts[0];

        foreach (self::SECTION_FIELDS as $section => $fields) {
            if (in_array($field, $fields, true)) {
                return $section;
            }
        }

        return null;
    }

    /**
     * Content errors for a draft of $code (documents are checked by
     * SubmissionReadiness from the type's document configuration).
     *
     * @param  array{quotations: Collection<int, CaseQuotation>, tender_awards: Collection<int, Model>, purchase_orders: Collection<int, Model>, stock_expiries: Collection<int, Model>, variation_rows: Collection<int, Model>, requested_variations?: Collection<int, Model>}  $rows
     * @return list<array{key: string, message: string}>
     */
    public function errors(string $code, CaseRequisition $r, array $rows, ?bool $previousRequest = null): array
    {
        $errors = [];
        $add = function (string $key, string $message) use (&$errors) {
            $errors[] = ['key' => $key, 'message' => $message];
        };

        // A draft whose type is not one of the five (NOT_SELECTED, or the old AD_HOC) must choose one
        // first: the items every type needs, plus this one error. Per-type rules apply once chosen.
        $requires = self::requires($code);
        if ($requires === null) {
            $add('request_type', self::REQUEST_TYPE_NEEDED);
            $requires = ['contract_reference' => false, 'awarded_supplier' => false, 'stock' => false, 'quotations' => false];
        }

        if (ProcurementTypeProfile::mixesAdHocChoices($code)) {
            $add('request_type', self::AD_HOC_ONE_CHOICE);
        }

        $this->requestType($r, $previousRequest, $add);
        if (in_array($code, self::VARIATION_KIND_REQUIRED, true) && $r->variation_kind === null) {
            $add('requisition.variation_kind', self::VARIATION_KIND_NEEDED);
        }
        if ($requires['contract_reference'] && self::blank($r->tender_reference)) {
            $add('requisition.tender_reference', 'Enter the contract reference.');
        }
        $hidden = self::hiddenFields($code);
        $this->itemAndTender($r, ! in_array('quantity_requested', $hidden, true), $add);

        // Tender Variation (Kyle, 2026-11-27: whatever the answer): at least one row, and every
        // saved row complete; hidden and ignored for the other types (and discarded at submit).
        if (self::isVisible($code, 'variation_details', $previousRequest)) {
            if ($rows['variation_rows']->isEmpty()) {
                $add('variation_rows', self::VARIATION_ROW_NEEDED);
            }
            self::checkRows('variation_rows', $rows['variation_rows'], $add);
            self::variations('variation_rows', $rows['variation_rows'], $add);
        }

        // Kyle, 2026-11-30: Details of Variation Requested (Change of Manufacturer only).
        if (self::isVisible($code, 'variation_requested', $previousRequest)) {
            $requested = $rows['requested_variations'] ?? collect();
            if ($requested->isEmpty()) {
                $add('requested_variations', self::REQUESTED_VARIATION_NEEDED);
            }
            self::checkRows('requested_variations', $requested, $add);
            // Kyle, 2026-12-01: an approved change counts only while Subsequently Approved by MoH shows.
            $approved = self::isVisible($code, 'variation_details', $previousRequest) ? $rows['variation_rows'] : collect();
            self::variations('requested_variations', $requested, $add,
                self::isVisible($code, 'awarded_supplier', $previousRequest) ? $rows['tender_awards'] : null, $approved);
            // Kyle, 2026-11-30: a Change of Price row is a price change; a Change of Manufacturer row is not.
            $priceForm = $code === ProcurementTypeProfile::TENDER_VARIATION_PRICE;
            foreach ($requested as $i => $v) {
                $type = VariationChange::tryFrom((string) $v->variation_type);
                // Kyle, 2026-12-16: Other is back on the manufacturer/origin form (its description is checked above).
                if ($type !== null && $type->isPrice() !== $priceForm) {
                    $add("requested_variations.{$i}.variation_type", RequisitionMessages::rowLabel('requested_variations', (int) $i).': '
                        .strtr(self::TYPE_NOT_FOR_KIND, [':kind' => $priceForm ? 'price' : 'manufacturer, country of origin, country of manufacture, brand or other']));
                }
            }
            if (self::blank($r->variation_reason)) {
                $add('requisition.variation_reason', self::VARIATION_REASON_NEEDED);
            }
        }
        if (self::isVisible($code, 'variation_assessment', $previousRequest) && self::blank($r->variation_assessment)) {
            $add('requisition.variation_assessment', self::VARIATION_ASSESSMENT_NEEDED);
        }
        if (self::isVisible($code, 'variation_recommendation', $previousRequest) && self::blank($r->variation_recommendation)) {
            $add('requisition.variation_recommendation', self::VARIATION_RECOMMENDATION_NEEDED);
        }

        // Awarded supplier: at least one complete row when required; every saved row complete.
        // Kyle, 2026-12-11: hidden on Not Awarded, so not checked there.
        if (self::isVisible($code, 'awarded_supplier', $previousRequest)) {
            if ($requires['awarded_supplier'] && $rows['tender_awards']->isEmpty()) {
                $add('tender_awards', self::AWARD_ROW_NEEDED);
            }
            self::checkRows('tender_awards', $rows['tender_awards'], $add);
            if (! in_array('quantity_requested', $hidden, true)) {
                $this->awardQuantities($r, $rows['tender_awards'], $add);
            }
        }

        // Orders Placed with Awarded Suppliers (Tender Variation only, 2026-11-24): orders are optional; an order
        // that exists must be complete and consistent. Hidden for other types: not checked.
        if (self::isVisible($code, 'existing_arrangement', $previousRequest)) {
            $today = now(self::LOCAL_TIMEZONE)->toDateString();
            self::checkRows('purchase_orders', $rows['purchase_orders'], $add);
            // Kyle, 2026-12-08: a P.O # is used once on the application (both order tables together).
            $poNumbers = [];
            $this->orders('purchase_orders', $rows['purchase_orders'], $today, $add, $poNumbers);

            // Kyle, 2026-11-27: Approved Tender Excesses, optional and checked the same way while shown.
            if (self::showsPreviousOrders($code, $previousRequest)) {
                self::checkRows('previous_orders', $rows['previous_orders'] ?? collect(), $add);
                $this->orders('previous_orders', $rows['previous_orders'] ?? collect(), $today, $add, $poNumbers);
            }
        }

        $this->stock($r, in_array('stock_expiries', $hidden, true) ? collect() : $rows['stock_expiries'], $requires['stock'], self::requiredFields($code)['stock']['quantity_on_hand'] ?? false, $add);
        if (self::isVisible($code, 'quotation_comparison', $previousRequest)) {
            $this->quotations($r, $rows['quotations'], $requires['quotations'], QuotationQuantity::copies($code), $add);
        }

        return $errors;
    }

    /** V2-5: the tender cycle and the previous-request answer, required for every type. */
    private function requestType(CaseRequisition $r, ?bool $previousRequest, callable $add): void
    {
        // Kyle, 2026-11-24: the start is today at the latest. Kyle, 2026-12-16: the end has no limit.
        $today = CarbonImmutable::now('America/Port_of_Spain')->toDateString();

        if ($r->tender_cycle_start === null) {
            $add('requisition.tender_cycle_start', 'Enter the start of the tender cycle.');
        } elseif ($r->tender_cycle_start->toDateString() > $today) {
            $add('requisition.tender_cycle_start', self::CYCLE_START_AFTER_TODAY);
        }

        if ($r->tender_cycle_end === null) {
            $add('requisition.tender_cycle_end', 'Enter the end of the tender cycle.');
        } elseif ($r->tender_cycle_start !== null && $r->tender_cycle_end->lt($r->tender_cycle_start)) {
            $add('requisition.tender_cycle_end', self::CYCLE_END_BEFORE_START);
        }

        if ($previousRequest === null) {
            $add('previous_request_in_cycle', self::PREVIOUS_REQUEST_NEEDED);
        }
    }

    /** Required for every type. */
    private function itemAndTender(CaseRequisition $r, bool $quantityShown, callable $add): void
    {
        if (self::blank($r->item_description)) {
            $add('requisition.item_description', 'Describe the item.');
        }

        // V2-5: the DIN is optional (its format is checked at save, RequisitionRules).

        if ($quantityShown && ($r->quantity_requested === null || Decimal::compare($r->quantity_requested, '0') <= 0)) {
            $add('requisition.quantity_requested', 'Enter a quantity requested greater than zero.');
        }

        if (self::blank($r->unit_of_measure)) {
            $add('requisition.unit_of_measure', 'Enter the unit of measure.');
        }
    }

    /** A P.O # for comparison: no spaces, upper case. Kyle, 2026-12-08. */
    public static function poKey(string $number): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $number));
    }

    /**
     * Kyle, 2026-11-23: each saved order row. The date ordered and the delivery
     * date are not after today (Port of Spain); the delivery date is required
     * unless the status is Not delivered, and not before the date ordered; the
     * quantity delivered (blank = 0) is not above the quantity ordered and agrees
     * with the status. Missing values are left to checkRows.
     *
     * @param  array<string, true>  $poNumbers  The P.O #s seen so far on this application (normalised).
     */
    private function orders(string $section, Collection $orders, string $today, callable $add, array &$poNumbers): void
    {
        foreach ($orders as $i => $po) {
            $row = $section.'.'.$i;
            $label = RequisitionMessages::rowLabel($section, (int) $i).': ';

            // Kyle, 2026-12-08: P.O #s are unique (spaces and letter case ignored).
            $poKey = self::poKey((string) $po->po_number);
            if ($poKey !== '') {
                if (isset($poNumbers[$poKey])) {
                    $add("{$row}.po_number", $label.self::PO_NUMBER_REPEATED);
                }
                $poNumbers[$poKey] = true;
            }
            $ordered = $po->ordered_on?->toDateString();
            $state = $po->delivery_state;

            if ($ordered !== null && $ordered > $today) {
                $add("{$row}.ordered_on", $label.self::ORDERED_IN_FUTURE);
            }

            // Kyle, 2026-12-09: Qty Ordered and Qty Delivered are free text, so neither is checked against
            // the other, nor the Delivery Status against them.

            // Kyle, 2026-11-25: Other needs its description, and no delivery date (it may not have been delivered).
            if ($state === DeliveryState::OTHER && trim((string) $po->delivery_status) === '') {
                $add("{$row}.delivery_status", $label.RequisitionMessages::columnLabel($section, 'delivery_status').' is required.');
            }

            if ($state !== null && ! in_array($state, [DeliveryState::NOT_DELIVERED, DeliveryState::OTHER], true) && $po->delivery_date === null) {
                $add("{$row}.delivery_date", $label.RequisitionMessages::columnLabel($section, 'delivery_date').' is required.');
            }

            $date = $po->delivery_date?->toDateString();
            if ($date !== null && $date > $today) {
                $add("{$row}.delivery_date", $label.self::DELIVERY_IN_FUTURE);
            } elseif ($date !== null && $ordered !== null && $date < $ordered) {
                $add("{$row}.delivery_date", $label.self::DELIVERY_BEFORE_ORDERED);
            }

        }
    }

    /**
     * Kyle, 2026-11-23: required, the average monthly consumption (0 allowed).
     * Kyle, 2026-11-24: the quantity on hand is one typed quantity (optional for
     * now; 0 means no stock on hand, set by the server, see StockOnHand) and a
     * batch is its expiry date, required on every batch entered (checkRows).
     * Stock expiring before it is used stays a warning (ExpiryRisk), never an error.
     */
    private function stock(CaseRequisition $r, Collection $batches, bool $required, bool $onHandRequired, callable $add): void
    {
        // Kyle, 2026-11-30: the Tender Variation template asks for the quantity on hand too.
        if ($onHandRequired && $r->quantity_on_hand === null) {
            $add('requisition.quantity_on_hand', 'Enter the quantity on hand (0 if none).');
        }

        if ($required && $r->average_monthly_consumption === null) {
            $add('requisition.average_monthly_consumption', 'Enter the average monthly consumption (0 if none).');
        }

        self::checkRows('stock_expiries', $batches, $add);
    }

    /**
     * Required: at least one complete row, at least one recommended, the quantity
     * to purchase, and the Reason for Justification on each recommended row
     * (Kyle, 2026-11-26: no Considered tick any more; every quotation is
     * considered). When optional, the rows that are entered must still be
     * complete.
     */
    private function quotations(CaseRequisition $r, Collection $quotations, bool $required, bool $quantityCopied, callable $add): void
    {
        if ($required && $quotations->isEmpty()) {
            $add('quotations', self::QUOTATION_NEEDED);
        }
        self::checkRows('quotations', $quotations, $add);

        $recommended = $quotations->filter(fn (CaseQuotation $q) => $q->is_recommended)->count();
        // Kyle, 2026-12-15: any number of quotations may be recommended.
        if ($required && $recommended === 0) {
            $add('quotations.recommended', self::RECOMMEND_ONE);
        }

        // Kyle, 2026-12-03: each quotation row's Qty must be the Qty Requested (it replaces
        // the 2026-11-23 "not above" rule). QuotationQuantity copies it on every save and at
        // submit, so this only catches a row saved before that. Award rows keep their
        // "not above" limit (awardQuantities). Kyle, 2026-12-10: a form without a Qty Requested
        // (the Tender Variation template) has the Qty typed on each quotation instead.
        // Kyle, 2026-12-15: only a Tender Excess copies it now; every other type types it, and then it is required.
        if (! $quantityCopied) {
            foreach ($quotations as $i => $q) {
                if ($q->quantity_offered === null) {
                    $add("quotations.{$i}.quantity_offered", RequisitionMessages::rowLabel('quotations', (int) $i).': '.RequisitionMessages::columnLabel('quotations', 'quantity_offered').' is required.');
                }
            }
        }
        $requested = $quantityCopied ? $r->quantity_requested : null;
        if ($requested !== null && Decimal::compare($requested, '0') > 0) {
            $n = Display::quantity($requested);
            foreach ($quotations as $i => $q) {
                if ($q->quantity_offered === null || Decimal::compare($q->quantity_offered, $requested) !== 0) {
                    $add("quotations.{$i}.quantity_offered", RequisitionMessages::rowLabel('quotations', (int) $i).': '.strtr(self::QUOTE_QUANTITY_NOT_REQUESTED, [':n' => $n]));
                }
            }
        }

        foreach ($quotations as $i => $q) {
            if ($q->is_recommended && self::blank($q->reason_accepted_excluded)) {
                $add("quotations.{$i}.reason_accepted_excluded", RequisitionMessages::rowLabel('quotations', (int) $i).': '.RequisitionMessages::columnLabel('quotations', 'reason_accepted_excluded').' is required.');
            }
            if ($q->is_recommended && $q->recommended_quantity !== null && $q->quantity_offered !== null
                && Decimal::compare($q->recommended_quantity, $q->quantity_offered) > 0) {
                $add("quotations.{$i}.recommended_quantity", RequisitionMessages::rowLabel('quotations', (int) $i).': '.strtr(self::RECOMMENDED_OVER_BID, [':n' => Display::quantity($q->quantity_offered)]));
            }
        }
    }

    /**
     * Kyle, 2026-11-24: no supplier's quantity awarded may be above the quantity
     * requested (each row on its own; replaces the 2026-11-23 rule that award
     * quantities may exceed it). Checked once the quantity requested is above 0.
     */
    private function awardQuantities(CaseRequisition $r, Collection $awards, callable $add): void
    {
        $requested = $r->quantity_requested;
        if ($requested === null || Decimal::compare($requested, '0') <= 0) {
            return;
        }

        $n = Display::quantity($requested);
        foreach ($awards as $i => $a) {
            if ($a->quantity_awarded !== null && Decimal::compare($a->quantity_awarded, $requested) > 0) {
                $add("tender_awards.{$i}.quantity_awarded", RequisitionMessages::rowLabel('tender_awards', (int) $i).': '.strtr(self::QUANTITY_OVER_REQUESTED, [':n' => $n]));
            }
        }
    }

    /** One error per missing field of each saved row: "Supplier Row 2: Unit Cost is required." */
    /**
     * Kyle, 2026-11-30: a variation row's own rules beyond the required columns:
     * Other needs its description, and the correspondence date is not in the future.
     */
    /**
     * @param  Collection<int, Model>|null  $awards  Requested variations only: their Existing Detail is the award's.
     */
    private static function variations(string $section, Collection $rows, callable $add, ?Collection $awards = null, ?Collection $approved = null): void
    {
        $today = now(self::LOCAL_TIMEZONE)->toDateString();
        foreach ($rows as $i => $v) {
            $label = RequisitionMessages::rowLabel($section, (int) $i).': ';
            $latest = $approved === null ? null : self::approvedDetail($v->variation_type, $v->supplier_name, $approved);
            $current = $latest ?? ($awards === null ? null : self::awardDetail($v->variation_type, $v->supplier_name, $awards));
            if ($current !== null && ! self::blank($v->existing_detail) && ! self::sameDetail((string) $v->existing_detail, $current)) {
                $message = $latest !== null ? self::EXISTING_NOT_APPROVED : self::EXISTING_NOT_AWARD;
                $add("{$section}.{$i}.existing_detail", $label.strtr($message, [':value' => $current]));
            }
            $column = self::AWARD_COLUMN_FOR_TYPE[(string) $v->variation_type] ?? null;
            if ($awards !== null && $current === null && $column !== null && $column !== 'unit_cost' && ! self::blank($v->existing_detail)) {
                $add("{$section}.{$i}.existing_detail", $label.strtr(self::EXISTING_FROM_AWARD, [':column' => RequisitionMessages::columnLabel('tender_awards', $column)]));
            }
            if ($v->variation_type === VariationChange::OTHER->value && self::blank($v->variation_type_other)) {
                $add("{$section}.{$i}.variation_type_other", $label.RequisitionMessages::columnLabel($section, 'variation_type_other').' is required.');
            }
            if ($v->correspondence_date !== null && $v->correspondence_date->toDateString() > $today) {
                $add("{$section}.{$i}.correspondence_date", $label.self::CORRESPONDENCE_IN_FUTURE);
            }
        }
    }

    /**
     * Kyle, 2026-11-30: what the award says now for a variation type (Manufacturer,
     * Country of Origin, Brand): the award row of the same supplier, else the only
     * award row. Null for another type, no matching award, or a blank value.
     * The form works out the same (variation-section.tsx, awardDetail).
     *
     * @param  Collection<int, Model>  $awards
     */
    public static function awardDetail(?string $type, ?string $supplier, Collection $awards): ?string
    {
        $column = self::AWARD_COLUMN_FOR_TYPE[(string) $type] ?? null;
        if ($column === null) {
            return null;
        }

        $named = $awards->filter(fn (Model $a) => ! self::blank($a->supplier_name))->values();
        $key = mb_strtolower(trim((string) $supplier));
        $award = $named->first(fn (Model $a) => mb_strtolower(trim((string) $a->supplier_name)) === $key)
            ?? ($named->count() === 1 ? $named->first() : null);
        $value = trim((string) $award?->{$column});
        if ($value === '') {
            return null;
        }

        return $column === 'unit_cost' ? Display::money($value) : $value;
    }

    /**
     * Kyle, 2026-12-01: the result of the latest approved change (Subsequently
     * Approved by MoH) of the same supplier and the same kind (Manufacturer,
     * Country of Origin, Brand, or Price: an increase and a decrease are one
     * kind). Latest is by Effective Date (a row with none counts as earliest);
     * on a tie the lower row in the table is later. Null when there is none: then the
     * award is what is true now. The form works out the same
     * (variation-section.tsx, approvedDetail).
     *
     * @param  Collection<int, Model>  $approved
     */
    public static function approvedDetail(?string $type, ?string $supplier, Collection $approved): ?string
    {
        $column = self::AWARD_COLUMN_FOR_TYPE[(string) $type] ?? null;
        if ($column === null) {
            return null;
        }

        $key = mb_strtolower(trim((string) $supplier));
        $latest = $approved->values()
            ->filter(fn (Model $a) => (self::AWARD_COLUMN_FOR_TYPE[(string) $a->variation_type] ?? null) === $column
                && $key !== '' && mb_strtolower(trim((string) $a->supplier_name)) === $key
                && ! self::blank($a->proposed_detail))
            ->map(fn (Model $a, int $i) => ['row' => $a, 'date' => $a->effective_date?->toDateString() ?? '', 'i' => $i])
            ->sort(fn (array $x, array $y) => [$x['date'], $x['i']] <=> [$y['date'], $y['i']])
            ->last();
        if ($latest === null) {
            return null;
        }
        $value = trim((string) $latest['row']->proposed_detail);

        $amount = (string) preg_replace('/[$,\s]/', '', $value);

        return $column === 'unit_cost' && is_numeric($amount) ? Display::money($amount) : $value;
    }

    /** Same text ignoring case and spaces; prices compare as amounts ("$80" = "$80.00"). */
    private static function sameDetail(string $typed, string $award): bool
    {
        $amount = fn (string $s) => preg_replace('/[$,\s]/', '', $s);
        if (is_numeric($amount($typed)) && is_numeric($amount($award))) {
            return bccomp((string) $amount($typed), (string) $amount($award), 4) === 0;
        }

        return mb_strtolower(trim($typed)) === mb_strtolower(trim($award));
    }

    private static function checkRows(string $section, Collection $rows, callable $add): void
    {
        $fields = self::ROW_FIELDS[$section][1];

        foreach ($rows as $i => $row) {
            foreach (array_keys($fields) as $field) {
                if (self::blank($row->{$field})) {
                    // FORM-SAVE-1 (A5c): the row and column as the table shows them ("Supplier Row 1: Supplier is required.").
                    $add("{$section}.{$i}.{$field}", RequisitionMessages::rowLabel($section, (int) $i).': '.RequisitionMessages::columnLabel($section, $field).' is required.');
                }
            }
        }
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
