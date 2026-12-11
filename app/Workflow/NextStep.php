<?php

namespace App\Workflow;

use App\Enums\CaseStatus as S;
use App\Enums\Permission;
use App\Enums\ReviewDesk;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Queries\QueryAccess;
use App\Queries\QueryView;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\Actions\RecordLegalDecision;
use App\Workflow\Actions\RouteReturnedCase;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * NEXT-STEP-1: the Next Step card's DTO for one staff user on one case: where
 * the file is, who holds it and since when, what happens next, what is still
 * missing, and the actions this user may take now.
 *
 * Nothing here decides what is allowed. Each action's permission comes from
 * its rule in TransitionRules and is checked through CasePolicy::act; the
 * extra checks are the actions' own (RecordLegalDecision::isAssigned,
 * TrackCalculator::canRecordReview, RouteReturnedCase::destinationsFor), and
 * the In Review checklist is TransitionRules::gateMissing. Wording is in
 * StageWording. No deadlines, no lateness: plain dates only.
 *
 * Staff only (built for the staff case page, which vendors cannot open).
 */
final class NextStep
{
    public const TIMEZONE = 'America/Port_of_Spain';

    private string $vendor;

    private string $reference;

    private function __construct(private readonly ProcurementCase $case, private readonly User $user)
    {
        $this->vendor = (string) ($case->organisation?->name ?? 'the vendor');
        $this->reference = self::subject($case);
    }

    /**
     * Kyle, 2026-11-26: how the case is named in the step titles: drug, DIN and
     * reference ("Paracetamol 500 mg – DIN 02345678 – NR-2026-000012"), each
     * part only when known; "this case" with none.
     */
    public static function subject(ProcurementCase $case): string
    {
        $case->loadMissing('requisition:id,case_id,item_description,din');
        $drug = trim((string) $case->requisition?->item_description);
        $din = trim((string) $case->requisition?->din);
        $parts = array_filter([
            $drug !== '' ? mb_strimwidth($drug, 0, 80, '…') : null,
            $din !== '' ? 'DIN '.$din : null,
            $case->reference_no,
        ]);

        return $parts === [] ? 'this case' : implode(' – ', $parts);
    }

    /** @return array<string, mixed> */
    public static function for(ProcurementCase $case, User $user): array
    {
        $case->loadMissing('organisation:id,name');

        return (new self($case, $user))->build();
    }

    /**
     * OVERNIGHT-2 (C2): the checklist alone (every item, whoever asks) (the In Review gate items, each
     * with done, state, holder and people), for the dashboard's Gate Tracker.
     * The same code as the card, so the two never disagree.
     *
     * @return list<array<string, mixed>>
     */
    public static function checklistFor(ProcurementCase $case, User $user): array
    {
        $case->loadMissing('organisation:id,name');

        return (new self($case, $user))->checklist();
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $status = $this->case->status;
        $words = StageWording::for($status, $this->vendor);
        $checklist = $this->checklist();
        $actions = $this->actions($checklist);
        $since = $this->since();

        // Kyle, 2026-11-26: a Technocrat or CAB officer sees only their own desk in review.
        $desks = ViewerScope::desks($this->user);
        $holder = $words['holder'];
        // Kyle, 2026-12-03 (Group C): a case is with a unit, never a named officer, so no names.
        $assigned = [];
        $instruction = $this->instruction($words['instruction']);
        if ($status === S::IN_REVIEW && $desks !== null && $desks !== []) {
            $holder = implode(' and ', array_map(fn (ReviewDesk $d) => $d === ReviewDesk::Technical ? StageWording::TECHNOCRATS : StageWording::CAB, $desks));
            $instruction = implode(' ', array_map(fn (ReviewDesk $d) => $d === ReviewDesk::Technical
                ? 'The Technocrats consider the request.'
                : 'CAB confirms funding. The figures are at the top of Request Details.', $desks));
        }

        return [
            'stage' => $words['stage'],
            'holder' => $holder,
            'assigned' => $assigned,
            'since' => $since?->toDateString(),
            'since_label' => $since?->format('j M Y'),
            'instruction' => $instruction,
            // Kyle, 2026-11-26: only the items this user is concerned with (all for the CMO's Office and the PS Office).
            'checklist' => $this->visible($checklist),
            'actions' => $actions,
            // OVERNIGHT-2 (D4): open queries, an overlay on the stage (they block no transition).
            'queries' => QueryView::forCard($this->case, $this->user),
        ];
    }

