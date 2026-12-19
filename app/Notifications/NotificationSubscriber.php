<?php

namespace App\Notifications;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\ReviewDesk;
use App\Events\CaseTransitioned;
use App\Events\DocumentQuarantined;
use App\Events\HardcopyRecorded;
use App\Events\LetterReplaced;
use App\Events\PasswordChanged as PasswordChangedEvent;
use App\Events\QueryMessageDelivered;
use App\Events\QueryMessageHeld;
use App\Events\ReviewOutcomeRecorded;
use App\Models\CaseAssignment;
use App\Models\CaseQuery;
use App\Models\CaseTrackEvent;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\User;
use App\Notifications\Cases\CaseAssigned;
use App\Notifications\Cases\CaseRetracted;
use App\Notifications\Cases\CaseSubmitted;
use App\Notifications\Cases\CaseWithdrawn;
use App\Notifications\Cases\FileSentToLegal;
use App\Notifications\Cases\FileSentToPs;
use App\Notifications\Cases\FundingReviewRecorded;
use App\Notifications\Cases\HardcopyReceived;
use App\Notifications\Cases\LegalConfirmed;
use App\Notifications\Cases\NonObjectionGranted;
use App\Notifications\Cases\ReadyToPrepareFile;
use App\Notifications\Cases\ReturnedToCmo;
use App\Notifications\Cases\TechnicalReviewRecorded;
use App\Notifications\Queries\DirectQueryActivity;
use App\Notifications\Queries\ForwardRequired;
use App\Notifications\Queries\ForwardResponse;
use App\Notifications\Queries\QueryAnswered;
use App\Notifications\Queries\QueryRaised;
use App\Notifications\Vendor\VendorApplicationApproved;
use App\Notifications\Vendor\VendorApplicationReceived;
use App\Notifications\Vendor\VendorApplicationRejected;
use App\Notifications\Vendor\VendorApplicationRetracted;
use App\Notifications\Vendor\VendorLetterIssued;
use App\Notifications\Vendor\VendorNotification;
use App\Notifications\Vendor\VendorQueryReceived;
use App\Notifications\Vendor\VendorQueryResponseSent;
use App\Queries\QueryAccess;
use App\Support\Audit;
use App\Workflow\TransitionRules;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * NOTIF-1, NOTIF-2: the ONE listener for notifications. It maps each domain
 * event to a notification class and its recipients; the mapping lives here,
 * in code. Every event it hears is dispatched after its transaction commits,
 * and every notification is also afterCommit, so a rolled-back action sends
 * nothing. Recipients come from NotificationRecipients (permission or
 * assignment, never a role name in code; query recipients from the query's
 * route). Sending never fails or rolls back the action.
 *
 * Vendors receive only the fixed Vendor\* notifications: their application
 * received, a query made visible to them, their own response sent, approved,
 * rejected, retracted, and the letter ready to download. Nothing else.
 */
final class NotificationSubscriber
{
    public function __construct(private readonly NotificationRecipients $recipients) {}

