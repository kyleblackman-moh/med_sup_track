<?php

namespace App\Http\Resources\Cases;

use App\Enums\Role;
use App\Models\ProcurementCase;
use App\Submissions\ExpiryRisk;
use App\Submissions\ProcurementTypeProfile;
use App\Workflow\ActionOwner;
use App\Workflow\CaseHolders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * One row of the staff case list (slice 9a), built field by field. Expects
 * organisation, procurementType and requisition to be eager loaded.
 */
final class StaffCaseSummary
{
    public const TIMEZONE = 'America/Port_of_Spain';

    /**
     * What a list eager loads, so a row never costs a query of its own.
     *
     * @return array<int|string, mixed>
     */
    public static function relations(): array
    {
        return [
            'organisation:id,name,short_name', 'procurementType:id,name,code',
            'requisition:id,case_id,item_description,'.implode(',', ExpiryRisk::REQUISITION_COLUMNS),
            'stockExpiries:'.implode(',', ExpiryRisk::BATCH_COLUMNS),
            // The current holders (CaseHolders).
            'assignments' => fn ($q) => $q->whereNull('completed_at')->whereNull('cancelled_at'),
            'assignments.user:id,name',
        ];
    }

    public static function fields(ProcurementCase $case, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        // Kyle, 2026-12-04: age counts from the latest submission (resubmitted_at after a retraction).
        $submitted = $case->latestSubmittedAt()?->copy()->setTimezone(self::TIMEZONE);

        return [
            'id' => $case->id,
            'reference_no' => $case->reference_no,
            // Kyle, 2026-12-09: the case page's address key (drug name, then the id).
            'url_key' => $case->caseUrlKey(),
            'organisation' => $case->organisation?->name,
            'procurement_type' => $case->procurementType?->name,
            'type_tone' => ProcurementTypeProfile::tone($case->procurementType?->code), // Kyle, 2026-12-09
            // Kyle, 2026-12-08 (his spec): an Ad Hoc emergency reads as a red type badge in the list.
            // Kyle, 2026-12-14: also when Tender Unable to Supply is ticked with it.
            'emergency' => ProcurementTypeProfile::isEmergency($case->procurementType?->code),
            'item_description' => $case->requisition?->item_description !== null
                ? Str::limit($case->requisition->item_description, 80)
                : null,
            'status' => $case->status->value,
            'resubmitted' => $case->resubmitted_at !== null,
            // Kyle, 2026-12-08: Critical, Vital or Essential, set by the CMO (staff only; null until set).
            'priority' => $case->priority?->toArray(),
            // Kyle, 2026-11-26: the pill names who acts next (ActionOwner), not the stage.
            ...self::pill(ActionOwner::staff($case)),
            // Kyle, 2026-11-24: every active assignment for the current stage (both desks in review), else the stage owner.
            'holder_label' => CaseHolders::label($case),
            'holders' => CaseHolders::for($case),
            'submitted_at' => $case->submitted_at?->copy()->utc()->toIso8601ZuluString(),
            // Calendar days in Port of Spain. Display only: no thresholds, no SLA meaning.
            'days_since_submitted' => $submitted ? (int) $submitted->startOfDay()->diffInDays($today) : null,
            // Kyle, 2026-11-23: stock may expire before use (ExpiryRisk::flag); null when nothing to flag.
            // Only when the list eager loaded the batches, so a row never costs a query per case.
            'expiry_flag' => $case->relationLoaded('stockExpiries') ? ExpiryRisk::flag($case) : null,
        ];
    }

    /**
     * @param  array{label: string, tone: string}  $owner
     * @return array{status_label: string, status_tone: string}
     */
    public static function pill(array $owner): array
    {
        return ['status_label' => $owner['label'], 'status_tone' => $owner['tone']];
    }

    public static function holderLabel(?string $role): ?string
    {
        if ($role === null) {
            return null;
        }

        return Role::tryFrom($role)?->label() ?? Str::headline($role);
    }
}
