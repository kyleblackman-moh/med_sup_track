<?php

namespace App\Workflow\Actions;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Models\CaseAssignment;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Support\Audit;
use App\Workflow\AssignmentRound;
use App\Workflow\CaseTransitionService;
use App\Workflow\EligibleReviewers;
use App\Workflow\Exceptions\GateNotPassed;
use App\Workflow\TransitionRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * T6, FILE_PREPARED -> WITH_LEGAL (slice 10c). Same pattern as ForwardForReview:
 * lock, transition (the T6 guard requires file_no), one active user assignment
 * per member of the Legal Unit, and audit with counts only. Fail closed.
 *
 * Kyle, 2026-12-03 (Group C): the case goes to the Legal UNIT, never to named
 * officers: every active staff user holding legal.confirm is assigned, so each
 * sees it in To Do and is notified. The first decision is final
 * (RecordLegalDecision); its actor is the person on record.
 *
 * Each send starts a new Legal round (cleanup-1): every active Legal assignment
 * is completed first (AssignmentRound, as T11 does for technical rows), so an
 * earlier officer keeps read-only access and only the members assigned now can
 * decide. Technical, funding and registry assignments are left as they are.
 * T12 (RouteReturnedCase) sends the case back without touching assignments.
 */
final class SendToLegal
{
    public const INSTRUCTION_MAX = 500;

    /** case_assignments.purpose for the Legal desk. */
    public const PURPOSE = 'legal';

    public function __construct(
        private readonly CaseTransitionService $transitions,
        private readonly EligibleReviewers $eligible,
    ) {}

    /**
     * case_assignments.role for a Legal officer: the holder role T6 declares
     * (a data label, never an authorisation check).
     */
    public static function assignmentRole(): string
    {
        return (string) TransitionRules::find(CaseStatus::FILE_PREPARED, CaseStatus::WITH_LEGAL)?->holderRole;
    }

    /** @throws ValidationException */
    public function handle(ProcurementCase $case, User $actor, ?string $instruction = null): StepResult
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $case);

        $instruction = $instruction === null || trim($instruction) === '' ? null : trim($instruction);
        if ($instruction !== null && mb_strlen($instruction) > self::INSTRUCTION_MAX) {
            throw ValidationException::withMessages(['instruction' => 'The instruction can be at most '.self::INSTRUCTION_MAX.' characters.']);
        }

        return DB::transaction(function () use ($case, $actor, $gate, $instruction) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            $gate->authorize('act', [$locked, Permission::FilePrepare->value]);

            if ($locked->status !== CaseStatus::FILE_PREPARED) {
                return $this->alreadySent($locked) ?? throw ValidationException::withMessages([
                    'send_to_legal' => 'The case can be sent to Legal only once the file is prepared.',
                ]);
            }

            $chosen = $this->everyone();

            try {
                $this->transitions->transition($locked, CaseStatus::WITH_LEGAL, $actor, $instruction);
            } catch (GateNotPassed $e) {
                throw ValidationException::withMessages([
                    'send_to_legal' => implode('; ', array_map(fn (string $k) => TransitionRules::GUARD_MESSAGES[$k] ?? $k, $e->missing)).'.',
                ]);
            }

            // A new Legal round: close every active Legal row (earlier rounds, and
            // any duplicates), then one fresh row per member of the Legal Unit. Other purposes are never touched.
            AssignmentRound::close($locked, $actor, self::PURPOSE, AssignmentRound::NEW_LEGAL_ROUND);

            foreach ($chosen as $officer) {
                $this->assign($locked, $actor, $officer);
            }

            Audit::record(
                AuditAction::CaseSentToLegal,
                ['type' => 'case', 'id' => $locked->getKey()],
                $locked->getKey(),
                ['legal_officers' => count($chosen), 'instruction_given' => $instruction !== null],
                $actor,
            );

            return StepResult::done($locked->refresh());
        });
    }

    private function alreadySent(ProcurementCase $case): ?StepResult
    {
        $row = CaseTransition::query()->with('actor:id,name')
            ->where('case_id', $case->getKey())
            ->where('from_status', CaseStatus::FILE_PREPARED->value)
            ->where('to_status', CaseStatus::WITH_LEGAL->value)
            ->orderByDesc('id')
            ->first();

        return $row ? StepResult::already($case, $row->actor?->name, $row->created_at) : null;
    }

    /**
     * Every active member of the Legal Unit (legal.confirm), or a message when there is none.
     *
     * @return list<User>
     *
     * @throws ValidationException
     */
    private function everyone(): array
    {
        $ids = array_column($this->eligible->legal(), 'id');
        $members = $ids === [] ? [] : $this->eligible->legalAmong($ids);
        if ($members === []) {
            throw ValidationException::withMessages(['send_to_legal' => 'There is no one in the Legal Unit yet. Ask ICT to give an officer the role.']);
        }

        return array_values($members);
    }

    private function assign(ProcurementCase $case, User $actor, User $officer): void
    {
        $assignment = (new CaseAssignment)->forceFill([
            'case_id' => $case->getKey(),
            'role' => self::assignmentRole(),
            'purpose' => self::PURPOSE,
            'user_id' => $officer->getKey(),
            'assigned_by' => $actor->getKey(),
            'assigned_at' => CarbonImmutable::now('UTC'),
        ]);
        $assignment->save();

        Audit::record(
            AuditAction::CaseAssignmentCreated,
            ['type' => 'case_assignment', 'id' => $assignment->getKey()],
            $case->getKey(),
            ['role' => self::assignmentRole(), 'user_id' => (int) $officer->getKey(), 'purpose' => self::PURPOSE],
            $actor,
        );
    }
}