    /** @return array<string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [
            CaseTransitioned::class => 'onTransition',
            'eloquent.created: '.CaseAssignment::class => 'onAssignmentCreated',
            HardcopyRecorded::class => 'onHardcopy',
            ReviewOutcomeRecorded::class => 'onReviewOutcome',
            DocumentQuarantined::class => 'onQuarantine',
            PasswordReset::class => 'onPasswordReset',
            PasswordChangedEvent::class => 'onPasswordChanged',
            LetterReplaced::class => 'onLetterReplaced',
            QueryMessageHeld::class => 'onQueryHeld',
            QueryMessageDelivered::class => 'onQueryDelivered',
        ];
    }

    public function onTransition(CaseTransitioned $event): void
    {
        $case = $event->case;
        $r = $this->recipients;
        // Kyle, 2026-12-04: nobody is copied on their own action.
        $by = [(int) $event->actor->getKey()];

        match ($event->to) {
            CaseStatus::SUBMITTED => $this->submitted($case, $event->from, $by),
            CaseStatus::RETRACTED => $this->retracted($case, $event->from, $by),
            CaseStatus::RETURNED_TO_CMO => $this->send($r->cmo(), ReturnedToCmo::for($case, $event->from->returnedBySource()), notTold: $by),
            CaseStatus::WITH_LEGAL => $this->send($r->forStage($case, Permission::LegalConfirm), FileSentToLegal::for($case), notTold: $by),
            CaseStatus::WITH_PS => $this->withPs($case, $event->from, $by),
            CaseStatus::NON_OBJECTION_GRANTED => $this->granted($case, $by),
            // Kyle, 2026-12-10: the short process. (In the full process the vendor was told at NON_OBJECTION_GRANTED.)
            CaseStatus::LETTER_ISSUED => $event->from === CaseStatus::CMO_INTAKE ? $this->sendToVendor($case, VendorLetterIssued::for($case)) : null,
            CaseStatus::REJECTED_FINAL => $this->sendToVendor($case, VendorApplicationRejected::for($case)),
            // Staff never see a draft, so a draft withdrawn by its vendor tells nobody.
            CaseStatus::WITHDRAWN => $event->actor->isVendor() && $event->from !== CaseStatus::DRAFT
                ? $this->send($r->cmo(), CaseWithdrawn::for($case, $event->from->label()), notTold: $by)
                : null,
            default => null,
        };
    }

    /** The Ministry is told, and (Kyle, 2026-12-16) the person who submitted gets a receipt. */
    private function submitted(ProcurementCase $case, CaseStatus $from, array $by): void
    {
        $this->send(
            NotificationRecipients::merge($this->recipients->intake(), $this->recipients->cmo()),
            CaseSubmitted::for($case, $from === CaseStatus::RETRACTED ? CaseSubmitted::RESUBMITTED : null),
            notTold: $by,
        );
        $this->sendToVendor($case, VendorApplicationReceived::for($case));
    }

    /**
     * Kyle, 2026-12-04: the vendor took the case back. The CMO's Office, and each
     * unit that held the file (named in its own line), are told; the vendor gets a
     * confirmation. A person in the CMO's Office hears the CMO line only, once.
     * Vendors are never in the staff list (send() also strips them).
     */
    private function retracted(ProcurementCase $case, CaseStatus $from, array $by): void
    {
        $cmo = $this->recipients->cmo();
        $this->send($cmo, CaseRetracted::for($case), notTold: $by);

        foreach ($this->recipients->holdersByUnit($case, $from) as $unit => $users) {
            // No CMO copy: the CMO's Office already got its own line above.
            $this->send($users->reject(fn (User $u) => $cmo->contains(fn (User $c) => $c->is($u)))->values(), CaseRetracted::for($case, (string) $unit), copyCmo: false, notTold: $by);
        }

        $this->sendToVendor($case, VendorApplicationRetracted::for($case));
    }

    /** WITH_PS: the PS desk acts; after Legal confirmed, the CMO is told (info). */
    private function withPs(ProcurementCase $case, CaseStatus $from, array $by): void
    {
        $this->send($this->recipients->forStage($case, Permission::NonObjectionGrant), FileSentToPs::for($case), notTold: $by);

        if ($from === CaseStatus::WITH_LEGAL) {
            $this->send($this->recipients->cmo(), LegalConfirmed::for($case), notTold: $by);
        }
    }

    private function granted(ProcurementCase $case, array $by): void
    {
        $this->send($this->recipients->cmo(), NonObjectionGranted::for($case), notTold: $by);
        $this->sendToVendor($case, VendorApplicationApproved::for($case));
    }

