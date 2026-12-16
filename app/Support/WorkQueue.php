<?php

namespace App\Support;

use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\ReviewDesk;
use App\Enums\TrackStatus;
use App\Http\Resources\Cases\StaffCaseSummary;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Policies\CaseAccess;
use App\Queries\QueryAccess;
use App\Queries\QueryInbox;
use App\Submissions\ExpiryRisk;
use App\Workflow\ActionOwner;
use App\Workflow\Actions\RecordLegalDecision;
use App\Workflow\Actions\RouteReturnedCase;
use App\Workflow\ShortProcess;
use App\Workflow\TrackCalculator;
use App\Workflow\TransitionRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * "To Do" (was "Needs my action") for the dashboard (spec 12.2 A). Each item is one
 * case and one step the user may take on it NOW: the same permission and
 * CasePolicy::act check the action routes use. Display only: the row links to
 * the case page, where the action itself is authorised again.
 */
final class WorkQueue
{
    /** Hard cap on candidate cases, so the dashboard stays fast. */
    public const MAX_CASES = 300;

    /**
     * Kyle, 2026-11-26: To Do groups the tasks under who acts on them, in this
     * order. "vendor" is never a staff task (vendors land on their Requests
     * list); its heading names the vendor organisation, never a fixed name.
     */
    public const DESKS = [
        'cmo' => ActionOwner::CMO,
        'technocrats' => ActionOwner::TECHNOCRATS,
        'cab' => ActionOwner::CAB,
        'legal' => ActionOwner::LEGAL,
        'ps' => ActionOwner::PS,
    ];

    /** The desk of each step; query_answer goes to the answering user's own desk (deskOf). */
    private const STEP_DESK = [
        'technical' => 'technocrats',
        'funding' => 'cab',
        'legal_decision' => 'legal',
        'ps_decision' => 'ps',
    ];

    /**
     * The desk a query answer belongs to: the user's own desk, from the
     * permissions of their decision steps (display only; never a role name).
     * Everything else is the CMO's Office.
     */
    private static function deskOf(string $step, User $user): string
    {
        if (isset(self::STEP_DESK[$step])) {
            return self::STEP_DESK[$step];
        }
        if ($step !== 'query_answer') {
            return 'cmo';
        }

        return match (true) {
            $user->can(Permission::NonObjectionGrant->value) => 'ps',
            $user->can(Permission::LegalConfirm->value) => 'legal',
            $user->can(ReviewDesk::Funding->permission()->value) => 'cab',
            $user->can(ReviewDesk::Technical->permission()->value) => 'technocrats',
            default => 'cmo',
        };
    }

    /**
     * key => [group label, button text, permissions (holding any one makes it a candidate), statuses, waiting measured from].
     * 'status' = when the case entered its current status; 'submitted' = submission.
     * Statuses and permissions come from the action classes and TransitionRules
     * where those define them, so the queue cannot drift from the actions.
     *
     * @return array<string, array{0: string, 1: string, 2: list<Permission>, 3: list<CaseStatus>, 4: string}>
     */
    private static function steps(): array
    {
        return [
            // Kyle, 2026-12-03 (Group D): no intake step (automatic on submit); one "Create File Number"
            // step once the gate passes (was Mark Ready for File, then Prepare File).
            // Kyle, 2026-12-07: no Hardcopy Pending step; the hardcopy is recorded in Next Step only.
            // Kyle, 2026-12-10: in the short process the CMO reads the case and answers the vendor.
            'forward' => ShortProcess::on()
                ? ['Requests to Review', 'Review Request', [Permission::LetterIssue], [CaseStatus::CMO_INTAKE], 'status']
                : ['To Forward for Review', 'Forward for Review', [Permission::CaseRouteToReview], [CaseStatus::CMO_INTAKE], 'status'],
            'gate' => ['File Numbers to Create', 'Create File Number', [Permission::FilePrepare], [CaseStatus::IN_REVIEW, CaseStatus::READY_FOR_FILE], 'status'],
            'legal' => ['To Send to Legal', 'Send to Legal Unit', [Permission::FilePrepare], [CaseStatus::FILE_PREPARED], 'status'],
            // Any permission of a routing rule out of RETURNED_TO_CMO; canRoute() decides per case.
            'returned' => ['Returned to CMO', 'Route Onward', self::routePermissions(), [CaseStatus::RETURNED_TO_CMO], 'status'],
            'letter' => ['Letters to Draft', 'Issue Letter', [Permission::LetterIssue], [CaseStatus::NON_OBJECTION_GRANTED], 'status'],
            'close' => ['To Close', 'Confirm Dispatch and Close', [Permission::LetterIssue], [CaseStatus::LETTER_ISSUED], 'status'],
            // Assigned reviewers (TrackCalculator::canRecordReview), only until they record an outcome.
            'technical' => ['Technical Reviews', 'Record Technical Review', [ReviewDesk::Technical->permission()], [CaseStatus::IN_REVIEW], 'status'],
            'funding' => ['Funding Confirmations', 'Record Funding Outcome', [ReviewDesk::Funding->permission()], [CaseStatus::IN_REVIEW], 'status'],
            // The assigned Legal officer (RecordLegalDecision::isAssigned).
            'legal_decision' => ['Contract Decisions', 'Record Legal Decision', [Permission::LegalConfirm], [CaseStatus::WITH_LEGAL], 'status'],
            'ps_decision' => ['Non-Objection Decisions', 'Record PS Decision', [Permission::NonObjectionGrant], [CaseStatus::WITH_PS], 'status'],
        ];
    }

