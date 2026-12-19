<?php

namespace App\Workflow;

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who holds a case now (Kyle, 2026-11-24): the ACTIVE assignments for the work
 * of the current stage, with name and role, so a case in parallel review lists
 * both the Technocrat and the Cost and Budgeting officer. Without one, the
 * stage owner (cases.current_holder_role, or the status's owner when that is
 * null); a closed, withdrawn or finally rejected case has no holder.
 *
 * "For the work of the current stage" because an assignment stays active after
 * its desk is done (CaseAssignment rows also give visibility, VisibleToUserScope):
 * the intake assignment stays active through review, and a review assignment
 * stays active once its track is decided. So:
 *   SUBMITTED  intake (the registry pool, or the accepting user)
 *   IN_REVIEW  technical while the technical track is open, funding while the funding track is open
 *   WITH_LEGAL legal
 * Other stages are held by a desk, not an assignment: their owner role.
 *
 * Display only (staff pages). Reads $case->assignments when loaded (eager load
 * assignments.user to keep a list at one query), else queries.
 */
final class CaseHolders
{
    /** Status => the owner shown when no assignment holds it (current_holder_role is null for these). */
    private const STATUS_OWNERS = [
        'IN_REVIEW' => 'cmo',      // both tracks done: the CMO prepares the file
        'RETURNED_TO_CMO' => 'cmo',
    ];

    private const NO_HOLDER = [CaseStatus::CLOSED, CaseStatus::WITHDRAWN, CaseStatus::REJECTED_FINAL, CaseStatus::DRAFT, CaseStatus::RETRACTED];

    /** @return list<array{role: string, label: string, name: string|null}> */
    public static function for(ProcurementCase $case): array
    {
        if (in_array($case->status, self::NO_HOLDER, true)) {
            return [];
        }

        $purposes = self::purposes($case);
        $active = self::activeAssignments($case)
            ->filter(fn (CaseAssignment $a) => in_array($a->purpose, $purposes, true));

        // Kyle, 2026-12-03 (Group C): the holder is the UNIT ("Technocrats, CAB"), never a
        // named officer: one entry per unit, whoever of its members are assigned.
        $holders = $active
            ->sortBy(fn (CaseAssignment $a) => [array_search($a->purpose, $purposes, true), $a->getKey()])
            ->map(fn (CaseAssignment $a) => ['role' => $a->role, 'label' => self::unitLabel($a->role), 'name' => null])
            ->unique('label')
            ->values()->all();

        if ($holders !== []) {
            return $holders;
        }

        $owner = $case->current_holder_role ?? self::STATUS_OWNERS[$case->status->value] ?? null;

        return $owner === null ? [] : [['role' => $owner, 'label' => self::unitLabel($owner), 'name' => null]];
    }

    /** "Technocrats, CAB" (Kyle, 2026-12-03: units, no names); null without a holder. */
    public static function label(ProcurementCase $case): ?string
    {
        $parts = array_map(
            fn (array $h) => $h['name'] === null ? $h['label'] : "{$h['label']} ({$h['name']})",
            self::for($case),
        );

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Kyle, 2026-12-03 (Group C): the unit a role belongs to, as staff see it. A display
     * label only (never a check). DID and CFDD technocrats are one Technocrats unit (Q7).
     */
    public static function unitLabel(string $role): string
    {
        return match ($role) {
            Role::CmoRegistry->value, Role::Cmo->value => StageWording::CMO_OFFICE,
            Role::Technocrat->value => StageWording::TECHNOCRATS,
            Role::CabOfficer->value => StageWording::CAB,
            Role::LegalOfficer->value => StageWording::LEGAL_UNIT,
            Role::PsOffice->value => StageWording::PS_OFFICE,
            Role::VendorApplicant->value => 'Vendor',
            default => self::roleLabel($role),
        };
    }

    public static function roleLabel(string $role): string
    {
        return Role::tryFrom($role)?->label() ?? Str::headline($role);
    }

    /**
     * The assignment purposes that work a stage, in display order, regardless of
     * track decisions (FileTracking reads it for past stages).
     *
     * @return list<string>
     */
    public static function stagePurposes(CaseStatus $status): array
    {
        return match ($status) {
            CaseStatus::SUBMITTED => ['intake'],
            CaseStatus::IN_REVIEW => ['technical', 'funding'],
            CaseStatus::WITH_LEGAL => ['legal'],
            default => [],
        };
    }

    /**
     * Kyle, 2026-12-04: the desk role that holds a stage no assignment works
     * (stagePurposes() is empty), e.g. ps_office for WITH_PS: the holderRole the
     * transition rules into $status write to cases.current_holder_role. Null for
     * a stage worked by assignments, or when the rules give none or disagree.
     */
    public static function stageOwnerRole(CaseStatus $status): ?string
    {
        if (self::stagePurposes($status) !== []) {
            return null;
        }

        $roles = array_values(array_unique(array_filter(array_map(
            fn (TransitionRule $rule) => $rule->to === $status && $rule->isEnabled() ? $rule->holderRole : null,
            TransitionRules::all(),
        ))));

        return count($roles) === 1 ? $roles[0] : null;
    }

    /** @return list<string> the assignment purposes that hold the case at its current stage, in display order */
    private static function purposes(ProcurementCase $case): array
    {
        return match ($case->status) {
            CaseStatus::SUBMITTED => ['intake'],
            // A track is held until decided: technical once Favourable or Not favourable,
            // funding once Confirmed (Not confirmed keeps it with Cost and Budgeting).
            CaseStatus::IN_REVIEW => array_values(array_filter([
                in_array($case->technical_track, [TrackStatus::FAVOURABLE, TrackStatus::NOT_FAVOURABLE], true) ? null : 'technical',
                $case->funding_track === TrackStatus::CONFIRMED ? null : 'funding',
            ])),
            CaseStatus::WITH_LEGAL => ['legal'],
            default => [],
        };
    }

    /** @return Collection<int, CaseAssignment> */
    private static function activeAssignments(ProcurementCase $case): Collection
    {
        $rows = $case->relationLoaded('assignments')
            ? $case->assignments
            : $case->assignments()->with('user:id,name')->get();

        return $rows->filter(fn (CaseAssignment $a) => $a->completed_at === null && $a->cancelled_at === null)->values();
    }
}
