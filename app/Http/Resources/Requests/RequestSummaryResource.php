<?php

namespace App\Http\Resources\Requests;

use App\Enums\CaseStatus;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Submissions\ProcurementTypeProfile;
use App\Support\RequestGroups;
use App\Workflow\ActionOwner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Vendor-facing summary of a request. Built field by field: nothing internal
 * (organisation, creator, file number, holder, tracks, hardcopy dates or
 * recorder, raw status) is ever included; hardcopy_due is the vendor's own
 * Hardcopy Due group. Call ->resolve() so there is no "data" wrapper.
 *
 * @property ProcurementCase $resource
 */
class RequestSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::fields($this->resource, $request->user());
    }

    public static function fields(ProcurementCase $case, ?User $user): array
    {
        $type = $case->procurementType;
        $requisition = $case->requisition;

        return [
            'id' => $case->id,
            'reference_no' => $case->reference_no,
            // Kyle, 2026-12-09: the request pages' address key (drug name, then the id).
            'url_key' => ProcurementCase::urlKey((string) $case->id, $requisition?->item_description),
            // Kyle, 2026-11-26: "Vendor to view" while a query to the vendor is open (ActionOwner).
            'status_label' => ($owner = ActionOwner::vendor($case))['label'],
            'status_group' => $case->status->vendorGroup(),
            'status_tone' => $owner['tone'], // UI-4: the pill's tone, decided here
            // Kyle, 2026-12-04: retracted (the page offers Edit and Re-submit) and re-submitted (the badge).
            'retracted' => $case->status === CaseStatus::RETRACTED,
            'resubmitted' => $case->resubmitted_at !== null,
            // Kyle, 2026-12-09: the Hardcopy Due badge, the same rule as the vendor's Hardcopy Due card.
            'hardcopy_due' => RequestGroups::hardcopyDue($case->status, $case->hardcopyReceived()),

            'procurement_type' => [
                'code' => $type->code,
                'name' => $type->name, // "Not selected" for a new draft (V2-1b)
                'category' => $type->category?->value, // null for the tender types and NOT_SELECTED
                // V2-1b: false until the vendor chooses a type (the list shows the label muted).
                'selected' => $type->code !== ProcurementTypeProfile::NOT_SELECTED,
                'tone' => ProcurementTypeProfile::tone($type->code), // Kyle, 2026-12-09
            ],
            'item_description' => $requisition?->item_description,
            'vendor_reference' => $requisition?->vendor_reference,
            'updated_at' => $case->updated_at?->copy()->utc()->toIso8601ZuluString(),
            'can' => [
                // A DRAFT or a RETRACTED case is edited (a retracted one is edited and re-submitted).
                'edit' => self::canEdit($case, $user),
                // LIST-1: only a draft can be deleted; a retracted case never.
                'delete' => $case->status === CaseStatus::DRAFT && self::canEdit($case, $user),
            ],
        ];
    }

    public static function canEdit(ProcurementCase $case, ?User $user): bool
    {
        return $user !== null
            && $case->status->isVendorEditable()
            && Gate::forUser($user)->allows('act', [$case, $case->submitPermission()]);
    }
}
