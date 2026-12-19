<?php

namespace App\Queries;

use App\Documents\DocumentUploadService;
use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\QueryStatus;
use App\Enums\UserType;
use App\Events\QueryMessageDelivered;
use App\Events\QueryMessageHeld;
use App\Models\CaseQuery;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\QueryRoute;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * OVERNIGHT-2 (D2, D3): raise, reply, forward and close. Each re-checks
 * QueryAccess inside its transaction (the controller's checks are for the
 * screen). A query is an overlay on the case: nothing here changes the case's
 * status, and an open query blocks no transition.
 *
 * Messages are append-only. A reply travels by the reverse of the route the
 * query came by; on a via-CMO route every message is held until the CMO
 * forwards it. Audit rows carry ids, counts and fixed codes only, never text.
 */
final class QueryService
{
    public const BODY_MIN = 2;

    public const BODY_MAX = 2000;

    /** Kyle, 2026-12-08: the subject the raiser types (optional, up to SUBJECT_MAX); else the query type's name. */
    public const SUBJECT_MAX = 150;

    /** Kyle, 2026-12-16: files that may go with one message (each one an ordinary, scanned document). */
    public const ATTACHMENTS_MAX = 5;

    /** @param  list<UploadedFile>  $files  attached to the first message */
    public function raise(ProcurementCase $case, User $user, int $routeId, string $body, ?string $subject = null, array $files = []): CaseQuery
    {
        $subject = trim((string) $subject);

        return $this->withStoredFiles(fn (array &$stored) => DB::transaction(function () use ($case, $user, $routeId, $body, $subject, $files, &$stored) {
            $case = $this->lockCase($case);

            /** @var QueryRoute|null $route */
            $route = QueryAccess::raisableRoutes($user, $case)->firstWhere('id', $routeId);
            if ($route === null) {
                throw ValidationException::withMessages(['route' => 'Choose who the query goes to from the list.']);
            }

            $query = (new CaseQuery)->forceFill([
                'case_id' => $case->getKey(),
                'type' => $route->query_type,
                'subject' => $subject !== '' ? $subject : $route->query_type->label(),
                'raised_by_role' => $route->from_role,
                'raised_by_user_id' => $user->getKey(),
                'raised_to_role' => $route->to_role,
                'via_cmo' => $route->via_cmo,
                'status' => QueryStatus::OPEN,
            ]);
            $query->save();

            $message = $this->append($query, $user, $route->from_role, $route->to_role, $body);
            if ($message->isHeld()) {
                $query->forceFill(['status' => QueryStatus::AWAITING_FORWARD])->save();
            }
            $attached = $this->attach($case, $user, $message, $files, $stored);

            Audit::record(AuditAction::QueryRaised, ['type' => 'query', 'id' => $query->getKey()], $case->getKey(), [
                'route_id' => $route->getKey(),
                'query_type' => $route->query_type->value,
                'via_cmo' => $route->via_cmo,
                'message_id' => $message->getKey(),
                'body_length' => mb_strlen($body),
                'subject_length' => mb_strlen($subject), // the text itself stays on the query, never in the audit
                'attachments' => $attached,
            ], $user);

            $this->announce($case, $query, $message);

            return $query;
        }));
    }

    /**
     * An answer or a follow-up from either side, addressed to the other side.
     *
     * @param  list<UploadedFile>  $files  Kyle, 2026-12-16: attached to this message
     */
    public function reply(ProcurementCase $case, CaseQuery $query, User $user, string $body, array $files = []): QueryMessage
    {
        return $this->withStoredFiles(fn (array &$stored) => DB::transaction(function () use ($case, $query, $user, $body, $files, &$stored) {
            $case = $this->lockCase($case);
            $query = $this->lockQuery($query);

            if (! QueryAccess::canReply($user, $case, $query)) {
                throw ValidationException::withMessages(['reply' => 'You cannot reply to this query now.']);
            }

            $side = QueryAccess::side($user, $query);
            [$from, $to] = $side === QueryAccess::RAISER
                ? [$query->raised_by_role, $query->raised_to_role]
                : [$query->raised_to_role, $query->raised_by_role];

            $message = $this->append($query, $user, $from, $to, $body);
            $attached = $this->attach($case, $user, $message, $files, $stored);
            $this->settle($query, $user);

            Audit::record(AuditAction::QueryMessagePosted, ['type' => 'query', 'id' => $query->getKey()], $case->getKey(), [
                'message_id' => $message->getKey(),
                'side' => $side,
                'held' => $message->isHeld(),
                'body_length' => mb_strlen($body),
                'attachments' => $attached,
            ], $user);

            $this->announce($case, $query, $message);

            return $message;
        }));
    }

