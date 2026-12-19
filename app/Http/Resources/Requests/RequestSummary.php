<?php

namespace App\Http\Resources\Requests;

use App\Enums\DeliveryState;
use App\Enums\DocumentPurpose;
use App\Enums\DocumentVisibility;
use App\Enums\RfqAudience;
use App\Enums\ScanStatus;
use App\Models\CasePurchaseOrder;
use App\Models\CaseQuotation;
use App\Models\CaseStockExpiry;
use App\Models\CaseTenderAward;
use App\Models\CaseVariationRow;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Models\User;
use App\Submissions\ExpiryRisk;
use App\Submissions\PreviousPurchase;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequestSections;
use App\Support\CostImpact;
use App\Support\Decimal;
use App\Support\Display;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Slice V2-3: the ONE read-only summary of a request-form case, used by the
 * Review step, the vendor's request page and the staff case page.
 *
 * The visible sections of the case's type, in the form's order, numbering and
 * labels (RequestSections::visible). Each section is a list of blocks:
 *
 * - fields:  [{label, value}]  label/value pairs
 * - table:   {caption, columns: [{key, label}], rows: [{label, cells: {key: value}}], empty}
 *            rows carry a row label ("Supplier row 1"); empty is "None entered" when there are no rows
 * - warning: {title, lines}  the expiry warning (ExpiryRisk), advisory
 *
 * Every value is display text, computed and formatted here (Display,
 * ExpiryRisk, the ProcurementCase figures). Awards and orders always show
 * when they have rows; the tender outcome is not read. Documents keep the
 * existing visibility: the viewer's document "view" gate, and for staff only
 * CLEAN files (as StaffCaseDetail). Null for a case not on the request form
 * (the old Pharm and Non-Pharm types).
 *
 * NEXT part 5: documents are shown once per page. Only the Review step lists
 * them in the summary; the vendor request page and the staff case page have
 * their own document lists with actions, so they pass withDocuments: false.
 */
final class RequestSummary
{
    public const NONE = 'None entered';

    /** V2-5: the summary label of the previous-request question. */
    public const PREVIOUS_REQUEST_LABEL = 'Previous Request in This Tender Cycle';

    private const TIMEZONE = 'America/Port_of_Spain';

