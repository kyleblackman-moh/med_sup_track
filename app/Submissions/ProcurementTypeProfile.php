<?php

namespace App\Submissions;

use App\Models\ProcurementType;

/**
 * Which requisition sections each procurement type uses, keyed by type CODE.
 *
 * Draft profiles, confirm with the CMO's office (Q22, Q24).
 */
final readonly class ProcurementTypeProfile
{
    public const SECTIONS = ['quotations', 'tender_awards', 'purchase_orders', 'stock_expiries'];

    /** The single Ad Hoc form of slice F1. Inactive since V2-1; its cases stay readable. */
    public const AD_HOC = 'AD_HOC';

    public const AD_HOC_EMERGENCY = 'AD_HOC_EMERGENCY';

    public const AD_HOC_TENDER_UNABLE = 'AD_HOC_TENDER_UNABLE';

    /**
     * Kyle, 2026-12-14: Emergency and Tender Unable to Supply are checkboxes, so a request can be both:
     * "Ad Hoc - Emergency/Tender Unable to Supply". Its own type (one type per case stays the rule); the same
     * documents as the two, and the requirements of Tender Unable to Supply, the stricter of the two.
     */
    public const AD_HOC_EMERGENCY_TENDER_UNABLE = 'AD_HOC_EMERGENCY_TENDER_UNABLE';

    /**
     * Kyle, 2026-12-14: the types that are two ticked reasons together (combined type => its reasons).
     * The form shows the reasons as checkboxes and picks the combined type when both are ticked.
     * The three with Not Awarded are no longer offered (MIXED_AD_HOC); applications sent with them keep their type.
     */
    public const COMBINED = [
        self::AD_HOC_EMERGENCY_TENDER_UNABLE => [self::AD_HOC_EMERGENCY, self::AD_HOC_TENDER_UNABLE],
        self::AD_HOC_EMERGENCY_NOT_AWARDED => [self::AD_HOC_EMERGENCY, self::AD_HOC_NOT_AWARDED],
        self::AD_HOC_UNABLE_NOT_AWARDED => [self::AD_HOC_TENDER_UNABLE, self::AD_HOC_NOT_AWARDED],
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => [self::AD_HOC_EMERGENCY, self::AD_HOC_TENDER_UNABLE, self::AD_HOC_NOT_AWARDED],
    ];

    /**
     * Kyle, 2026-12-16: how the form offers an Ad Hoc choice: the checkboxes (Emergency, Tender Unable to Supply,
     * or both), OR one radio: Not Awarded, Price Variation or Other Variation. Never a tick with a radio.
     * AD_HOC_VARIATION is never shown itself: it is the type saved when a variation kind is chosen.
     */
    public const PICKS = [
        self::AD_HOC_EMERGENCY => 'check',
        self::AD_HOC_TENDER_UNABLE => 'check',
        self::AD_HOC_NOT_AWARDED => 'radio',
        self::AD_HOC_VARIATION => 'variation',
    ];

    /**
     * Kyle, 2026-12-16 (later that day): a ticked reason with Not Awarded is no longer a choice. The types stay for
     * the applications that have them; a draft cannot change to one, and one that has it must choose again.
     */
    public const MIXED_AD_HOC = [
        self::AD_HOC_EMERGENCY_NOT_AWARDED, self::AD_HOC_UNABLE_NOT_AWARDED, self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED,
    ];

    /** @return list<string> the types a request can be given today: REQUEST_TYPES without MIXED_AD_HOC */
    public static function offered(): array
    {
        return array_values(array_diff(self::REQUEST_TYPES, self::MIXED_AD_HOC));
    }

    /** Whether a form code is a ticked reason together with Not Awarded or a variation: no longer a choice. */
    public static function mixesAdHocChoices(string $formCode): bool
    {
        return in_array($formCode, self::MIXED_AD_HOC, true)
            || in_array(array_search($formCode, self::AD_HOC_PRICE_FORMS, true) ?: array_search($formCode, self::AD_HOC_OTHER_FORMS, true),
                [self::AD_HOC_EMERGENCY, self::AD_HOC_TENDER_UNABLE, self::AD_HOC_EMERGENCY_TENDER_UNABLE], true);
    }

    /** Kyle, 2026-12-14: the types that read as an emergency (the red badge, the Emergency tag). */
    public const EMERGENCY_TYPES = [
        self::AD_HOC_EMERGENCY, self::AD_HOC_EMERGENCY_TENDER_UNABLE,
        self::AD_HOC_EMERGENCY_NOT_AWARDED, self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED, // Kyle, 2026-12-16
    ];

    public const AD_HOC_NOT_AWARDED = 'AD_HOC_NOT_AWARDED';

    /* Kyle, 2026-12-16: Not Awarded with what is ticked. procurement_types.code holds 40 characters, hence UNABLE. */
    public const AD_HOC_EMERGENCY_NOT_AWARDED = 'AD_HOC_EMERGENCY_NOT_AWARDED';

    public const AD_HOC_UNABLE_NOT_AWARDED = 'AD_HOC_UNABLE_NOT_AWARDED';

    public const AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED = 'AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED';

    /** Kyle, 2026-12-16: an Ad Hoc Price or Other Variation with nothing ticked; variation_kind says which. */
    public const AD_HOC_VARIATION = 'AD_HOC_VARIATION';

    /**
     * Kyle, 2026-12-16: not types. The form code of an Ad Hoc type with a variation kind chosen
     * (RequestSections::formCode): no Awarded Supplier and no orders, but Previous Ad Hoc Purchase.
     * Type => form code. Price Variation keeps the Ad Hoc form.
     */
    public const AD_HOC_PRICE_FORMS = [
        self::AD_HOC_EMERGENCY => 'AD_HOC_EMERGENCY:PRICE',
        self::AD_HOC_TENDER_UNABLE => 'AD_HOC_TENDER_UNABLE:PRICE',
        self::AD_HOC_EMERGENCY_TENDER_UNABLE => 'AD_HOC_EMERGENCY_TENDER_UNABLE:PRICE',
        self::AD_HOC_VARIATION => 'AD_HOC_VARIATION:PRICE',
    ];

    /** Kyle, 2026-12-16: Other Variation under Ad Hoc: the Change of Manufacturer/Country of Origin form. */
    public const AD_HOC_OTHER_FORMS = [
        self::AD_HOC_EMERGENCY => 'AD_HOC_EMERGENCY:MANUFACTURER_ORIGIN',
        self::AD_HOC_TENDER_UNABLE => 'AD_HOC_TENDER_UNABLE:MANUFACTURER_ORIGIN',
        self::AD_HOC_EMERGENCY_TENDER_UNABLE => 'AD_HOC_EMERGENCY_TENDER_UNABLE:MANUFACTURER_ORIGIN',
        self::AD_HOC_VARIATION => 'AD_HOC_VARIATION:MANUFACTURER_ORIGIN',
    ];

    /** The types whose form never has Awarded Supplier or orders (Kyle, 2026-12-11 and 2026-12-16). */
    public const WITHOUT_AWARDS = [
        self::AD_HOC_NOT_AWARDED, self::AD_HOC_EMERGENCY_NOT_AWARDED, self::AD_HOC_UNABLE_NOT_AWARDED,
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED, self::AD_HOC_VARIATION,
    ];

    public const TENDER_EXCESS = 'TENDER_EXCESS';

    public const TENDER_VARIATION = 'TENDER_VARIATION';

    /**
     * Kyle, 2026-11-30: not a type. The form code of a Tender Variation whose kind is
     * Change of Manufacturer/Country of Origin (RequestSections::formCode): it follows the
     * Word template's layout. for() and the database keep the plain TENDER_VARIATION.
     */
    public const TENDER_VARIATION_MANUFACTURER = 'TENDER_VARIATION:MANUFACTURER_ORIGIN';

    /**
     * Kyle, 2026-11-30: not a type. The form code of a Tender Variation whose kind is
     * Change of Price: the same template layout as Change of Manufacturer (the
     * Bryden Pi / Baxter Dianeal letter).
     */
    public const TENDER_VARIATION_PRICE = 'TENDER_VARIATION:PRICE';

    /**
     * Kyle, 2026-11-30: the form codes that follow the Tender Variation template. Kyle, 2026-12-16: an Ad Hoc
     * Other Variation too (without the awards and the orders).
     */
    public const TEMPLATE_VARIATIONS = [
        self::TENDER_VARIATION_MANUFACTURER, self::TENDER_VARIATION_PRICE,
        'AD_HOC_EMERGENCY:MANUFACTURER_ORIGIN', 'AD_HOC_TENDER_UNABLE:MANUFACTURER_ORIGIN',
        'AD_HOC_EMERGENCY_TENDER_UNABLE:MANUFACTURER_ORIGIN', 'AD_HOC_VARIATION:MANUFACTURER_ORIGIN',
    ];

    /** Kyle, 2026-12-16: the form codes that ask for the previous Ad Hoc purchase (a link, a PDF, or both). */
    public const PREVIOUS_PURCHASE_FORMS = [
        self::AD_HOC_VARIATION,
        'AD_HOC_EMERGENCY:PRICE', 'AD_HOC_TENDER_UNABLE:PRICE', 'AD_HOC_EMERGENCY_TENDER_UNABLE:PRICE', 'AD_HOC_VARIATION:PRICE',
        'AD_HOC_EMERGENCY:MANUFACTURER_ORIGIN', 'AD_HOC_TENDER_UNABLE:MANUFACTURER_ORIGIN',
        'AD_HOC_EMERGENCY_TENDER_UNABLE:MANUFACTURER_ORIGIN', 'AD_HOC_VARIATION:MANUFACTURER_ORIGIN',
    ];

    /** Kyle, 2026-11-29: offered next to Tender Variation. Interim rules (RequestSections) until the CMO's office confirms. */
    public const SPECIAL_REQUEST = 'SPECIAL_REQUEST';

    /**
     * Slice V2-1b: a new draft's type until one of the five is chosen in the
     * form. Inactive and never offered as a choice; it cannot be submitted.
     */
    public const NOT_SELECTED = 'NOT_SELECTED';

    /**
     * Slice V2-1: the five request types, in display order. Each uses the one
     * request form; RequestSections decides what each shows and requires. The
     * only codes a new draft may have (CreateDraftCase) or change to.
     */
    public const REQUEST_TYPES = [
        self::AD_HOC_EMERGENCY,
        self::AD_HOC_TENDER_UNABLE,
        self::AD_HOC_EMERGENCY_TENDER_UNABLE, // Kyle, 2026-12-14: both reasons ticked
        self::AD_HOC_NOT_AWARDED,
        self::AD_HOC_EMERGENCY_NOT_AWARDED, // Kyle, 2026-12-16, and the next three
        self::AD_HOC_UNABLE_NOT_AWARDED,
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED,
        self::AD_HOC_VARIATION,
        // Kyle, 2026-12-07: Variation of Tender before Excess Tender.
        self::TENDER_VARIATION,
        self::TENDER_EXCESS,
        self::SPECIAL_REQUEST,
    ];

    /** The old Pharm / Non-Pharm ad hoc types (inactive; old form, old rules). */
    private const OLD_AD_HOC = ['AD_HOC_PHARM', 'AD_HOC_NON_PHARM'];

    /** Kyle, 2026-12-16: every Ad Hoc type, old ones too: what a Previous Ad Hoc Purchase may be. */
    public const AD_HOC_TYPES = [
        self::AD_HOC, self::AD_HOC_EMERGENCY, self::AD_HOC_TENDER_UNABLE, self::AD_HOC_EMERGENCY_TENDER_UNABLE,
        self::AD_HOC_NOT_AWARDED, self::AD_HOC_EMERGENCY_NOT_AWARDED, self::AD_HOC_UNABLE_NOT_AWARDED,
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED, self::AD_HOC_VARIATION, ...self::OLD_AD_HOC,
    ];

    private const ALL_SECTIONS = ['quotations', 'tender_awards', 'purchase_orders', 'stock_expiries'];

    /** code => [allowed sections, required sections] */
    private const PROFILES = [
        // The request form: every section allowed; what is required is decided
        // by RequestSections (AD_HOC by its own slice F1 rules).
        self::AD_HOC => [self::ALL_SECTIONS, []],
        self::AD_HOC_EMERGENCY => [self::ALL_SECTIONS, []],
        self::AD_HOC_TENDER_UNABLE => [self::ALL_SECTIONS, []],
        self::AD_HOC_EMERGENCY_TENDER_UNABLE => [self::ALL_SECTIONS, []],
        self::AD_HOC_NOT_AWARDED => [self::ALL_SECTIONS, []],
        self::AD_HOC_EMERGENCY_NOT_AWARDED => [self::ALL_SECTIONS, []],
        self::AD_HOC_UNABLE_NOT_AWARDED => [self::ALL_SECTIONS, []],
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => [self::ALL_SECTIONS, []],
        self::AD_HOC_VARIATION => [self::ALL_SECTIONS, []],
        self::TENDER_EXCESS => [self::ALL_SECTIONS, []],
        self::TENDER_VARIATION => [self::ALL_SECTIONS, []],
        self::SPECIAL_REQUEST => [self::ALL_SECTIONS, []],
        self::NOT_SELECTED => [self::ALL_SECTIONS, []],
        // Old types (inactive): unchanged.
        'AD_HOC_PHARM' => [
            ['quotations', 'tender_awards', 'purchase_orders', 'stock_expiries'],
            ['quotations'],
        ],
        'AD_HOC_NON_PHARM' => [
            ['quotations'],
            ['quotations'],
        ],
    ];

    /**
     * @param  list<string>  $allowedSections
     * @param  list<string>  $requiredSections
     */
    private function __construct(
        public string $code,
        public array $allowedSections,
        public array $requiredSections,
    ) {}

    /**
     * Kyle, 2026-12-09: each request type has its own colour, the same wherever it shows, so the types
     * can be told apart at a glance. The server sends the tone; TypeBadge maps it to the request-type
     * palette in resources/css/app.css (--type-<tone>).
     */
    public const TONES = [
        self::AD_HOC_EMERGENCY => 'emergency',
        self::AD_HOC_TENDER_UNABLE => 'tender-unable',
        self::AD_HOC_EMERGENCY_TENDER_UNABLE => 'emergency-tender-unable', // Kyle, 2026-12-14
        self::AD_HOC_NOT_AWARDED => 'not-awarded',
        self::AD_HOC_EMERGENCY_NOT_AWARDED => 'emergency-not-awarded', // Kyle, 2026-12-16, and the next three
        self::AD_HOC_UNABLE_NOT_AWARDED => 'unable-not-awarded',
        self::AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED => 'emergency-unable-not-awarded',
        self::AD_HOC_VARIATION => 'ad-hoc-variation',
        self::TENDER_VARIATION => 'variation',
        self::TENDER_EXCESS => 'excess',
        self::SPECIAL_REQUEST => 'special',
        'AD_HOC' => 'ad-hoc',
        'AD_HOC_PHARM' => 'pharm',
        'AD_HOC_NON_PHARM' => 'non-pharm',
    ];

    /** The tone of a draft with no type yet, and of an unknown type: a plain outline. */
    public const UNSET_TONE = 'unset';

    /** The type's tone (TONES); UNSET_TONE for any other type, and for none. */
    public static function tone(?string $code): string
    {
        return self::TONES[$code] ?? self::UNSET_TONE;
    }

    /** Kyle, 2026-12-14: an Ad Hoc emergency, alone or with Tender Unable to Supply. */
    public static function isEmergency(?string $code): bool
    {
        return in_array($code, self::EMERGENCY_TYPES, true);
    }

    /** Unknown codes get no sections at all (fail closed). */
    public static function for(ProcurementType|string $type): self
    {
        $code = $type instanceof ProcurementType ? $type->code : $type;
        [$allowed, $required] = self::PROFILES[$code] ?? [[], []];

        return new self($code, $allowed, $required);
    }

    public function allows(string $section): bool
    {
        return in_array($section, $this->allowedSections, true);
    }

    public function requires(string $section): bool
    {
        return in_array($section, $this->requiredSections, true);
    }

    /** The one request form: the five request types (V2-1), NOT_SELECTED (V2-1b) and the old AD_HOC (F1). */
    public function isAdHocForm(): bool
    {
        return $this->isRequestType() || $this->code === self::AD_HOC || $this->code === self::NOT_SELECTED;
    }

    /** One of the five request types of slice V2-1. */
    public function isRequestType(): bool
    {
        return in_array($this->code, self::REQUEST_TYPES, true);
    }

    /** The old Pharm / Non-Pharm ad hoc types (AD_HOC_PHARM, AD_HOC_NON_PHARM). */
    public function isAdHoc(): bool
    {
        return in_array($this->code, self::OLD_AD_HOC, true);
    }
}
