<?php

namespace App\Queries;

use App\Enums\QueryStatus;
use App\Enums\ScanStatus;
use App\Models\CaseQuery;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\User;
use App\Workflow\StageWording;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * OVERNIGHT-2 (D2, D3): the query DTOs. Every label, status and button text is
 * built here; React only renders. Staff see the messages QueryAccess allows
 * (held ones only for their author and the CMO's desk). Vendors get a
 * separate, smaller shape: external delivered messages only, no staff names,
 * no roles, no held or internal items.
 */
final class QueryView
{
    public const TIMEZONE = 'America/Port_of_Spain';

    /** @return array{queries: list<array<string, mixed>>, raise: array{routes: list<array{id: int, label: string}>}|null} */
    public static function forStaff(ProcurementCase $case, User $user): array
    {
        $case->loadMissing('organisation:id,name');

        $visible = QueryAccess::visibleQueries($user, $case);
        $documents = self::documentsIn($visible);
        $queries = $visible
            ->map(fn (CaseQuery $q) => self::staffQuery($case, $q, $user, $documents))
            ->values()->all();

        $routes = QueryAccess::raisableRoutes($user, $case)
            // Kyle, 2026-12-09: to_vendor lets Query the Vendor open Send Query on the vendor's route.
            ->map(fn ($r) => ['id' => (int) $r->getKey(), 'label' => QueryWording::routeLabel($r, $case), 'to_vendor' => QueryAccess::isVendorRole((string) $r->to_role)])
            ->values()->all();

        return ['queries' => $queries, 'raise' => $routes === [] ? null : ['routes' => $routes]];
    }

    /**
     * Kyle, 2026-11-27: what the Queries page needs to answer or forward a
     * query in place (staff only): the latest messages this user may see, and
     * the one thing they do: answer (the reply route) or forward (the held
     * message's route and where it goes). The server checks both again.
     *
     * @param  Collection<int, Document>|null  $documents  the files already loaded for a list (documentsOf)
     * @return array{messages: list<array<string, mixed>>, answer: array{url: string, label: string}|null, forward: array{url: string, label: string, to: string}|null}
     */
    public static function inbox(ProcurementCase $case, CaseQuery $query, User $user, string $step, ?Collection $documents = null): array
    {
        $held = $step === QueryInbox::FORWARD ? QueryAccess::forwardable($user, $case, $query) : null;
        $messages = QueryAccess::visibleMessages($user, $case, $query)->take(-3);
        $files = self::attachments($case, $query, $messages, $user, 'cases.queries.attachment', $documents);

        return [
            'messages' => $messages->map(fn (QueryMessage $m) => [
                'id' => (string) $m->getKey(),
                'from_label' => QueryWording::office($m->author_role, $case),
                'author' => $m->author?->name,
                'to_label' => QueryWording::office($m->recipient_role, $case),
                'body' => $m->body,
                'sent_on' => self::day($m->created_at),
                'held' => $m->isHeld(),
                'attachments' => $files[(string) $m->getKey()] ?? [],
            ])->values()->all(),
            // Kyle, 2026-12-11: also a further message on a query they take part in that waits on someone else.
            'answer' => $held === null && QueryAccess::canReply($user, $case, $query) ? [
                'url' => route('cases.queries.reply', [$case->getKey(), $query->getKey()]),
                'label' => $step === QueryInbox::ANSWER ? 'Answer Query' : 'Send Message',
            ] : null,
            'forward' => $held === null ? null : [
                'url' => route('cases.queries.forward', [$case->getKey(), $query->getKey(), $held->getKey()]),
                'label' => QueryWording::forwardLabel($held->recipient_role, $case),
                'to' => QueryWording::office($held->recipient_role, $case),
            ],
        ];
    }

    /**
     * @param  Collection<int, Document>  $documents  documentsIn() of all the queries shown
     * @return array<string, mixed>
     */
    private static function staffQuery(ProcurementCase $case, CaseQuery $query, User $user, Collection $documents): array
    {
        $messages = QueryAccess::visibleMessages($user, $case, $query);
        $files = self::attachments($case, $query, $messages, $user, 'cases.queries.attachment', $documents);
        $side = QueryAccess::side($user, $query);
        $from = QueryWording::office($query->raised_by_role, $case);
        $to = QueryWording::office($query->raised_to_role, $case);

        return [
            'id' => (string) $query->getKey(),
            'title' => $query->type->label().': '.$from.' to '.$to,
            // Kyle, 2026-12-08: the subject the raiser typed; null for one saved with the type's name.
            'subject' => $query->subject !== $query->type->label() ? $query->subject : null,
            'route_label' => $query->via_cmo ? 'Via the '.StageWording::CMO_OFFICE : 'Direct',
            'status_label' => $query->status->label(),
            'status_tone' => $query->status->tone(),
            'raised_by' => $query->raisedBy?->name,
            'raised_on' => self::day($query->created_at),
            'waiting_on' => self::waitingOn($case, $query),
            // The CMO's desk reading a query it takes no part in (an older direct query).
            'read_only' => $side === null,
            'can_reply' => QueryAccess::canReply($user, $case, $query),
            // D4: the same predicates the Next Step card and the work queue use.
            'needs_my_answer' => QueryAccess::needsAnswer($user, $case, $query),
            'needs_my_forward' => QueryAccess::forwardable($user, $case, $query) !== null,
            'reply_label' => $side === QueryAccess::RECIPIENT ? 'Answer Query' : 'Add a Message',
            'can_close' => QueryAccess::canClose($user, $case, $query),
            // WORKFLOW-2 (Step 4): the thread stated plainly. React only renders these.
            'thread' => self::thread($case, $query, $user),
            'messages' => $messages->map(fn (QueryMessage $m) => self::staffMessage($case, $query, $m, $user, $files))->all(),
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $files  attachments by message id
     * @return array<string, mixed>
     */
    private static function staffMessage(ProcurementCase $case, CaseQuery $query, QueryMessage $message, User $user, array $files = []): array
    {
        $to = QueryWording::office($message->recipient_role, $case);
        $canForward = QueryAccess::canForward($user, $case, $query, $message);

        return [
            'id' => (string) $message->getKey(),
            'author' => $message->author?->name,
            'from_label' => QueryWording::office($message->author_role, $case),
            'to_label' => $to,
            'body' => $message->body,
            'sent_on' => self::day($message->created_at),
            'held' => $message->isHeld(),
            'state' => match (true) {
                $message->isHeld() => 'Held for the '.StageWording::CMO_OFFICE.' to forward to '.$to,
                $message->forwarded_at !== null => 'Forwarded to '.$to.' by '.(User::query()->whereKey($message->forwarded_by_cmo_id)->value('name') ?? 'the '.StageWording::CMO_OFFICE).' on '.self::day($message->forwarded_at),
                default => 'Sent to '.$to,
            },
            'external' => $message->isExternal(),
            'attachments' => $files[(string) $message->getKey()] ?? [],
            // WORKFLOW-2 (Step 4): author's office, Internal or External, and a plain time.
            'author_office' => QueryWording::office($message->author_role, $case),
            'visibility_label' => $message->isExternal() ? 'External' : 'Internal',
            'sent_at' => self::time($message->created_at),
            'forward' => $canForward ? [
                'label' => QueryWording::forwardLabel($message->recipient_role, $case),
                'title' => 'Forward this message to '.$to.'?',
                'body' => 'The message goes to '.$to.' as written. You are recorded as the person who forwarded it.',
            ] : null,
        ];
    }

    /**
     * D4: the open queries for the Next Step card, each with the one thing
     * this user does next (forward or answer), or who it waits on.
     *
     * @return list<array{id: string, title: string, status_label: string, waiting_on: string|null, action: string|null}>
     */
    public static function forCard(ProcurementCase $case, User $user): array
    {
        $case->loadMissing('organisation:id,name');

        return QueryAccess::visibleQueries($user, $case)
            ->filter(fn (CaseQuery $q) => ! $q->status->isEnded())
            ->map(function (CaseQuery $q) use ($case, $user) {
                $held = QueryAccess::forwardable($user, $case, $q);
                $action = match (true) {
                    $held !== null => QueryWording::forwardLabel($held->recipient_role, $case),
                    QueryAccess::needsAnswer($user, $case, $q) => 'Answer Query',
                    default => null,
                };

                return [
                    'id' => (string) $q->getKey(),
                    'title' => $q->type->label().': '.QueryWording::office($q->raised_by_role, $case).' to '.QueryWording::office($q->raised_to_role, $case),
                    'status_label' => $q->status->label(),
                    'waiting_on' => $action === null ? self::waitingOn($case, $q) : null,
                    'action' => $action,
                ];
            })->values()->all();
    }

    /** Plain words for who the query waits on; null once closed. */
    public static function waitingOn(ProcurementCase $case, CaseQuery $query): ?string
    {
        return match ($query->status) {
            QueryStatus::CLOSED, QueryStatus::CANCELLED => null,
            QueryStatus::AWAITING_FORWARD => 'Waiting on the '.StageWording::CMO_OFFICE.' to forward it',
            QueryStatus::OPEN => 'Waiting on '.self::the($query->raised_to_role, $case).' to answer',
            QueryStatus::ANSWERED => 'Answered. Waiting on '.self::the($query->raised_by_role, $case).' to close it or reply',
        };
    }

    /**
     * Vendor: "Queries From the Ministry". Only queries addressed to the
     * vendor's role, only external messages already delivered; the sender is
     * "Ministry of Health" or "You".
     *
     * @return list<array<string, mixed>>
     */
    public static function forVendor(ProcurementCase $case, User $vendor): array
    {
        $visible = QueryAccess::visibleQueries($vendor, $case);
        $documents = self::documentsIn($visible);

        return $visible
            ->map(function (CaseQuery $query) use ($case, $vendor, $documents) {
                $messages = QueryAccess::visibleMessages($vendor, $case, $query);
                $files = self::attachments($case, $query, $messages, $vendor, 'requests.queries.attachment', $documents);

                return [
                    'id' => (string) $query->getKey(),
                    'title' => 'Query From the '.QueryWording::MINISTRY,
                    'status_label' => $query->status->isEnded() ? $query->status->label() : ($query->status === QueryStatus::OPEN ? 'Waiting on Your Reply' : 'Replied'),
                    'raised_on' => self::day($query->created_at),
                    'can_reply' => QueryAccess::canReply($vendor, $case, $query),
                    'messages' => $messages->map(fn (QueryMessage $m) => [
                        'id' => (string) $m->getKey(),
                        'from_label' => QueryAccess::isVendorRole($m->author_role) ? 'You' : QueryWording::MINISTRY,
                        // Kyle, 2026-12-13: the vendor's own messages are drawn apart from the Ministry's.
                        'mine' => QueryAccess::isVendorRole($m->author_role),
                        'body' => $m->body,
                        'sent_on' => self::day($m->created_at),
                        'attachments' => $files[(string) $m->getKey()] ?? [],
                    ])->all(),
                ];
            })->values()->all();
    }

    /**
     * Kyle, 2026-12-16: the files of $messages (already the ones $user may see), by
     * message id. A file shows once scanned clean, with its link on $route; its
     * uploader also sees it while it is checked or after it was refused, without
     * a link. Withdrawn files never show.
     *
     * @param  Collection<int, QueryMessage>  $messages
     * @return array<string, list<array{id: string, name: string, size_label: string, status_label: string|null, url: string|null}>>
     */
    private static function attachments(ProcurementCase $case, CaseQuery $query, Collection $messages, User $user, string $route, ?Collection $documents = null): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $ids = $messages->map(fn (QueryMessage $m) => (string) $m->getKey())->values()->all();

        // Only the messages this user may see, on this case, whoever loaded the files.
        return ($documents ?? self::documentsOf($ids))
            ->filter(fn (Document $d) => (string) $d->case_id === (string) $case->getKey() && in_array((string) $d->query_message_id, $ids, true))
            ->filter(fn (Document $d) => $d->scan_status === ScanStatus::CLEAN || (int) $d->uploaded_by === (int) $user->getKey())
            ->groupBy(fn (Document $d) => (string) $d->query_message_id)
            ->map(fn (Collection $docs) => $docs->map(fn (Document $d) => [
                'id' => (string) $d->getKey(),
                'name' => (string) $d->original_name,
                'size_label' => self::size((int) $d->size_bytes),
                'status_label' => match ($d->scan_status) {
                    ScanStatus::CLEAN => null,
                    ScanStatus::PENDING => 'Being checked',
                    default => 'Not accepted',
                },
                'url' => $d->scan_status === ScanStatus::CLEAN
                    ? route($route, [$case->getKey(), $query->getKey(), $d->getKey()])
                    : null,
            ])->values()->all())
            ->all();
    }

    /**
     * The files sent with these messages. Not yet checked against a user: attachments() does that.
     *
     * @param  list<string>  $messageIds
     * @return Collection<int, Document>
     */
    public static function documentsOf(array $messageIds): Collection
    {
        return collect($messageIds)->chunk(500)->flatMap(fn (Collection $ids) => Document::withoutGlobalScopes()
            ->whereIn('query_message_id', $ids->values()->all())
            ->whereNull('withdrawn_at')
            ->orderBy('uploaded_at')->orderBy('id')
            ->get())->values();
    }

    /** documentsOf() every message of these queries, loaded together. @param Collection<int, CaseQuery> $queries @return Collection<int, Document> */
    private static function documentsIn(Collection $queries): Collection
    {
        return self::documentsOf($queries->flatMap(fn (CaseQuery $q) => $q->messages->map(fn (QueryMessage $m) => (string) $m->getKey()))->values()->all());
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => round($bytes / 1048576, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }

    /**
     * WORKFLOW-2 (Step 4): From, To, the route in words, who holds the query
     * now and the next action, in one sentence, for this user.
     *
     * @return array{from: string, to: string, route: string, via_cmo: bool, holder: string|null, next_action: string}
     */
    public static function thread(ProcurementCase $case, CaseQuery $query, User $user): array
    {
        $fromOffice = QueryWording::office($query->raised_by_role, $case);
        $toOffice = QueryWording::office($query->raised_to_role, $case);
        $raiser = $query->raisedBy?->name;
        $named = self::namedRecipient($query);

        return [
            'from' => $raiser !== null ? "{$raiser} ({$fromOffice})" : $fromOffice,
            'to' => $named !== null ? "{$named} ({$toOffice})" : $toOffice,
            'route' => $fromOffice.' to '.$toOffice.QueryWording::via((bool) $query->via_cmo, $query->raised_by_role, $query->raised_to_role, ' '),
            'via_cmo' => (bool) $query->via_cmo,
            'holder' => match ($query->status) {
                QueryStatus::AWAITING_FORWARD => StageWording::CMO_OFFICE,
                QueryStatus::OPEN => $named ?? $toOffice,
                QueryStatus::ANSWERED => $raiser ?? $fromOffice,
                QueryStatus::CLOSED, QueryStatus::CANCELLED => null,
            },
            'next_action' => self::nextAction($case, $query, $user),
        ];
    }

    /** WORKFLOW-2 (Step 4): the next action on $query, as $user should read it. */
    public static function nextAction(ProcurementCase $case, CaseQuery $query, User $user): string
    {
        $side = QueryAccess::side($user, $query);
        $cmo = QueryAccess::isCmoDesk($user);

        if ($query->status === QueryStatus::AWAITING_FORWARD) {
            $held = $query->messages->first(fn (QueryMessage $m) => $m->isHeld());
            $to = self::the($held?->recipient_role ?? $query->raised_to_role, $case);

            return $cmo ? "Waiting for you to forward this to {$to}." : 'Waiting for the '.StageWording::CMO_OFFICE." to forward this to {$to}.";
        }

        return match ($query->status) {
            QueryStatus::OPEN => $side === QueryAccess::RECIPIENT
                ? 'Waiting for your reply.'
                : 'Waiting for a reply from '.(self::namedRecipient($query) ?? self::the($query->raised_to_role, $case)).'.',
            QueryStatus::ANSWERED => match (true) {
                $side === QueryAccess::RAISER => 'Answered. You can reply or close it.',
                $cmo => 'Answered. You can close it.',
                default => 'Answered. Waiting for '.self::the($query->raised_by_role, $case).' to reply or close it.',
            },
            QueryStatus::CANCELLED => 'Cancelled because the case ended. Nobody can add to it.',
            default => 'Closed. Nobody can add to it.',
        };
    }

    /** The officer the CMO named on the latest forward to the recipient side, if any. */
    private static function namedRecipient(CaseQuery $query): ?string
    {
        $named = $query->messages
            ->filter(fn (QueryMessage $m) => $m->forwarded_to_user_id !== null && $m->recipient_role === $query->raised_to_role)
            ->last();

        return $named === null ? null : User::query()->whereKey($named->forwarded_to_user_id)->value('name');
    }

    /** "the Technocrats", "the Legal Unit"; a vendor is its organisation's name. */
    private static function the(string $role, ProcurementCase $case): string
    {
        $office = QueryWording::office($role, $case);

        return QueryAccess::isVendorRole($role) ? $office : 'the '.$office;
    }

    /** A plain timestamp in Port of Spain time ("20 Nov 2026, 9:05 AM"). */
    private static function time(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone(self::TIMEZONE)->format('j M Y, g:i A');
    }

    private static function day(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone(self::TIMEZONE)->format('j M Y');
    }
}