    /** @return array{type_label: string, sections: list<array{key: string, number: int, label: string, blocks: list<array<string, mixed>>}>}|null */
    public static function for(ProcurementCase $case, User $viewer, bool $forStaff = false, bool $withDocuments = true, bool $forPrint = false): ?array
    {
        $case->loadMissing(['procurementType', 'requisition', 'variationRows', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries', 'requestedVariations']);
        $code = (string) $case->procurementType?->code;

        if (! ProcurementTypeProfile::for($code)->isAdHocForm()) {
            return null;
        }

        $sections = [];
        // Kyle, 2026-11-30: the form code (a Change of Manufacturer Tender Variation has its own layout).
        // Every section a Yes would show, kept where the case shows it on record (a submitted
        // case keeps its Subsequently Approved rows whatever the answer: shownOnRecord).
        $form = RequestSections::caseFormCode($case);
        // A RETRACTED review summary behaves like a draft's (isVendorEditable).
        $draft = $case->status->isVendorEditable();
        $shown = array_values(array_filter(
            RequestSections::recordSections($form),
            fn (array $s) => RequestSections::shownOnRecord($form, $s['key'], $case->previous_request_in_cycle, $draft, self::hasRows($case, $s['key'])),
        ));
        foreach ($shown as $i => $section) {
            // The number is the section's place among ALL visible sections, so leaving
            // Documents out never renumbers the others.
            if (! $withDocuments && $section['key'] === 'documents') {
                continue;
            }
            $sections[] = [
                'key' => $section['key'],
                'number' => $i + 1,
                'label' => $section['label'],
                // Kyle, 2026-12-08 ("Calm" spec): the short line beside the heading on the case page.
                'blocks' => match ($section['key']) {
                    'request_type' => self::requestType($case),
                    'item_tender' => self::itemTender($case),
                    'variation_details' => self::variation($case),
                    'awarded_supplier' => self::awards($case),
                    'existing_arrangement' => self::orders($case),
                    'previous_purchase' => self::previousPurchase($case, $viewer, $forStaff, $forPrint), // Kyle, 2026-12-16
                    'stock' => self::stock($case),
                    'quotation_comparison' => self::quotations($case),
                    // Kyle, 2026-11-30: the Tender Variation template's sections.
                    'variation_requested' => [
                        self::variationTable('Details of Variation Requested', 'Requested Variation Row', $case->requestedVariations),
                        ...self::costImpact($case),
                        self::fields(['Reason Provided by Supplier' => Display::text($case->requisition?->variation_reason)]),
                    ],
                    'variation_assessment' => [self::fields([
                        'Assessment of the Proposed Variation' => Display::text($case->requisition?->variation_assessment),
                    ])],
                    'variation_recommendation' => [self::fields([
                        "NIPDEC's Recommendation" => Display::text($case->requisition?->variation_recommendation),
                        'Proposed Conditions / Controls' => Display::text($case->requisition?->variation_conditions),
                    ])],
                    'approval_sought' => [self::approvalSought($case)],
                    'additional_notes' => [self::fields(['Additional Notes' => Display::text($case->requisition?->additional_notes)])],
                    'documents' => self::documents($case, $viewer, $forStaff, $forPrint),
                },
            ];
        }

        return ['type_label' => (string) $case->procurementType?->name, 'sections' => $sections];
    }

    /** Whether a section that can leave a form still holds saved rows (RequestSections::shownOnRecord). */
    private static function hasRows(ProcurementCase $case, string $section): bool
    {
        return match ($section) {
            'variation_details' => $case->variationRows->isNotEmpty(),
            'awarded_supplier' => $case->tenderAwards->isNotEmpty(),
            'existing_arrangement' => $case->purchaseOrders->isNotEmpty() || $case->previousOrders->isNotEmpty(),
            default => false,
        };
    }

    /** V2-5: the type, the tender cycle and the previous-request answer (Yes, No, or a dash). */
    private static function requestType(ProcurementCase $case): array
    {
        $r = $case->requisition;

        return [self::fields([
            'Request Type' => (string) $case->procurementType?->name,
            // Kyle, 2026-11-29: what a Tender Variation changes (only where the type shows it).
            // Kyle, 2026-12-16: kept on a submitted Not Awarded case that recorded one before the two became one choice.
            ...(in_array('variation_kind', self::hidden($case), true) && ($case->status->isVendorEditable() || $r?->variation_kind === null)
                ? [] : ['Variation Requested' => self::enumLabel($r?->variation_kind)]),
            'Tender Cycle Start' => self::date($r?->tender_cycle_start),
            'Tender Cycle End' => self::date($r?->tender_cycle_end),
            self::PREVIOUS_REQUEST_LABEL => Display::yesNo($case->previous_request_in_cycle),
            // Kyle, 2026-12-10: swapped with Is the Drug Registered? (now in Item Details).
            'Contract Reference' => Display::text($r?->tender_reference),
        ])];
    }

    /**
     * Kyle, 2026-11-30: the request fields, row columns and row sections the
     * case's form does not show (RequestSections::hiddenFields).
     *
     * @return list<string>
     */
    private static function hidden(ProcurementCase $case): array
    {
        return RequestSections::hiddenFields(RequestSections::caseFormCode($case));
    }

    private static function itemTender(ProcurementCase $case): array
    {
        $r = $case->requisition;
        $unit = self::unit($case);
        $hidden = self::hidden($case);

        // field => [label, value]; Kyle, 2026-11-30: a field the form hides is left out.
        $fields = [
            'din' => ['DIN', Display::text($r?->din)],
            'item_description' => ['Item Description', Display::text($r?->item_description)],
            'strength' => ['Strength', Display::text($r?->strength)],
            'dosage_form' => ['Dosage Form', Display::text($r?->dosage_form)],
            // Kyle, 2026-12-15: as typed when it has words ("500 Boxes of 10"), else the number with its unit.
            'quantity_requested' => ['Qty Requested', $r?->quantityRequestedWording() ?? self::withUnit(Display::quantity($r?->quantity_requested), $unit)],
            'unit_of_measure' => ['Unit of Measure', Display::text($r?->unit_of_measure)],
            'drug_registered' => ['Is the Drug Registered?', Display::yesNo($r?->drug_registered)],
            'clinical_note' => ['Clinical Importance (Purpose of Drugs)', Display::text($r?->clinical_note)],
            // Kyle, 2026-11-27: printed by the request letter.
            'purpose_of_request' => ['Purpose of Request', Display::text($r?->purpose_of_request)],
            'purpose_summary' => ['Purpose Summary', Display::text($r?->purpose_summary)],
        ];
        $shown = array_diff_key($fields, array_flip($hidden));

        return [self::fields(array_column($shown, 1, 0))];
    }

    /**
     * V2-5: Subsequently Approved by MoH as a table ("Variation Row N"; an
     * empty value is a dash; no rows is "None entered"). Only reached when the
     * section is visible (the answer is Yes): hidden rows are never shown.
     */
    private static function variation(ProcurementCase $case): array
    {
        return [self::variationTable('Subsequently Approved by MoH', 'Variation Row', $case->variationRows)];
    }

    /**
     * Kyle, 2026-12-10: the Cost Impact Summary of a Change of Price, one table per
     * price change; what could not be read instead when there are no figures.
     *
     * @return list<array<string, mixed>>
     */
    private static function costImpact(ProcurementCase $case): array
    {
        $impacts = CostImpact::forCase($case);

        return array_map(function (array $impact) use ($impacts) {
            $title = 'Cost Impact Summary'.(count($impacts) > 1 ? ', '.$impact['supplier'] : '');

            return $impact['figures'] === null
                ? self::fields([$title => "Not worked out.\n".implode("\n", $impact['problems'])])
                : self::table($title, 'Cost Row', [
                    'description' => 'Description', 'quantity' => 'Qty', 'unit_price' => 'Unit Price', 'cost' => 'Cost',
                ], array_map(fn (array $row) => [
                    'description' => $row[0],
                    'quantity' => Display::text($row[1]),
                    'unit_price' => Display::text($row[2]),
                    'cost' => $row[3],
                ], CostImpact::rows($impact['figures'])));
        }, $impacts);
    }

    /**
     * Kyle, 2026-11-30: a variation table in the template's columns (both
     * tables). Rows saved before today keep their two old columns, shown only
     * when a row has them.
     *
     * @param  Collection<int, CaseVariationRow>  $rows
     */
    private static function variationTable(string $caption, string $rowLabel, Collection $rows): array
    {
        // Kyle, 2026-11-30: Existing Detail is a column again; only effective_detail is the old rows'.
        $legacy = $rows->contains(fn (CaseVariationRow $v) => trim((string) $v->effective_detail) !== '');

        return self::table($caption, $rowLabel, [
            'supplier_name' => 'Supplier Name',
            'correspondence_date' => 'Correspondence Date',
            'variation_type' => 'Variation Type',
            'existing_detail' => 'Existing Detail',
            'proposed_detail' => 'Proposed Variation Detail',
            'effective_date' => 'Effective Date',
            ...($legacy ? ['effective_detail' => 'Effective Date / Application P.O.'] : []),
            'applicable_po' => 'Applicable PO/Order',
            'remarks' => 'Remarks',
        ], $rows->map(fn (CaseVariationRow $v) => [
            'supplier_name' => Display::text($v->supplier_name),
            'correspondence_date' => self::date($v->correspondence_date),
            'variation_type' => Display::text($v->typeLabel()),
            'existing_detail' => Display::text($v->existing_detail),
            'proposed_detail' => Display::text($v->proposed_detail),
            'effective_date' => self::date($v->effective_date),
            ...($legacy ? ['effective_detail' => Display::text($v->effective_detail)] : []),
            'applicable_po' => Display::text($v->applicable_po),
            'remarks' => Display::text($v->remarks),
        ])->values()->all());
    }

    /** Kyle, 2026-11-30: Approval Sought with no requested variation yet. */
    public const APPROVAL_SOUGHT_EMPTY = 'Add a requested variation to see it here.';

    /**
     * Kyle, 2026-11-30: the Tender Variation template's "Approval Sought": one
     * line per requested variation, built from the item and Details of
     * Variation Requested (never stored, so it never drifts from them).
     */
    public static function approvalSought(ProcurementCase $case): array
    {
        $r = $case->requisition;
        $rows = $case->requestedVariations->map(function (CaseVariationRow $v) use ($r) {
            $type = $v->typeLabel();
            $detail = trim((string) $v->changeText());
            $variation = implode(': ', array_filter([$type, $detail], fn ($part) => $part !== null && $part !== ''));

            // Kyle, 2026-11-30: as the form does, a row with no supplier and no variation is left out.
            if (trim((string) $v->supplier_name) === '' && $variation === '') {
                return null;
            }

            return [
                'item_name' => Display::text($r?->item_description),
                'din' => Display::text($r?->din),
                'supplier_name' => Display::text($v->supplier_name),
                'variation' => Display::text($variation),
                'applicable_po' => Display::text($v->applicable_po),
                'effective_date' => self::date($v->effective_date),
            ];
        })->filter()->values()->all();

        $table = self::table('Approval Sought', 'Approval Row', [
            'item_name' => 'Item Description',
            'din' => 'DIN',
            'supplier_name' => 'Supplier',
            'variation' => 'Variation Approved',
            'applicable_po' => 'Applicable Quantity / PO(s)',
            'effective_date' => 'Effective Period / Date',
        ], $rows);

        return [...$table, 'empty' => $rows === [] ? self::APPROVAL_SOUGHT_EMPTY : null];
    }

    /**
     * Kyle, 2026-12-02: the stock items' quantities should add up to the quantity
     * on hand. The sentence when they do not; null when they do, or when there is
     * nothing to compare. A prompt only.
     */
    public static function listedMismatch(ProcurementCase $case): ?string
    {
        $listed = ExpiryRisk::listedQuantity($case->stockExpiries);
        $onHand = $case->quantityOnHand();

        if ($listed === null || $onHand === null || Decimal::compare($listed, $onHand) === 0) {
            return null;
        }

        return 'The quantities listed add up to '.Display::quantity($listed).', but the Qty on Hand is '.Display::quantity($onHand).'.';
    }

    private static function awards(ProcurementCase $case): array
    {
        $totals = $case->tenderAwards->map(fn (CaseTenderAward $a) => $a->total())->filter(fn ($t) => $t !== null);
        // Kyle, 2026-11-30: the Tender Variation template has no Country of Origin column.
        $country = ! in_array('tender_awards.country_of_origin', self::hidden($case), true);

        $table = self::table('Awarded Suppliers', 'Supplier Row', [
            'supplier_name' => 'Supplier',
            'manufacturer' => 'Manufacturer',
            'brand' => 'Brand',
            ...($country ? ['country_of_origin' => 'Country of Origin'] : []),
            'country_of_manufacture' => 'Country of Manufacture', // Kyle, 2026-12-02
            'quantity_awarded' => 'Qty Awarded',
            'unit_cost' => 'Unit Cost',
            'percentage' => '% awarded',
            'line_cost' => 'Total Cost',
        ], $case->tenderAwards->map(fn (CaseTenderAward $a) => [
            'supplier_name' => Display::text($a->supplier_name),
            'manufacturer' => Display::text($a->manufacturer),
            'brand' => Display::text($a->brand),
            ...($country ? ['country_of_origin' => Display::text($a->country_of_origin)] : []),
            'country_of_manufacture' => Display::text($a->country_of_manufacture),
            'quantity_awarded' => Display::quantity($a->quantity_awarded),
            'unit_cost' => Display::price($a->unit_cost),
            'percentage' => Display::percent($a->percentage_awarded), // typed by the vendor (2026-11-24)
            'line_cost' => Display::money($a->total()),
        ])->values()->all());

        return [
            self::fields([
                'No. of Suppliers Awarded' => (string) $case->suppliersAwarded(),
                'Total Cost of the Awards' => $totals->isEmpty()
                    ? Display::EMPTY
                    : Display::money($totals->reduce(fn (string $sum, string $t) => Decimal::add($sum, $t), '0')),
            ]),
            $table,
        ];
    }

    /**
     * Kyle, 2026-11-27: the orders under the original tender, then the Approved
     * Tender Excesses table where the form shows it (Tender Excess, or a Yes to
     * the previous-request question), then the two notes.
     */
    private static function orders(ProcurementCase $case): array
    {
        $code = (string) $case->procurementType?->code;
        $r = $case->requisition;

        return [
            self::orderTable($case, $case->purchaseOrders, 'Purchase Orders Under the Original Tender', 'Order Row'),
            // Kyle, 2026-12-11: a submitted Not Awarded case may still hold excess orders from before its section left.
            ...(RequestSections::showsPreviousOrders($code, $case->previous_request_in_cycle) || $case->previousOrders->isNotEmpty() && ! $case->status->isVendorEditable()
                ? [self::orderTable($case, $case->previousOrders, 'Approved Tender Excesses', 'Tender Excess Order Row')]
                : []),
            self::fields([
                'Issues Affecting the Tender Qty' => Display::text($r?->tender_issue_explanation),
                'Outstanding Order Note' => Display::text($r?->outstanding_order_note),
            ]),
        ];
    }

    /** @param  Collection<int, CasePurchaseOrder>  $orders */
    private static function orderTable(ProcurementCase $case, Collection $orders, string $title, string $rowLabel): array
    {
        $suppliers = $case->tenderAwards->pluck('supplier_name', 'id');
        $remarks = $orders->contains(fn (CasePurchaseOrder $po) => filled($po->remarks));

        return self::table($title, $rowLabel, [
            'supplier' => 'Supplier',
            'po_number' => 'P.O #', // Kyle, 2026-11-26
            'quantity_ordered' => 'Qty Ordered',
            'ordered_on' => 'Date Ordered',
            'quantity_delivered' => 'Qty Delivered',
            'delivery_status' => 'Delivery Status',
            'delivery_date' => 'Delivery Date',
            'delivery_note' => 'Delivery Note No.', // 2026-11-25
            'quantity_outstanding' => 'Qty Outstanding',
            // Kyle, 2026-12-11: the column shows once an order has a remark.
            ...($remarks ? ['remarks' => 'Remarks'] : []),
        ], $orders->map(fn (CasePurchaseOrder $po) => [
            'supplier' => Display::text($suppliers[$po->award_id] ?? null),
            'po_number' => Display::text($po->po_number),
            // Kyle, 2026-12-09: free text; a plain number is grouped ("3,000"), words show as typed.
            'quantity_ordered' => self::orderQuantity($po->quantity_ordered),
            'delivery_note' => Display::text($po->delivery_note),
            'ordered_on' => self::date($po->ordered_on),
            'quantity_delivered' => self::orderQuantity($po->quantity_delivered),
            // 2026-11-23: the status dropdown and delivery date; a row saved before them
            // (and not mapped by the migration) shows its old values instead.
            // 2026-11-25: Other shows what the vendor wrote for it.
            'delivery_status' => $po->delivery_state === DeliveryState::OTHER
                ? Display::text($po->delivery_status)
                : ($po->delivery_state?->label() ?? Display::text($po->delivery_status)),
            'delivery_date' => self::date($po->delivery_date ?? $po->delivery_eta),
            'quantity_outstanding' => Display::quantity($po->quantityOutstanding()),
            ...($remarks ? ['remarks' => Display::text($po->remarks)] : []),
        ])->values()->all(), $orders->map(fn (CasePurchaseOrder $po) => array_filter([
            'delivery_status' => self::deliveryTone($po->delivery_state),
        ]))->values()->all());
    }

    private static function stock(ProcurementCase $case): array
    {
        $r = $case->requisition;
        $unit = self::unit($case);
        $noStock = (bool) $r?->no_stock_on_hand;
        $risk = ExpiryRisk::for($case); // today for a DRAFT, the submission date after submit

        // Kyle, 2026-11-30: the Tender Variation template's stock is Location, Qty on Hand,
        // Average Monthly Consumption and Days on Hand only (no stock items).
        if (in_array('stock_expiries', self::hidden($case), true)) {
            return [self::fields([
                'Location' => Display::text($r?->stock_location),
                'Qty on Hand' => Display::quantity($case->quantityOnHand()),
                'Average Monthly Consumption' => Display::quantity($r?->average_monthly_consumption),
                'Days on Hand' => $risk['days_on_hand'] ?? Display::EMPTY,
            ])];
        }

        $blocks = [self::fields([
            'Location' => Display::text($r?->stock_location),
            // Kyle, 2026-11-24: the consumption and the quantity on hand are quantities only (no unit of measure).
            'Average Monthly Consumption' => Display::quantity($r?->average_monthly_consumption),
            'Qty on Order' => self::withUnit(Display::quantity($r?->quantity_on_order), $unit),
            'Qty on Hand' => Display::quantity($case->quantityOnHand()),
            'Days on Hand' => $risk['days_on_hand'] ?? Display::EMPTY, // 2 dp (Kyle, 2026-11-26)
        ])];

        if (! $noStock) {
            $today = ExpiryRisk::referenceDate($case);
            $blocks[] = self::table('Stock Items', 'Item', [
                // Kyle, 2026-11-26: a stock item is its drug name and expiry date. Kyle, 2026-12-02:
                // with its batch number, the quantity expiring and the days left before it expires.
                'item_name' => 'Drug Name',
                'batch_number' => 'Batch/Lot Number',
                'expiry_date' => 'Expiry Date',
                'quantity' => 'Qty',
                'days_remaining' => 'Days to Expiry',
            ], $case->stockExpiries->map(fn (CaseStockExpiry $b) => [
                'item_name' => Display::text($b->item_name),
                'batch_number' => Display::text($b->batch_number),
                'expiry_date' => self::date($b->expiry_date),
                'quantity' => Display::quantity($b->quantity),
                'days_remaining' => Display::daysRemaining(ExpiryRisk::daysRemaining($b->expiry_date, $today)),
            ])->values()->all(), $case->stockExpiries->map(fn (CaseStockExpiry $b) => array_filter([
                'days_remaining' => self::expiryTone(ExpiryRisk::daysRemaining($b->expiry_date, $today)),
            ]))->values()->all());

            if (($mismatch = self::listedMismatch($case)) !== null) {
                $blocks[] = ['type' => 'warning', 'title' => 'The stock items do not add up to the Qty on Hand', 'lines' => [$mismatch]];
            }
        }

        $lines = [];
        foreach ($risk['expiry_warnings'] as $batchId => $warning) {
            $date = self::date($case->stockExpiries->firstWhere('id', $batchId)?->expiry_date);
            $lines[] = $warning['state'] === ExpiryRisk::EXPIRED
                ? "Item expiring {$date} has expired"
                : "Item expiring {$date}: about ".Display::wholeDays($warning['cover_days'])." days of stock on hand, and it expires in {$warning['days_until_expiry']} days (the earliest to expire)";
        }
        if ($lines !== []) {
            $blocks[] = ['type' => 'warning', 'title' => 'Some stock may expire before it is used', 'lines' => $lines];
        }

        return $blocks;
    }

    private static function quotations(ProcurementCase $case): array
    {
        $r = $case->requisition;
        $unit = self::unit($case);
        $recommended = $case->recommendedQuotations(); // Kyle, 2026-12-15: one or more

        // Kyle, 2026-12-10: optional on the Tender Variation template, so an RFQ is stated only once there is a quotation.
        $noRfq = $case->quotations->isEmpty()
            && in_array(RequestSections::caseFormCode($case), ProcurementTypeProfile::TEMPLATE_VARIATIONS, true);

        $blocks = [
            // Kyle, 2026-12-10: what is being quoted, from Item Details, on every request type.
            self::fields([
                'DIN' => Display::text($r?->din),
                'Dosage Form' => Display::text($r?->dosage_form),
                'Strength' => Display::text($r?->strength),
                'Unit of Measure' => Display::text($r?->unit_of_measure),
                'Clinical Importance (Purpose of Drugs)' => Display::text($r?->clinical_note),
            ]),
            self::fields([
                'RFQ Number' => Display::text($r?->rfq_number), // Kyle, 2026-11-27
                // Kyle, 2026-12-02: the request form's RFQ always goes to every registered supplier.
                'RFQ Sent To' => $noRfq ? Display::EMPTY : self::enumLabel($r?->rfq_audience ?? RfqAudience::ALL_REGISTERED),
                'No. of Quotations' => (string) $case->quotationsReceived(),
                'Quotations Considered' => (string) $case->quotationsConsidered(),
                'Recommended Quotation' => Display::text($recommended->pluck('supplier_name')->filter()->implode(', ')),
                'Recommended Unit Price' => $recommended->isEmpty() ? Display::EMPTY
                    : $recommended->map(fn (CaseQuotation $q) => Display::price($q->unit_price))->implode(', '),
                // v0.4: the recommended quotations' Total Price, which includes VAT.
                'Total Cost (incl. VAT)' => Display::money($case->totalCost()),
                'Basis of Recommendation' => Display::text($r?->basis_of_recommendation), // Kyle, 2026-11-27
            ]),
            self::table('Quotations', 'Quotation Row', [
                // Kyle, 2026-11-26: no Considered column (the form no longer asks it).
                'recommended' => 'Recommended',
                'supplier_name' => 'Supplier',
                'quantity_offered' => 'Qty (Bid)', // Kyle, 2026-12-15
                'recommended_quantity' => 'Qty Recommended',
                'unit_price' => 'Unit Price',
                // 2026-11-23: computed, in the form's column order.
                'subtotal' => 'Subtotal',
                'vat_rate' => 'VAT %', // Kyle, 2026-12-02: typed (was the VAT Charged tick)
                'vat' => 'VAT',
                'total_price' => 'Total Price Incl. VAT',
                'ex_stock' => 'Ex Stock',
                'lead_time_days' => 'Lead Time (Days)',
                'brand' => 'Brand',
                'manufacturer' => 'Manufacturer',
                'country_of_origin' => 'Country of Origin',
                'country_of_manufacture' => 'Country of Manufacture',
                'remarks' => 'Remarks',
                'reason' => 'Reason for Justification',
            ], $case->quotations->map(fn (CaseQuotation $q) => [
                'recommended' => $q->is_recommended ? 'Yes' : Display::EMPTY,
                'supplier_name' => Display::text($q->supplier_name),
                'quantity_offered' => Display::quantity($q->quantity_offered),
                'recommended_quantity' => $q->is_recommended ? Display::quantity($q->recommended_quantity) : Display::EMPTY,
                'unit_price' => Display::price($q->unit_price),
                'subtotal' => Display::money($q->subtotal()),
                'vat_rate' => Display::percent($q->vat_rate === null ? null : (string) $q->vat_rate),
                'vat' => Display::money($q->vatAmount()),
                'total_price' => Display::money($q->totalPrice()),
                // 2026-11-24: a quantity; a row saved before then shows its old yes/no.
                'ex_stock' => $q->quantity_available_now !== null
                    ? self::withUnit(Display::quantity($q->quantity_available_now), $unit)
                    : Display::yesNo($q->ex_stock === null ? null : (bool) $q->ex_stock),
                'lead_time_days' => Display::text($q->lead_time_days),
                'brand' => Display::text($q->brand),
                'manufacturer' => Display::text($q->manufacturer),
                'country_of_origin' => Display::text($q->country_of_origin),
                'country_of_manufacture' => Display::text($q->country_of_manufacture),
                'remarks' => Display::text($q->remarks),
                // The recommended quotation's justification (a row saved before 2026-11-26 as not considered keeps its reason in the letter).
                'reason' => $q->is_recommended ? Display::text($q->reason_accepted_excluded) : Display::EMPTY,
            ])->values()->all()),
        ];

        // The optional price comparison, only once something is entered in it (as on the form).
        // 2026-11-23: the tender and previous price only where the type shows them (Tender Excess).
        // Kyle, 2026-11-26: no "Quoted Price Is Acceptable" (the form no longer asks it).
        $prices = $r !== null && ! in_array('tender_price', self::hidden($case), true);
        if ($r !== null && (($prices && ($r->tender_price !== null || $r->previous_price !== null)) || filled($r->price_note))) {
            $blocks[] = self::fields([
                ...($prices ? [
                    'Tender Price' => Display::price($r->tender_price),
                    'Previous Price' => Display::price($r->previous_price),
                    'Change Against Tender Price' => Display::percent($case->priceChangePercent($r->tender_price)),
                    'Change Against Previous Price' => Display::percent($case->priceChangePercent($r->previous_price)),
                ] : []),
                'Notes on Bid' => Display::text($r->price_note), // Kyle, 2026-12-02
            ]);
        }

        return $blocks;
    }

    /** Current documents the viewer may see (vendor: the document gate; staff: CLEAN only too, as StaffCaseDetail). */
    /** $forPrint (2026-11-24): the request as filled, so external documents only, for staff too, and no Visibility column. */
    /**
     * Kyle, 2026-12-16: the earlier Ad Hoc application an Ad Hoc variation is about. The linked one opens
     * where the viewer may see it; an uploaded one is named here and opens from Documents.
     *
     * @return list<array<string, mixed>>
     */
    private static function previousPurchase(ProcurementCase $case, User $viewer, bool $forStaff, bool $forPrint): array
    {
        $gate = Gate::forUser($viewer);
        $previous = PreviousPurchase::for($case);
        $uploads = Document::withoutGlobalScopes()->current()
            ->where('case_id', $case->getKey())
            ->where('purpose', DocumentPurpose::previous_application->value)
            ->when($forStaff || $forPrint, fn ($q) => $q->where('scan_status', ScanStatus::CLEAN->value))
            ->orderBy('uploaded_at')->orderBy('id')->get()
            ->each(fn (Document $d) => $d->onCase($case))
            ->filter(fn (Document $d) => $gate->allows('view', $d))
            ->map(fn (Document $d) => (string) $d->original_name);

        $block = self::fields([
            'Previous Ad Hoc Application' => $previous === null ? Display::EMPTY : PreviousPurchase::describe($previous),
            'Uploaded Previous Application' => $uploads->isEmpty() ? Display::EMPTY : $uploads->implode("\n"),
        ]);
        if ($previous !== null && ! $forPrint && $gate->allows('view', $previous)) {
            $block['items'][0]['href'] = route($forStaff ? 'cases.show' : 'requests.show', $previous, false);
        }

        return [$block];
    }

    private static function documents(ProcurementCase $case, User $viewer, bool $forStaff, bool $forPrint = false): array
    {
        $gate = Gate::forUser($viewer);
        $labels = ProcurementTypeDocument::where('procurement_type_id', $case->procurement_type_id)
            ->get(['purpose', 'label'])
            ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->purpose->value => $d->label]);
        $forStaff = $forStaff && ! $forPrint; // the Visibility column and the CLEAN filter below

        $documents = Document::withoutGlobalScopes()->current()->ofRequest()
            ->where('case_id', $case->getKey())
            ->when($forPrint, fn ($q) => $q->where('visibility', DocumentVisibility::EXTERNAL->value)->where('scan_status', ScanStatus::CLEAN->value))
            ->when($forStaff, fn ($q) => $q->where('scan_status', ScanStatus::CLEAN->value))
            ->orderBy('uploaded_at')->orderBy('id')
            ->get()
            ->each(fn (Document $d) => $d->onCase($case))
            ->filter(fn (Document $d) => $gate->allows('view', $d))
            ->values();

        return [self::table('Documents', 'Document', [
            'name' => 'Document',
            'category' => 'Category',
            'uploaded' => 'Uploaded',
            'scan_status' => 'Scan Status',
            ...($forStaff ? ['visibility' => 'Visibility'] : []),
        ], $documents->map(fn (Document $d) => [
            'name' => (string) $d->original_name,
            'category' => $labels[$d->purpose->value] ?? Str::headline($d->purpose->value),
            'uploaded' => self::date($d->uploaded_at?->copy()->setTimezone(self::TIMEZONE)),
            'scan_status' => $d->scan_status->label(),
            ...($forStaff ? ['visibility' => $d->visibility === DocumentVisibility::INTERNAL ? 'Internal' : 'External'] : []),
        ])->all())];
    }