    /**
     * An officer assigned to a review desk (Technical review, or the parallel
     * Funding confirmation request to CAB). Since 2026-12-03 every active member
     * of the unit gets a row when the case is sent, so every member is told. Pool rows (no user) and
     * other purposes (intake, Legal: FileSentToLegal covers it) send nothing.
     */
    public function onAssignmentCreated(CaseAssignment $assignment): void
    {
        $desk = ReviewDesk::tryFrom((string) $assignment->purpose);
        if ($assignment->user_id === null || $desk === null) {
            return;
        }

        $case = ProcurementCase::withoutGlobalScopes()->find($assignment->case_id);
        if ($case !== null) {
            // Kyle, 2026-12-03 (Group F): named by unit ("Technocrats", "CAB").
            // Every member of the unit gets a row (so this runs once per member): the
            // CMO's Office is copied once per round, on the first row only.
            $this->send(
                $this->recipients->user((int) $assignment->user_id)->reject->isVendor(),
                CaseAssigned::for($case, $desk->unitName()),
                // Resolved inside send()'s try: a failure there must never reach the assignment transaction.
                copyCmo: fn () => $this->isFirstOfRound($assignment),
                notTold: $assignment->assigned_by !== null ? [(int) $assignment->assigned_by] : [],
            );
        }
    }

    /** The lowest-id live person row of this case and desk: the one that stands for the round. */
    private function isFirstOfRound(CaseAssignment $assignment): bool
    {
        $first = CaseAssignment::query()
            ->where('case_id', $assignment->case_id)
            ->where('purpose', $assignment->purpose)
            ->whereNotNull('user_id')
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->min('id');

        return $first === null || (int) $first === (int) $assignment->getKey();
    }

    public function onHardcopy(HardcopyRecorded $event): void
    {
        $case = ProcurementCase::withoutGlobalScopes()->find($event->caseId);
        if ($case === null) {
            return;
        }

        $this->send($this->recipients->cmo(), HardcopyReceived::for($case));
        // Kyle, 2026-12-07: the hardcopy is not part of the gate, so recording it never completes it.
    }

    public function onReviewOutcome(ReviewOutcomeRecorded $event): void
    {
        $case = ProcurementCase::withoutGlobalScopes()->find($event->caseId);
        if ($case === null) {
            return;
        }

        $note = $event->desk === ReviewDesk::Technical ? TechnicalReviewRecorded::class : FundingReviewRecorded::class;
        // Kyle, 2026-12-03: funding names the ticked boxes ("Availability of Funds; Virement Required").
        $latest = CaseTrackEvent::query()->where('case_id', $case->getKey())->where('track', $event->desk->value)->orderByDesc('id')->first();
        $this->send($this->recipients->cmo(), $note::for($case, $latest?->label() ?? $event->outcome->label()));

        if ($event->previousTrack !== $event->desk->positiveTrack()) {
            $this->gateIfMet($case);
        }
    }

    /** Both gate conditions (technical and funding) met on a case in review: the CMO can prepare the file (spec 6.4). */
    private function gateIfMet(ProcurementCase $case): void
    {
        if ($case->status === CaseStatus::IN_REVIEW && TransitionRules::gateMissing($case) === []) {
            $this->send($this->recipients->cmo(), ReadyToPrepareFile::for($case));
        }
    }

    /**
     * A via-CMO message is held: the CMO's desk forwards it. From the raiser's
     * side it is a query to forward; from the recipient side, a response.
     */
    public function onQueryHeld(QueryMessageHeld $event): void
    {
        [$case, $query, $message] = $this->load($event->caseId, $event->queryId, $event->messageId);
        if ($message === null) {
            return;
        }

        $response = $message->author_role === $query->raised_to_role && $message->author_role !== $query->raised_by_role;
        $note = $response
            ? new ForwardResponse($case->getKey(), $case->reference_no)
            : new ForwardRequired($case->getKey(), $case->reference_no);
        $this->send($this->recipients->forQueryMessage($case, $query, $message), $note, notTold: $this->queryActors($message));

        $this->vendorReplied($case, $message);
    }