    /**
     * Kyle, 2026-12-16: stores each file as a document of $message (validated and
     * scanned like any upload). Inside the message's transaction, so a refused
     * file refuses the message too. Returns how many were attached.
     *
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $stored  storage keys written so far (removed if the transaction fails)
     */
    private function attach(ProcurementCase $case, User $user, QueryMessage $message, array $files, array &$stored): int
    {
        if (count($files) > self::ATTACHMENTS_MAX) {
            throw ValidationException::withMessages(['attachments' => 'Attach up to '.self::ATTACHMENTS_MAX.' files to one message.']);
        }

        $uploads = app(DocumentUploadService::class);
        foreach (array_values($files) as $i => $file) {
            try {
                $stored[] = $uploads->storeForQueryMessage($case, $user, $message, $file)->storage_key;
            } catch (ValidationException $e) {
                // The upload names its error `file`; say which attachment it was.
                throw ValidationException::withMessages(['attachments.'.$i => collect($e->errors())->flatten()->first() ?? 'This file could not be attached.']);
            }
        }

        return count($files);
    }

    /**
     * Runs $work (a transaction that may store files) and, if it fails, removes
     * the files it stored: the document rows went with the rollback.
     *
     * @template T
     *
     * @param  callable(list<string>&): T  $work
     * @return T
     */
    private function withStoredFiles(callable $work): mixed
    {
        $stored = [];
        try {
            return $work($stored);
        } catch (Throwable $e) {
            foreach ($stored as $key) {
                Storage::disk('documents')->delete($key);
            }

            throw $e;
        }
    }

    /**
     * WORKFLOW-2: $officerId names the officer the message goes to. It may be
     * left out when someone on the receiving desk can already see the case;
     * otherwise it is required, so a forward never reaches nobody.
     */
    public function forward(ProcurementCase $case, CaseQuery $query, QueryMessage $message, User $user, ?int $officerId = null): void
    {
        DB::transaction(function () use ($case, $query, $message, $user, $officerId) {
            $case = $this->lockCase($case);
            $query = $this->lockQuery($query);
            $message = QueryMessage::query()->whereKey($message->getKey())->where('query_id', $query->getKey())->lockForUpdate()->firstOrFail();

            if (! QueryAccess::canForward($user, $case, $query, $message)) {
                throw ValidationException::withMessages(['forward' => 'This message cannot be forwarded now. It may already have been forwarded.']);
            }

            $officer = $this->namedOfficer($case, $query, $message, $officerId);

            $message->forceFill([
                'forwarded_by_cmo_id' => $user->getKey(),
                'forwarded_to_user_id' => $officer?->getKey(),
                'forwarded_at' => CarbonImmutable::now('UTC'),
            ])->save();
            $this->settle($query, $user);

            Audit::record(AuditAction::QueryForwarded, ['type' => 'query', 'id' => $query->getKey()], $case->getKey(), [
                'message_id' => $message->getKey(),
                'named_officer_id' => $officer?->getKey(),
            ], $user);

            [$caseId, $queryId, $messageId] = [$case->getKey(), $query->getKey(), $message->getKey()];
            DB::afterCommit(fn () => QueryMessageDelivered::dispatch($caseId, $queryId, $messageId));
        });
    }

    public function close(ProcurementCase $case, CaseQuery $query, User $user): void
    {
        DB::transaction(function () use ($case, $query, $user) {
            $case = $this->lockCase($case);
            $query = $this->lockQuery($query);

            if (! QueryAccess::canClose($user, $case, $query)) {
                throw ValidationException::withMessages(['close' => 'You cannot close this query.']);
            }

            $query->forceFill([
                'status' => QueryStatus::CLOSED,
                'resolved_at' => CarbonImmutable::now('UTC'),
                'resolved_by' => $user->getKey(),
            ])->save();

            Audit::record(AuditAction::QueryClosed, ['type' => 'query', 'id' => $query->getKey()], $case->getKey(), [
                'messages' => $query->messages()->count(),
            ], $user);
        });
    }

    /**
     * Kyle, 2026-12-04: the vendor retracted the application. Every thread that
     * has not ended is closed the way TerminalCloseOut ends one: status only, no
     * message added, nothing deleted, so threads stay readable and no authorship
     * is invented. The cause is a fixed code in the query.closed audit row. No
     * permission check of its own: the caller (RetractCase) holds the case lock
     * in its transaction. Returns the number of threads closed.
     */
    public function closeForRetraction(ProcurementCase $case, User $actor): int
    {
        $queries = CaseQuery::withoutGlobalScopes()
            ->where('case_id', $case->getKey())
            ->whereNotIn('status', QueryStatus::endedValues())
            ->lockForUpdate()
            ->get();

        foreach ($queries as $query) {
            $previous = $query->status;

            $query->forceFill([
                'status' => QueryStatus::CLOSED,
                'resolved_at' => CarbonImmutable::now('UTC'),
                'resolved_by' => $actor->getKey(),
            ])->save();

            Audit::record(AuditAction::QueryClosed, ['type' => 'query', 'id' => $query->getKey()], $case->getKey(), [
                'from' => $previous?->value,
                'cause' => 'retracted',
                'case_status' => CaseStatus::RETRACTED->value,
            ], $actor);
        }

        return $queries->count();
    }