    /** @param  array<string, string>  $pairs */
    private static function fields(array $pairs): array
    {
        $items = [];
        foreach ($pairs as $label => $value) {
            $items[] = ['label' => $label, 'value' => $value];
        }

        return ['type' => 'fields', 'items' => $items];
    }

    /** Kyle, 2026-12-08: an expiry within this many days shows as a badge (2026-12-10: red, as every stock alert). */
    public const EXPIRY_WARNING_DAYS = 90;

    /** The vendor's delivery status as a badge tone; Other and an old free-text status stay plain. */
    public static function deliveryTone(?DeliveryState $state): ?string
    {
        return match ($state) {
            DeliveryState::FULLY_DELIVERED => 'success',
            DeliveryState::PARTIALLY_DELIVERED => 'warning',
            DeliveryState::NOT_DELIVERED => 'neutral',
            default => null,
        };
    }

    /** Days to expiry as a badge tone: expired (or due today) red, within 90 days amber, otherwise plain. */
    public static function expiryTone(?int $days): ?string
    {
        return match (true) {
            $days === null => null,
            $days <= self::EXPIRY_WARNING_DAYS => 'danger',
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $columns
     * @param  list<array<string, string>>  $rows
     * @param  array<int, array<string, string>>  $tones
     */
    private static function table(string $caption, string $rowLabel, array $columns, array $rows, array $tones = []): array
    {
        return [
            'type' => 'table',
            'caption' => $caption,
            'columns' => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label], array_keys($columns), $columns),
            // Kyle, 2026-12-08: a row's tones (cell key => status tone) show those cells as badges.
            'rows' => array_map(fn (array $cells, int $i) => [
                'label' => "{$rowLabel} ".($i + 1),
                'cells' => $cells,
                ...(($tones[$i] ?? []) !== [] ? ['tones' => $tones[$i]] : []),
            ], $rows, array_keys($rows)),
            'empty' => $rows === [] ? self::NONE : null,
        ];
    }

    private static function unit(ProcurementCase $case): string
    {
        return trim((string) $case->requisition?->unit_of_measure);
    }

    private static function withUnit(string $value, string $unit): string
    {
        return $value === Display::EMPTY || $unit === '' ? $value : "{$value} {$unit}";
    }

    private static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return Display::EMPTY;
        }

        return Display::date($value instanceof CarbonInterface ? $value : CarbonImmutable::parse((string) $value));
    }

    private static function enumLabel(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return method_exists($value, 'label') ? $value->label() : (string) $value->value;
        }

        return Display::text($value);
    }

    /** Kyle, 2026-12-09: a free-text order quantity: a plain number grouped ("3,000"), anything else as typed. */
    private static function orderQuantity(?string $value): string
    {
        $number = CasePurchaseOrder::number($value);

        return $number !== null ? Display::quantity($number) : Display::text($value);
    }
}