    /** @return list<Permission> */
    private static function routePermissions(): array
    {
        return collect(RouteReturnedCase::DESTINATIONS)
            ->map(fn (string $d) => Permission::from(RouteReturnedCase::rule($d)->permission))
            ->unique()->values()->all();
    }

    /** Does the user hold any of the step's permissions? */
    private static function holdsAny(User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($user->can($permission->value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The statuses where this user has queue steps: their "desk" on the
     * dashboard's stage rail. Empty for vendors and users with no queue.
     *
     * @return list<CaseStatus>
     */
    public static function deskStatuses(?User $user): array
    {
        if (! self::appliesTo($user)) {
            return [];
        }

        return collect(self::steps())
            ->filter(fn (array $step) => self::holdsAny($user, $step[2]))
            ->flatMap(fn (array $step) => $step[3])
            ->unique(fn (CaseStatus $s) => $s->value)
            ->values()
            ->all();
    }

    /** Does the user hold any queue permission? Vendors never get a queue. */
    public static function appliesTo(?User $user): bool
    {
        if ($user === null || $user->isVendor()) {
            return false;
        }

        foreach (self::steps() as [, , $permissions]) {
            if (self::holdsAny($user, $permissions)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{groups: list<array{key: string, label: string, count: int}>, items: list<array<string, mixed>>, truncated: bool}|null */
    public static function for(?User $user): ?array
    {
        if (! self::appliesTo($user)) {
            return null;
        }

        $steps = array_filter(self::steps(), fn (array $step) => self::holdsAny($user, $step[2]));
        $statuses = collect($steps)->flatMap(fn (array $step) => array_map(fn (CaseStatus $s) => $s->value, $step[3]))->unique()->values()->all();

        // Visible cases only: ProcurementCase's global scope applies for the signed-in user.
        // select() first: after withOpenVendorQuery it would drop the flag, and every row would ask for it again.
        $cases = ActionOwner::withOpenVendorQuery(ProcurementCase::query()->select('cases.*'))
            ->with(['organisation:id,name,short_name', 'requisition:id,case_id,item_description,'.implode(',', ExpiryRisk::REQUISITION_COLUMNS), 'stockExpiries:'.implode(',', ExpiryRisk::BATCH_COLUMNS)])
            ->whereIn('cases.status', $statuses)
            // Without case.view_all an action needs an active assignment (CasePolicy::act), so finished work never fills the cap.
            ->when(! $user->can(Permission::CaseViewAll->value), fn ($q) => $q->whereIn('cases.id', CaseAccess::activeAssignments($user)->select('case_id')))
            ->addSelect(['entered_status_at' => CaseTransition::query()
                ->selectRaw('MAX(case_transitions.created_at)')
                ->whereColumn('case_transitions.case_id', 'cases.id')
                ->whereColumn('case_transitions.to_status', 'cases.status')])
            ->withCount(['sends as waiting_sends' => fn ($q) => $q->withoutGlobalScopes()->waiting()])
            ->orderByDesc('cases.submitted_at') // Kyle, 2026-11-26: the cap keeps the most recent.
            ->limit(self::MAX_CASES + 1)
            ->get();

        $truncated = $cases->count() > self::MAX_CASES;
        $today = CarbonImmutable::now(StaffCaseSummary::TIMEZONE)->startOfDay();
        $gate = Gate::forUser($user);
        self::loadChecks($cases, $steps, $user);
        $items = [];

        foreach ($cases->take(self::MAX_CASES) as $case) {
            foreach ($steps as $key => [, $action, $permissions, $stepStatuses, $from]) {
                if (! in_array($case->status, $stepStatuses, true) || ! self::stepApplies($key, $case)) {
                    continue;
                }
                // The same checks the case page uses for the action: CasePolicy::act,
                // plus the action's own predicate where it has one.
                $allowed = match ($key) {
                    'returned' => RouteReturnedCase::canRoute($case, $user),
                    'technical' => self::reviewPending($case, $user, ReviewDesk::Technical),
                    'funding' => self::reviewPending($case, $user, ReviewDesk::Funding),
                    'legal_decision' => $gate->allows('act', [$case, $permissions[0]->value])
                        && RecordLegalDecision::isAssigned($case, $user),
                    default => $gate->allows('act', [$case, $permissions[0]->value]),
                };
                if (! $allowed) {
                    continue;
                }

                // Kyle, 2026-12-04: the clock counts from the latest submission (a retraction starts a new round).
                $since = $from === 'submitted' ? $case->latestSubmittedAt() : ($case->entered_status_at ?? $case->latestSubmittedAt());
                $since = $since !== null ? CarbonImmutable::parse($since)->utc() : null;

                $items[] = [
                    'id' => "{$case->id}:{$key}",
                    'case_id' => $case->id,
                    'step' => $key,
                    'action' => $action,
                    'reference_no' => $case->reference_no,
                    'item_description' => $case->requisition?->item_description !== null
                        ? Str::limit($case->requisition->item_description, 80)
                        : null,
                    'organisation' => $case->organisation?->name,
                    ...StaffCaseSummary::pill(ActionOwner::staff($case)),
                    'waiting_since' => $since?->toIso8601ZuluString(),
                    'days_waiting' => $since !== null
                        ? (int) $since->setTimezone(StaffCaseSummary::TIMEZONE)->startOfDay()->diffInDays($today)
                        : null,
                    // Kyle, 2026-11-23: stock may expire before use (ExpiryRisk::flag); null when nothing to flag.
                    'expiry_flag' => ExpiryRisk::flag($case),
                ];
            }
        }

        // OVERNIGHT-2 (D4): query work, on any open case the user can see.
        array_push($items, ...self::queryItems($user, $today));

        // Kyle, 2026-11-26: most recent first; unknown ages last.
        usort($items, fn (array $a, array $b) => [$a['waiting_since'] === null, $b['waiting_since']] <=> [$b['waiting_since'] === null, $a['waiting_since']]);
        foreach ($items as &$item) {
            $item['desk'] = self::deskOf($item['step'], $user);
            $item['desk_label'] = self::DESKS[$item['desk']];
            // Kyle, 2026-11-26: a reviewer's own task says only their desk ("CAB to Action"), not both.
            if (in_array($item['step'], ['technical', 'funding'], true) && ($item['status_label'] ?? null) === ActionOwner::TECHNOCRATS_AND_CAB) {
                $item['status_label'] = $item['desk_label'];
            }
        }
        unset($item);

        $counts = array_count_values(array_column($items, 'step'));
        $groups = [];
        foreach ($steps as $key => [$label]) {
            $groups[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key] ?? 0];
        }
        foreach (self::QUERY_STEPS as $key => [$label]) {
            if (($counts[$key] ?? 0) > 0 || ($key === 'query_forward' && QueryAccess::isCmoDesk($user))) {
                $groups[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key] ?? 0];
            }
        }

        return ['groups' => $groups, 'items' => $items, 'truncated' => $truncated];
    }

    /** OVERNIGHT-2 (D4): query rows, keyed like the steps: [group label, button text]. */
    public const QUERY_STEPS = [
        'query_forward' => ['Query to Forward', 'Forward Query'],
        'query_answer' => ['Query to Answer', 'Answer Query'],
    ];

    /**
     * One row per case and query step, by the same predicates as the Queries
     * tab and the Next Step card (QueryAccess::forwardable, needsAnswer).
     * Waiting since: the held message (forward) or the last delivered message
     * (answer), oldest first across the case's queries.
     *
     * @return list<array<string, mixed>>
     */
    private static function queryItems(User $user, CarbonImmutable $today): array
    {
        // QUERIES-1: the same rows as the Queries page (QueryInbox), grouped per case
        // and step here; the queue keeps its case-visibility rule (no named officers).
        $due = [];
        foreach (QueryInbox::due($user, includeNamed: false) as ['case' => $case, 'step' => $step, 'since' => $since]) {
            $key = "{$case->id}:{$step}";
            if (isset($due[$key]) && $due[$key]['since'] !== null && ($since === null || $due[$key]['since']->lte($since))) {
                continue;
            }
            $due[$key] = ['case' => $case, 'step' => $step, 'since' => $since];
        }

        return array_values(array_map(fn (array $d) => [
            'id' => "{$d['case']->id}:{$d['step']}",
            'case_id' => $d['case']->id,
            'step' => $d['step'],
            'action' => self::QUERY_STEPS[$d['step']][1],
            'reference_no' => $d['case']->reference_no,
            'item_description' => $d['case']->requisition?->item_description !== null
                ? Str::limit($d['case']->requisition->item_description, 80)
                : null,
            'organisation' => $d['case']->organisation?->name,
            ...StaffCaseSummary::pill(ActionOwner::staff($d['case'])),
            'waiting_since' => $d['since']?->toIso8601ZuluString(),
            'days_waiting' => $d['since'] !== null
                ? (int) $d['since']->setTimezone(StaffCaseSummary::TIMEZONE)->startOfDay()->diffInDays($today)
                : null,
            // The same flag as the case rows (query rows are few: only queries waiting on this user).
            'expiry_flag' => ExpiryRisk::flag($d['case']),
        ], $due));
    }

    /**
     * Kyle, 2026-12-16: what the steps' checks read, loaded for all the cases together (a few queries, however many rows).
     *
     * @param  Collection<int, ProcurementCase>  $cases
     * @param  array<string, array<int, mixed>>  $steps
     */
    private static function loadChecks(Collection $cases, array $steps, User $user): void
    {
        $in = fn (CaseStatus $status) => $cases->filter(fn (ProcurementCase $c) => $c->status === $status);

        CaseAccess::load($user, $cases);
        if (isset($steps['technical'])) {
            TrackCalculator::load($in(CaseStatus::IN_REVIEW), ReviewDesk::Technical);
        }
        if (isset($steps['funding'])) {
            TrackCalculator::load($in(CaseStatus::IN_REVIEW), ReviewDesk::Funding);
        }
        if (isset($steps['legal_decision'])) {
            RecordLegalDecision::loadAssigned($in(CaseStatus::WITH_LEGAL), $user);
        }
        if (isset($steps['returned'])) {
            RouteReturnedCase::loadReturns($in(CaseStatus::RETURNED_TO_CMO));
        }
    }

    /**
     * Review step: the case page's rule (TrackCalculator::canRecordReview, which
     * includes CasePolicy::act), and only while this reviewer has no outcome in
     * their current assignment (TrackCalculator's same-round rule). The case page
     * keeps the form after that so the outcome can be changed; that is not
     * queue work.
     */
    private static function reviewPending(ProcurementCase $case, User $user, ReviewDesk $desk): bool
    {
        // Kyle, 2026-11-26: one officer's outcome completes the desk, so the task leaves every officer's To Do.
        return TrackCalculator::canRecordReview($case, $user, $desk)
            && TrackCalculator::compute($case, $desk) === TrackStatus::PENDING;
    }

    /**
     * Conditions beyond status and permission. Gate: nothing missing, by the one gate definition in TransitionRules.
     */
    private static function stepApplies(string $key, ProcurementCase $case): bool
    {
        return match ($key) {
            // Nothing to do while the letter or query waits to go, or (Kyle, 2026-12-11) in the
            // short process while the vendor has not replied; the reply brings the case back.
            'forward' => ! $case->waiting_sends && ! (ShortProcess::on() && ActionOwner::hasOpenVendorQuery($case)),
            'gate' => $case->status === CaseStatus::READY_FOR_FILE || TransitionRules::gateMissing($case) === [],
            default => true,
        };
    }
}
