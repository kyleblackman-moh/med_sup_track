<?php

namespace App\Enums;

/**
 * Main case statuses (spec 6.2). Case names equal their values.
 *
 * Status changes go only through the transition service (slice 7).
 */
enum CaseStatus: string
{
    case DRAFT = 'DRAFT';
    case SUBMITTED = 'SUBMITTED';
    case CMO_INTAKE = 'CMO_INTAKE';
    case IN_REVIEW = 'IN_REVIEW';
    case READY_FOR_FILE = 'READY_FOR_FILE';
    case FILE_PREPARED = 'FILE_PREPARED';
    case WITH_LEGAL = 'WITH_LEGAL';
    case WITH_PS = 'WITH_PS';
    case NON_OBJECTION_GRANTED = 'NON_OBJECTION_GRANTED';
    case LETTER_ISSUED = 'LETTER_ISSUED';
    case CLOSED = 'CLOSED';
    case RETURNED_TO_CMO = 'RETURNED_TO_CMO';
    case WITHDRAWN = 'WITHDRAWN';
    case REJECTED_FINAL = 'REJECTED_FINAL';
    case RETRACTED = 'RETRACTED'; // Kyle, 2026-12-04: the vendor took a submitted request back to edit and re-submit

    /** Internal (staff) label for every status. Draft wording, confirm with the CMO's office. */
    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::SUBMITTED => 'Submitted',
            self::CMO_INTAKE => 'CMO intake',
            self::IN_REVIEW => 'In review',
            self::READY_FOR_FILE => 'Ready for file',
            self::FILE_PREPARED => 'File prepared',
            self::WITH_LEGAL => 'With Legal',
            self::WITH_PS => 'With PS',
            self::NON_OBJECTION_GRANTED => 'Non-objection granted',
            self::LETTER_ISSUED => 'Letter issued',
            self::CLOSED => 'Closed',
            self::RETURNED_TO_CMO => 'Returned to CMO',
            self::WITHDRAWN => 'Withdrawn',
            self::REJECTED_FINAL => 'Rejected (final)',
            self::RETRACTED => 'Retracted',
        };
    }

    /**
     * Staff badge tone. The server decides it; React maps the tone to classes
     * (TONE_CLASSES) and never reads status codes. Each stage has its own tone so
     * the stages read apart at a glance; the colours are the status palette in
     * resources/css/app.css (one line per tone, change it there).
     */
    public function tone(): string
    {
        // Was: every in-progress stage "info". Changed on purpose: one tone per stage.
        return match ($this) {
            // Kyle, 2026-12-09: every status its own colour, the same everywhere.
            self::DRAFT => 'neutral',
            self::WITHDRAWN => 'stone',
            self::SUBMITTED => 'info',
            self::CMO_INTAKE => 'indigo',
            self::IN_REVIEW => 'violet',
            self::READY_FOR_FILE => 'teal',
            self::FILE_PREPARED => 'cyan',
            self::WITH_LEGAL => 'purple',
            self::WITH_PS => 'fuchsia',
            self::NON_OBJECTION_GRANTED => 'success',
            self::LETTER_ISSUED => 'lime',
            self::CLOSED => 'slate',
            self::RETURNED_TO_CMO => 'warning',
            self::RETRACTED => 'orange',
            self::REJECTED_FINAL => 'danger',
        };
    }

    /**
     * The vendor pill's tone, from the vendor group, so the vendor never sees an
     * internal stage through a colour: every internal stage is "Under review" and
     * shares one tone (violet), including a return to the CMO. Colours: the status
     * palette in resources/css/app.css.
     */
    public function vendorTone(): string
    {
        // Kyle, 2026-12-04: a retracted request waits on the vendor (Kyle, 2026-12-09: orange, as the staff pill).
        if ($this === self::RETRACTED) {
            return 'orange';
        }

        return match ($this->vendorGroup()) {
            'DRAFT' => 'neutral',
            'WITHDRAWN' => 'stone', // Kyle, 2026-12-09: as the staff pill
            'SUBMITTED' => 'info',
            'UNDER_REVIEW' => 'violet',
            'LETTER_ISSUED' => 'success',
            'CLOSED' => 'slate',
            'NOT_APPROVED' => 'danger',
        };
    }

    /**
     * Who sent a case back to the CMO, named from the from_status of the
     * transition into RETURNED_TO_CMO (slice 10c; for reuse in 10d). Null when
     * no source should be named. Staff-only wording.
     */
    public function returnedBySource(): ?string
    {
        return match ($this) {
            self::WITH_LEGAL => 'Legal',
            self::WITH_PS => 'PS office',
            default => null,
        };
    }

    /**
     * What a vendor user sees. Internal stages collapse into "Under review", so
     * the raw status never reaches a vendor.
     * Draft, confirm with the CMO's office.
     */
    public function vendorLabel(): string
    {
        if ($this === self::RETRACTED) {
            return 'Retracted'; // Kyle, 2026-12-04: same vendor group as a draft, its own word
        }

        return match ($this->vendorGroup()) {
            'DRAFT' => 'Draft',
            'SUBMITTED' => 'Submitted',
            'UNDER_REVIEW' => 'Under review',
            // Slice 10f: both groups show the outcome. NON_OBJECTION_GRANTED stays
            // "Under review" until the letter is recorded as issued.
            'LETTER_ISSUED', 'CLOSED' => 'Non-objection granted',
            'WITHDRAWN' => 'Withdrawn',
            'NOT_APPROVED' => 'Not approved',
        };
    }

    /** Vendor-facing group code. Draft, confirm with the CMO's office. */
    public function vendorGroup(): string
    {
        return match ($this) {
            // Kyle, 2026-12-04: RETRACTED waits on the vendor, like a draft.
            self::DRAFT, self::RETRACTED => 'DRAFT',
            self::SUBMITTED => 'SUBMITTED',
            self::CMO_INTAKE, self::IN_REVIEW, self::READY_FOR_FILE, self::FILE_PREPARED,
            self::WITH_LEGAL, self::WITH_PS, self::RETURNED_TO_CMO, self::NON_OBJECTION_GRANTED => 'UNDER_REVIEW',
            self::LETTER_ISSUED => 'LETTER_ISSUED',
            self::CLOSED => 'CLOSED',
            self::WITHDRAWN => 'WITHDRAWN',
            self::REJECTED_FINAL => 'NOT_APPROVED',
        };
    }

    /** Kyle, 2026-12-04: the vendor may edit the request form (a draft, or a retracted request). */
    public function isVendorEditable(): bool
    {
        return $this === self::DRAFT || $this === self::RETRACTED;
    }

    /**
     * Kyle, 2026-12-04: T18's from-list, every status before the PS decides. The one place it lives.
     *
     * @return list<self>
     */
    public static function retractable(): array
    {
        return [
            self::SUBMITTED, self::CMO_INTAKE, self::IN_REVIEW, self::READY_FOR_FILE, self::FILE_PREPARED,
            self::WITH_LEGAL, self::WITH_PS, self::RETURNED_TO_CMO,
        ];
    }

    public function isRetractable(): bool
    {
        return in_array($this, self::retractable(), true);
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::CLOSED, self::WITHDRAWN, self::REJECTED_FINAL => true,
            default => false,
        };
    }
}