    /**
     * A message reached the other side (direct, or forwarded by the CMO).
     *
     * - To a vendor: the submitter (VendorQueryReceived).
     * - To the raiser's side (staff): Query Answered.
     * - To a staff desk: Query Raised (its holders on the case, plus the named officer).
     * - A direct query involving a vendor: the CMO's desk reads it (info).
     */
    public function onQueryDelivered(QueryMessageDelivered $event): void
    {
        [$case, $query, $message] = $this->load($event->caseId, $event->queryId, $event->messageId);
        if ($message === null) {
            return;
        }

        $to = $this->recipients->forQueryMessage($case, $query, $message);

        if (QueryAccess::isVendorRole($message->recipient_role)) {
            $this->sendToVendor($case, VendorQueryReceived::for($case), $to);
        } elseif ($message->recipient_role === $query->raised_by_role) {
            $this->send($to, new QueryAnswered($case->getKey(), $case->reference_no), notTold: $this->queryActors($message));
        } else {
            $this->send($to, new QueryRaised($case->getKey(), $case->reference_no), notTold: $this->queryActors($message));
        }

        $direct = ! $query->via_cmo && (QueryAccess::isVendorRole($query->raised_to_role) || QueryAccess::isVendorRole($query->raised_by_role));
        if ($direct) {
            $author = (int) $message->author_id;
            $this->send(
                $this->recipients->queryDesk()->reject(fn (User $u) => (int) $u->getKey() === $author)->values(),
                new DirectQueryActivity($case->getKey(), $case->reference_no),
                notTold: [$author],
            );
        }

        $this->vendorReplied($case, $message);
    }

    /**
     * Who acted on a query message: its author and, once forwarded, the CMO who
     * forwarded it. Neither is copied on their own action.
     *
     * @return list<int>
     */
    private function queryActors(QueryMessage $message): array
    {
        return array_values(array_filter([(int) $message->author_id, (int) $message->forwarded_by_cmo_id]));
    }

    /** The vendor's own message was submitted (held or delivered): a receipt to the submitter. */
    private function vendorReplied(ProcurementCase $case, QueryMessage $message): void
    {
        if (QueryAccess::isVendorRole($message->author_role)) {
            $this->sendToVendor($case, VendorQueryResponseSent::for($case));
        }
    }

    /** @return array{0: ProcurementCase|null, 1: CaseQuery|null, 2: QueryMessage|null} */
    private function load(string $caseId, string $queryId, string $messageId): array
    {
        $case = ProcurementCase::withoutGlobalScopes()->find($caseId);
        $query = CaseQuery::withoutGlobalScopes()->find($queryId);
        $message = QueryMessage::query()->find($messageId);

        return $case === null || $query === null || $message === null ? [null, null, null] : [$case, $query, $message];
    }

    /**
     * FIX-2 (1): a vendor notification goes to the submitter. With nobody
     * eligible, record notification.no_recipient (case id and event code only,
     * never an address) and log a warning, so the gap is visible; never fail
     * the action.
     *
     * @param  Collection<int, User>|null  $users  the submitter unless given
     */
    private function sendToVendor(ProcurementCase $case, VendorNotification $notification, ?Collection $users = null): void
    {
        $users ??= $this->recipients->submitter($case);

        if ($users->isNotEmpty()) {
            $this->send($users, $notification);

            return;
        }

        Log::warning('Vendor notification has no recipient', ['case_id' => $case->getKey(), 'event' => $notification->event()]);

        try {
            Audit::record(AuditAction::NotificationNoRecipient, null, $case->getKey(), ['event' => $notification->event()], Audit::ACTOR_SYSTEM);
        } catch (Throwable $e) {
            Log::error('Audit write failed for a notification with no recipient', ['case_id' => $case->getKey(), 'exception' => $e::class]);
        }
    }

    public function onQuarantine(DocumentQuarantined $event): void
    {
        $document = Document::withoutGlobalScopes()->find($event->documentId);
        $case = $document === null ? null : ProcurementCase::withoutGlobalScopes()->find($document->case_id);

        $this->send($this->recipients->admins(), new InfectedUpload($event->documentId, $case?->getKey(), $case?->reference_no));
    }