    private function instruction(string $default): string
    {
        if ($this->case->status === S::CMO_INTAKE && ShortProcess::on()) {
            return str_replace(StageWording::VENDOR, $this->vendor, StageWording::SHORT_INTAKE);
        }
        if ($this->case->status !== S::RETURNED_TO_CMO) {
            return $default;
        }

        $row = RouteReturnedCase::latestReturn($this->case);
        $text = StageWording::RETURNED_BY[$row?->from_status?->value] ?? null;

        return $text === null ? $default : str_replace('{kind}', $row?->return_kind?->queryLabel() ?? 'query', $text);
    }

    /** The day the case arrived at its current status (Port of Spain). */
    private function since(): ?CarbonInterface
    {
        $at = CaseTransition::query()
            ->where('case_id', $this->case->getKey())
            ->where('to_status', $this->case->status->value)
            ->orderByDesc('id')
            ->value('created_at') ?? $this->case->latestSubmittedAt();

        if ($at === null) {
            return null;
        }

        return ($at instanceof CarbonInterface ? CarbonImmutable::instance($at) : CarbonImmutable::parse($at, 'UTC'))
            ->utc()->setTimezone(self::TIMEZONE);
    }

    // Checklist -----------------------------------------------------------------

    /**
     * The checklist items this user sees: every item for the CMO's Office and
     * the PS Office; a reviewer sees their own desk's item only; others none.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function visible(array $items): array
    {
        $desks = ViewerScope::desks($this->user);
        if ($desks === null) {
            return $items;
        }
        $keys = array_map(fn (ReviewDesk $d) => $d->value, $desks);

        return array_values(array_filter($items, fn (array $item) => in_array($item['key'], $keys, true)));
    }

    /** @return list<array<string, mixed>> */
    private function checklist(): array
    {
        $status = $this->case->status;
        $items = [];

        if (in_array($status, RecordHardcopy::STATUSES, true)) {
            $items[] = $this->hardcopyItem();
        }

        if ($status === S::IN_REVIEW) {
            $missing = TransitionRules::gateMissing($this->case);
            foreach ([ReviewDesk::Technical, ReviewDesk::Funding] as $desk) {
                $track = $this->case->{$desk->track()};
                $outcome = TrackCalculator::latestOutcome($this->case, $desk);
                $items[] = [
                    'key' => $desk->value,
                    'label' => $desk === ReviewDesk::Technical ? 'Technical Consideration' : 'Funding',
                    'done' => ! in_array($desk->value, $missing, true),
                    // Kyle, 2026-11-26: the desk finished once an officer recorded an outcome (a green tick),
                    // whatever the outcome; the state names it ("Availability of Funds", "Virement Required").
                    'finished' => $outcome !== null || ! in_array($desk->value, $missing, true),
                    'state' => $outcome?->label() ?? $track?->label() ?? 'Not started',
                    'holder' => $desk === ReviewDesk::Technical ? StageWording::TECHNOCRATS : StageWording::CAB,
                    'people' => [], // Kyle, 2026-12-03: the unit, not named officers
                    'hardcopy_form' => null,
                ];
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function hardcopyItem(): array
    {
        $received = $this->case->hardcopyReceived();
        $by = $received ? User::query()->whereKey($this->case->hardcopy_received_by)->value('name') : null;
        $on = $received ? $this->case->hardcopy_received_on->format('j M Y') : null;
        $canRecord = ! $received && Gate::forUser($this->user)->allows('act', [$this->case, Permission::HardcopyConfirm->value]);

        return [
            'key' => 'hardcopy',
            'label' => 'Hardcopy Received',
            'done' => $received,
            'finished' => $received,
            'state' => $received ? 'Received on '.$on.($by ? ' by '.$by : '') : 'Not received yet',
            'holder' => StageWording::CMO_OFFICE,
            'people' => [],
            // The inline Date Received and Save, only for a user who may record it now.
            'hardcopy_form' => $canRecord ? [
                'today' => CarbonImmutable::now(self::TIMEZONE)->toDateString(),
                'earliest' => null, // Kyle, 2026-12-07: any past date
            ] : null,
        ];
    }

    // Actions -------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $checklist
     * @return list<array<string, mixed>>
     */
    private function actions(array $checklist): array
    {
        $r = $this->reference;

        // Kyle, 2026-12-10: in the short process the CMO answers from the end of the page (CaseFlow), not from here.
        if ($this->case->status === S::CMO_INTAKE && ShortProcess::on()) {
            return [];
        }

        $actions = match ($this->case->status) {
            // Kyle, 2026-12-03 (Group D1): intake is automatic on submit, so SUBMITTED has no action.
            S::CMO_INTAKE => [$this->transition('forward_for_review', S::IN_REVIEW, null, StageWording::TECHNOCRATS_AND_CAB,
                "Send {$r} to the Technocrats and CAB?",
                // Kyle, 2026-11-26: no choosing; it goes to both desks.
                'It goes to the Technocrats, who consider the request, and to CAB, who confirm funding, at the same time. The case moves to In Review.')],
            S::IN_REVIEW => [
                ...$this->reviewActions(),
                // Kyle, 2026-12-03 (Group D2): one step once the gate passes (was Mark Ready for File, then Prepare File).
                $this->transition('prepare_file', S::READY_FOR_FILE, 'Create File Number', null,
                    "Create the file number for {$r}",
                    "Technical consideration and funding are done. Check the file number and save it. The case moves to File Prepared and stays with the CMO's Office.",
                    blocked: $this->gateBlocked($checklist)),
            ],
            S::READY_FOR_FILE => [$this->transition('prepare_file', S::FILE_PREPARED, 'Create File Number', null,
                "Create the file number for {$r}",
                "Check the file number and save it. The case moves to File Prepared and stays with the CMO's Office.")],
            S::FILE_PREPARED => [$this->transition('send_to_legal', S::WITH_LEGAL, null, StageWording::LEGAL_UNIT,
                "Send {$r} to the Legal Unit?",
                'Everyone in the Legal Unit sees it and the case moves to With Legal. It stays with the Legal Unit until one of them records a decision.')],
            S::WITH_LEGAL => [$this->legalDecision()],
            S::WITH_PS => [$this->transition('ps_decision', S::NON_OBJECTION_GRANTED, 'Record PS Decision', null,
                "Record the PS decision for {$r}",
                "Grant non-objection, and the file goes back to the CMO's Office for the letter. Or return it to the CMO's Office with a query.")],
            S::NON_OBJECTION_GRANTED => [$this->transition('issue_letter', S::LETTER_ISSUED, 'Issue Letter to '.$this->vendor, $this->vendor,
                'Issue the letter to '.$this->vendor.'?',
                'Send the signed letter to '.$this->vendor.' by email and hardcopy yourself, then record the dates here. The case moves to Letter Issued.')],
            S::LETTER_ISSUED => [$this->transition('close_case', S::CLOSED, 'Close Case', null,
                "Close {$r}?",
                'A closed case is read-only. It cannot be reopened.')],
            S::RETURNED_TO_CMO => $this->routeActions(),
            default => [],
        };

        $actions = array_values(array_filter($actions));

        // ONE primary: the suggested route on a returned case, else the first one this user can take now.
        $primary = null;
        foreach ($actions as $i => $action) {
            if ($action['enabled'] && ($primary === null || ($action['suggested'] ?? false))) {
                $primary = $i;
            }
        }
        $primary ??= $actions === [] ? null : 0;

        $actions = array_map(function (array $a, int $i) use ($primary) {
            unset($a['suggested']);

            return [...$a, 'primary' => $i === $primary];
        }, $actions, array_keys($actions));

        // Kyle, 2026-12-03 (D3): the CMO may query the vendor from here (never the primary step).
        $vendorQuery = $this->vendorQueryAction();

        return $vendorQuery === null ? $actions : [$vendorQuery, ...$actions];
    }

    /**
     * "Query the Vendor": opens the Queries tab, where the query is written.
     * Shown when this user may raise a query on a route to a vendor role now
     * (the CMO's desk; QueryAccess::raisableRoutes decides).
     *
     * @return array<string, mixed>|null
     */
    private function vendorQueryAction(): ?array
    {
        if (! QueryAccess::isCmoDesk($this->user)) {
            return null;
        }

        $toVendor = QueryAccess::raisableRoutes($this->user, $this->case)
            ->contains(fn ($route) => QueryAccess::isVendorRole($route->to_role));

        return $toVendor ? [
            ...$this->action('raise_vendor_query', 'Query the Vendor', $this->vendor, 'Query '.$this->vendor, 'Write the query on the Queries tab. It goes to '.$this->vendor.' at once.'),
            'primary' => false,
        ] : null;
    }

    /**
     * An action backed by the rule from the current status to $to: the rule's
     * permission through CasePolicy::act. Null when there is no enabled rule
     * or the user may not act (they see the holder and instruction only).
     *
     * @return array<string, mixed>|null
     */
    private function transition(string $key, S $to, ?string $label, ?string $destination, string $title, string $body, ?string $blocked = null): ?array
    {
        $rule = TransitionRules::find($this->case->status, $to);
        if ($rule === null || ! Gate::forUser($this->user)->allows('act', [$this->case, $rule->permission])) {
            return null;
        }

        return $this->action($key, $label ?? 'Send to '.$destination, $destination, $title, $body, $blocked);
    }

    /** @return array<string, mixed> */
    private function action(string $key, string $label, ?string $destination, string $title, string $body, ?string $blocked = null): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'destination' => $destination,
            'enabled' => $blocked === null,
            'disabled_reason' => $blocked,
            'route' => null,
            'confirm' => ['title' => $title, 'body' => $body, 'button' => $label],
        ];
    }

    /** T4: blocked until the gate passes; the reason names who holds each missing item (never the hardcopy). */
    private function gateBlocked(array $checklist): ?string
    {
        $missing = array_filter($checklist, fn (array $item) => $item['key'] !== 'hardcopy' && ! $item['done']);
        if ($missing === []) {
            return null;
        }

        return 'Waiting on: '.implode('; ', array_map(
            fn (array $item) => $item['label'].' ('.$item['holder'].($item['people'] !== [] ? ': '.implode(', ', $item['people']) : '').')',
            $missing,
        )).'.';
    }

    /** A reviewer's own desk (TrackCalculator::canRecordReview). Not a transition. @return list<array<string, mixed>> */
    private function reviewActions(): array
    {
        $actions = [];
        foreach ([ReviewDesk::Technical, ReviewDesk::Funding] as $desk) {
            if (TrackCalculator::canRecordReview($this->case, $this->user, $desk)) {
                $label = $desk === ReviewDesk::Technical ? 'Record Technical Consideration' : 'Record Funding Confirmation';
                $actions[] = $this->action('record_'.$desk->value, $label, null, $label,
                    "Record your outcome for {$this->reference}. You can change it until the CMO's Office creates the file number.");
            }
        }

        return $actions;
    }

    /** T7/T8: legal.confirm and an active Legal assignment (RecordLegalDecision::isAssigned). @return array<string, mixed>|null */
    private function legalDecision(): ?array
    {
        $action = $this->transition('legal_decision', S::WITH_PS, 'Record Legal Decision', null,
            "Record the Legal decision for {$this->reference}",
            "Confirm the contract, and the file goes to the PS Office. Or return it to the CMO's Office with a query.");

        return $action !== null && RecordLegalDecision::isAssigned($this->case, $this->user) ? $action : null;
    }

    /** T11, T12, T17: only the destinations the rules allow from this return, and this user's permission. @return list<array<string, mixed>> */
    private function routeActions(): array
    {
        $suggested = RouteReturnedCase::suggested($this->case);
        $actions = [];

        foreach (RouteReturnedCase::destinationsFor($this->case, $this->user) as $destination) {
            $name = StageWording::ROUTE_DESTINATIONS[$destination];
            $blocked = $destination === RouteReturnedCase::LEGAL && RouteReturnedCase::activeLegalCount($this->case) === 0
                ? RouteReturnedCase::NO_LEGAL_OFFICER.'.'
                : null;
            $body = match ($destination) {
                RouteReturnedCase::TECHNOCRATS => 'The case returns to In Review. The technical review restarts with the Technocrats; funding and hardcopy stay as recorded.',
                RouteReturnedCase::LEGAL => 'The case goes back to With Legal, to the Legal Unit.',
                RouteReturnedCase::PS => 'The case goes back to the PS Office for a decision.',
            };

            $actions[] = [
                ...$this->action('route_'.$destination, 'Send to '.$name, $name, "Send {$this->reference} to the {$name}?", $body, $blocked),
                'route' => $destination,
                'suggested' => $destination === $suggested,
            ];
        }

        return $actions;
    }
}