    /**
     * The query's status from its messages: a held message means Awaiting
     * Forward; otherwise the last delivered message decides (from the
     * recipient side: Answered; from the raiser side: Open).
     */
    public static function statusFor(CaseQuery $query): QueryStatus
    {
        if ($query->status->isEnded()) {
            return $query->status;
        }

        $messages = $query->messages()->get();
        if ($messages->contains(fn (QueryMessage $m) => $m->isHeld())) {
            return QueryStatus::AWAITING_FORWARD;
        }

        $last = $messages->last();

        return $last !== null && $last->author_role === $query->raised_to_role && $last->author_role !== $query->raised_by_role
            ? QueryStatus::ANSWERED
            : QueryStatus::OPEN;
    }

    private function settle(CaseQuery $query, User $user): void
    {
        $status = self::statusFor($query);
        $query->forceFill([
            'status' => $status,
            'answered_at' => $status === QueryStatus::ANSWERED ? CarbonImmutable::now('UTC') : $query->answered_at,
        ])->save();
    }

    /**
     * WORKFLOW-2: the officer named on a forward, checked: an active staff
     * account holding the role the message is addressed to (route data). A
     * message to the raiser's side or to a vendor needs no name (the raiser
     * always sees their thread; vendors are never named). With no name, the
     * receiving desk must already have someone who can see the case.
     */
    private function namedOfficer(ProcurementCase $case, CaseQuery $query, QueryMessage $message, ?int $officerId): ?User
    {
        $toRecipient = $message->recipient_role === $query->raised_to_role && $message->recipient_role !== $query->raised_by_role;
        $office = QueryWording::office($message->recipient_role, $case);

        if ($officerId === null) {
            if ($toRecipient && ! QueryAccess::isVendorRole($message->recipient_role) && QueryAccess::deskOnCase($message->recipient_role, $case)->isEmpty()) {
                throw ValidationException::withMessages(['officer_id' => "Nobody in {$office} is assigned to this case. Choose the officer to forward it to."]);
            }

            return null;
        }

        if (! $toRecipient || QueryAccess::isVendorRole($message->recipient_role)) {
            throw ValidationException::withMessages(['officer_id' => 'This message goes back to the person who raised the query. Forward it without naming an officer.']);
        }

        $officer = User::query()->whereKey($officerId)
            ->where('status', User::STATUS_ACTIVE)
            ->where('user_type', UserType::Staff->value)
            ->first();

        if ($officer === null || ! $officer->hasRole($message->recipient_role)) {
            throw ValidationException::withMessages(['officer_id' => "Choose an officer in {$office}."]);
        }

        return $officer;
    }

    private function append(CaseQuery $query, User $user, string $from, string $to, string $body): QueryMessage
    {
        $body = trim($body);
        if (mb_strlen($body) < self::BODY_MIN || mb_strlen($body) > self::BODY_MAX) {
            throw ValidationException::withMessages(['body' => 'Enter a message of '.self::BODY_MIN.' to '.self::BODY_MAX.' characters.']);
        }

        $external = QueryAccess::isVendorRole($from) || QueryAccess::isVendorRole($to);

        $message = (new QueryMessage)->forceFill([
            'query_id' => $query->getKey(),
            'author_id' => $user->getKey(),
            'author_role' => $from,
            'recipient_role' => $to,
            'body' => $body,
            'visibility' => $external ? QueryMessage::VISIBILITY_EXTERNAL : QueryMessage::VISIBILITY_INTERNAL,
            // Kyle, 2026-12-03 (D4): the CMO's desk does not forward to itself. A
            // message it writes (the CMO's own query to the vendor) or one addressed
            // to it (the vendor's answer) is delivered at once.
            'requires_forward' => $query->via_cmo && ! QueryAccess::isCmoDesk($user) && ! QueryAccess::isCmoRole($to),
        ]);
        $message->save();

        return $message;
    }

    /**
     * Held: the CMO's desk is asked to forward. Delivered: the other side hears.
     * NOTIF-2: only once the transaction commits (a rolled-back message announces nothing).
     */
    private function announce(ProcurementCase $case, CaseQuery $query, QueryMessage $message): void
    {
        $event = $message->isHeld() ? QueryMessageHeld::class : QueryMessageDelivered::class;
        [$caseId, $queryId, $messageId] = [$case->getKey(), $query->getKey(), $message->getKey()];

        DB::afterCommit(fn () => $event::dispatch($caseId, $queryId, $messageId));
    }

    private function lockCase(ProcurementCase $case): ProcurementCase
    {
        return ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockQuery(CaseQuery $query): CaseQuery
    {
        return CaseQuery::withoutGlobalScopes()->whereKey($query->getKey())->lockForUpdate()->firstOrFail();
    }
}