    /** Kyle, 2026-12-10: the vendor is told again when its letter is replaced. */
    public function onLetterReplaced(LetterReplaced $event): void
    {
        $case = ProcurementCase::withoutGlobalScopes()->find($event->caseId);
        if ($case !== null) {
            $this->sendToVendor($case, VendorLetterIssued::for($case));
        }
    }

    public function onPasswordReset(PasswordReset $event): void
    {
        $this->send($this->recipients->user((int) $event->user->getAuthIdentifier()), new PasswordChanged((int) $event->user->getAuthIdentifier()));
    }

    public function onPasswordChanged(PasswordChangedEvent $event): void
    {
        $this->send($this->recipients->user($event->userId), new PasswordChanged($event->userId));
    }

    /**
     * Kyle, 2026-12-04: the CMO's Office is copied on EVERY staff case notification
     * (bell and email), so nothing moves without them knowing. Vendor, account and
     * admin notices are not case-staff notices and get no copy. A CMO user who is
     * already a recipient gets it once, as the direct recipient. Nobody is copied on
     * their own action. Resolving the copy never throws: a failure there is logged
     * and must not reach the action's transaction.
     *
     * @param  Collection<int, User>  $users
     * @param  bool|Closure(): bool  $copyCmo  false only where the CMO's Office already has its own line for the event; a closure is resolved inside the try (a failure copies)
     * @param  list<int>  $notTold  the people who did the thing: never copied on their own action
     */
    private function send(Collection $users, BaseNotification $notification, bool|Closure $copyCmo = true, array $notTold = []): void
    {
        $staffCase = $notification instanceof CaseNotification && ! $notification instanceof VendorNotification;

        // A staff notification never reaches a vendor account, whatever a resolver returns.
        if ($staffCase) {
            $users = $users->reject(fn (User $u) => $u->isVendor())->values();
        }

        $this->deliver($users, $notification);

        if (! $staffCase) {
            return;
        }

        try {
            if ($this->wantsCmoCopy($copyCmo)) {
                $this->deliver($this->cmoCopyRecipients($users, $notTold), $notification->asCmoCopy());
            }
        } catch (Throwable $e) {
            Log::error('Notification could not be sent', [
                'notification' => $notification::class,
                'case_id' => $notification->caseId,
                'exception' => $e::class,
            ]);
        }
    }

    /** A closure that fails means "copy": better one extra copy than none. */
    private function wantsCmoCopy(bool|Closure $copyCmo): bool
    {
        if (is_bool($copyCmo)) {
            return $copyCmo;
        }

        try {
            return (bool) $copyCmo();
        } catch (Throwable $e) {
            Log::error('Could not tell whether this is the first of the round; copying the CMO', ['exception' => $e::class]);

            return true;
        }
    }

    /**
     * The CMO's Office, less anyone already told this notice and the people who acted.
     *
     * @param  list<int>  $notTold
     * @return Collection<int, User>
     */
    private function cmoCopyRecipients(Collection $already, array $notTold): Collection
    {
        return $this->recipients->cmo()
            ->reject(fn (User $u) => $already->contains(fn (User $a) => $a->is($u)) || in_array((int) $u->getKey(), $notTold, true))
            ->values();
    }

    /** @param  Collection<int, User>  $users */
    private function deliver(Collection $users, BaseNotification $notification): void
    {
        if ($users->isEmpty()) {
            return;
        }

        try {
            Notification::send($users, $notification);
        } catch (Throwable $e) {
            // Never let a notification break the action; no recipient address in the log.
            Log::error('Notification could not be sent', [
                'notification' => $notification::class,
                'case_id' => $notification instanceof CaseNotification ? $notification->caseId : null,
                'exception' => $e::class,
            ]);
        }
    }
}
