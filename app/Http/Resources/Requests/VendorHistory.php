<?php

namespace App\Http\Resources\Requests;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Models\AuditLog;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-16: the vendor's History page (sidebar). One list, newest
 * first, from three places that already record it:
 *
 * - action: what the vendor's own organisation did on its applications
 *   (audit_logs, actors of that organisation only);
 * - notification: the signed-in user's own bell rows;
 * - completed: the organisation's applications whose process ended with the
 *   letter issued or not approved (case_transitions).
 *
 * The Ministry's actions never appear as such, and no Ministry person is
 * named. Every label is fixed text: audit metadata is read for system values
 * only (the status pair of a transition, a document's purpose), and none is sent.
 */
final class VendorHistory
{
    public const TIMEZONE = 'America/Port_of_Spain';

    public const PER_PAGE = 25;

    public const ACTION = 'action';

    public const NOTIFICATION = 'notification';

    public const COMPLETED = 'completed';

    /** The filter (?show=) => its chip, in page order. */
    public const FILTERS = [
        'all' => 'All',
        self::ACTION => 'Actions',
        self::NOTIFICATION => 'Notifications',
        self::COMPLETED => 'Completed',
    ];

    /** Action => label. A transition is labelled from its status pair (transitionLabel). */
    public const LABELS = [
        AuditAction::CaseCreated->value => 'Draft Created',
        AuditAction::CaseDraftSaved->value => 'Draft Saved',
        AuditAction::DraftTypeChanged->value => 'Request Type Changed',
        AuditAction::DraftDeleted->value => 'Draft Deleted',
        AuditAction::CaseTransitioned->value => null,
        AuditAction::DocumentUploadReceived->value => 'Document Uploaded',
        AuditAction::DocumentWithdrawn->value => 'Document Removed',
        AuditAction::DocumentDownloaded->value => 'Document Downloaded',
        AuditAction::QueryMessagePosted->value => 'Replied To A Query',
        AuditAction::CasePrinted->value => 'Application Form Printed',
        AuditAction::CaseLetterExported->value => 'Application PDF Downloaded',
    ];

    /** Actions shown with the document's kind after the label. */
    private const WITH_DOCUMENT = [
        AuditAction::DocumentUploadReceived->value,
        AuditAction::DocumentWithdrawn->value,
    ];

    /** Where a vendor's own transition can lead: submitted (again), retracted or withdrawn. */
    private const OWN_TRANSITIONS = [CaseStatus::SUBMITTED, CaseStatus::RETRACTED, CaseStatus::WITHDRAWN];

    /** The statuses that complete an application => what the vendor is told. */
    private const COMPLETIONS = [
        CaseStatus::LETTER_ISSUED->value => 'Non-Objection Granted',
        CaseStatus::REJECTED_FINAL->value => 'Not Approved',
    ];

    /** @return array<string, int> rows per filter */
    public static function counts(User $vendor): array
    {
        $counts = array_map(fn (Builder $q) => $q->count(), self::sources($vendor));

        return ['all' => array_sum($counts), ...$counts];
    }

    /** One page of pointers (kind, row_id, happened_at), newest first; days() turns them into rows. */
    public static function page(User $vendor, string $show, int $total): LengthAwarePaginator
    {
        $sources = self::sources($vendor);
        $query = $show === 'all'
            ? $sources[self::ACTION]->unionAll($sources[self::NOTIFICATION])->unionAll($sources[self::COMPLETED])
            : $sources[$show];

        return DB::query()->fromSub($query, 'history')
            ->orderByDesc('happened_at')
            ->orderByDesc('kind')
            ->orderByDesc('row_id')
            ->paginate(self::PER_PAGE, ['*'], 'page', null, $total)
            ->withQueryString();
    }

    /**
     * The page's rows grouped by day (Port of Spain).
     *
     * @param  Collection<int, object{kind: string, row_id: string, happened_at: string}>  $pointers
     * @return list<array{key: string, label: string, entries: list<array<string, mixed>>}>
     */
    public static function days(Collection $pointers): array
    {
        $ids = fn (string $kind) => $pointers->where('kind', $kind)->pluck('row_id')->all();

        $actions = AuditLog::query()->whereIn('id', $ids(self::ACTION))
            ->get(['id', 'action', 'actor_user_id', 'case_id', 'metadata'])->keyBy('id');
        $notifications = DatabaseNotification::query()->whereIn('id', $ids(self::NOTIFICATION))
            ->get()->keyBy(fn (DatabaseNotification $n) => strtolower((string) $n->getKey()));
        $completions = CaseTransition::query()->whereIn('id', $ids(self::COMPLETED))
            ->get(['id', 'case_id', 'to_status'])->keyBy('id');

        $caseIds = $actions->concat($notifications)->concat($completions)->pluck('case_id')->filter()->unique()->values()->all();
        // Through the global scope: another organisation's case is never named or linked.
        $cases = ProcurementCase::query()->with('requisition')->whereKey($caseIds)->get()
            ->keyBy(fn (ProcurementCase $c) => strtolower((string) $c->getKey()));
        $names = User::query()->whereKey($actions->pluck('actor_user_id')->filter()->unique()->all())->pluck('name', 'id');
        $documents = ProcurementTypeDocument::query()
            ->whereIn('procurement_type_id', $cases->pluck('procurement_type_id')->unique()->all())
            ->get(['procurement_type_id', 'purpose', 'label'])
            ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->procurement_type_id.'|'.$d->purpose->value => $d->label]);

        $days = [];

        foreach ($pointers as $pointer) {
            $row = match ($pointer->kind) {
                self::ACTION => $actions->get($pointer->row_id),
                self::NOTIFICATION => $notifications->get(strtolower($pointer->row_id)),
                default => $completions->get($pointer->row_id),
            };
            if ($row === null) {
                continue;
            }

            $case = $row->case_id === null ? null : $cases->get(strtolower((string) $row->case_id));
            [$label, $detail, $actor] = match ($pointer->kind) {
                self::ACTION => self::action($row, $case, $names, $documents),
                self::NOTIFICATION => [$row->data['title'] ?? 'Notification', null, null],
                default => ['Application Completed', self::COMPLETIONS[$row->to_status->value] ?? null, null],
            };

            $at = CarbonImmutable::parse($pointer->happened_at, 'UTC');
            $local = $at->setTimezone(self::TIMEZONE);
            $key = $local->format('Y-m-d');
            $days[$key] ??= ['key' => $key, 'label' => self::dayLabel($local), 'entries' => []];
            $days[$key]['entries'][] = [
                'id' => $pointer->kind.'-'.strtolower($pointer->row_id),
                'kind' => $pointer->kind,
                'label' => $label,
                'detail' => $detail,
                'actor' => $actor,
                'reference' => $case?->reference_no,
                'item' => $case?->requisition?->item_description,
                // A draft or retracted request opens its form, as on the Requests list.
                'url' => $case === null ? null
                    : route($case->status->isVendorEditable() ? 'requests.edit' : 'requests.show', $case->caseUrlKey(), false),
                'at' => $at->toIso8601ZuluString(),
                'time_label' => $local->format('g:i a'),
            ];
        }

        return array_values($days);
    }

    /** @return array<string, Builder> each source as (kind, row_id, happened_at) */
    private static function sources(User $vendor): array
    {
        return [
            self::ACTION => self::actions($vendor),
            self::NOTIFICATION => DB::table('notifications')
                ->selectRaw("'notification' as kind, cast(notifications.id as varchar(36)) as row_id, notifications.created_at as happened_at")
                ->where('notifications.notifiable_type', $vendor->getMorphClass())
                ->where('notifications.notifiable_id', $vendor->getKey()),
            self::COMPLETED => DB::table('case_transitions')
                ->join('cases', 'cases.id', '=', 'case_transitions.case_id')
                ->selectRaw("'completed' as kind, cast(case_transitions.id as varchar(36)) as row_id, case_transitions.created_at as happened_at")
                ->where('cases.org_id', $vendor->org_id)
                ->whereIn('case_transitions.to_status', array_keys(self::COMPLETIONS)),
        ];
    }

    private static function actions(User $vendor): Builder
    {
        $save = AuditAction::CaseDraftSaved->value;
        $transition = AuditAction::CaseTransitioned->value;

        return DB::table('audit_logs')
            ->selectRaw("'action' as kind, cast(audit_logs.id as varchar(36)) as row_id, audit_logs.occurred_at as happened_at")
            ->where('audit_logs.actor_type', 'user')
            ->where('audit_logs.actor_org_id', $vendor->org_id)
            // The same people by id: actor_user_id is indexed, actor_org_id is not.
            ->whereIn('audit_logs.actor_user_id', DB::table('users')->select('users.id')->where('users.org_id', $vendor->org_id))
            ->whereIn('audit_logs.action', array_keys(self::LABELS))
            ->where(fn (Builder $q) => $q
                ->where('audit_logs.action', '<>', $transition)
                ->orWhereIn('audit_logs.metadata->to', array_map(fn (CaseStatus $s) => $s->value, self::OWN_TRANSITIONS)))
            // The form saves itself many times: one person's saves on one request show once a day, the last one.
            ->where(fn (Builder $q) => $q
                ->where('audit_logs.action', '<>', $save)
                ->orWhereNotExists(fn (Builder $later) => $later->selectRaw('1')
                    ->from('audit_logs as later')
                    ->whereColumn('later.case_id', 'audit_logs.case_id')
                    ->whereColumn('later.actor_user_id', 'audit_logs.actor_user_id')
                    ->where('later.action', $save)
                    ->whereColumn('later.id', '>', 'audit_logs.id')
                    // Port of Spain is UTC-4 all year.
                    ->whereRaw('cast(dateadd(hour, -4, later.occurred_at) as date) = cast(dateadd(hour, -4, audit_logs.occurred_at) as date)')));
    }

    /** @return array{0: string, 1: ?string, 2: string} label, detail, who */
    private static function action(AuditLog $row, ?ProcurementCase $case, Collection $names, Collection $documents): array
    {
        $metadata = is_string($row->metadata) ? (json_decode($row->metadata, true) ?: []) : [];
        $purpose = $metadata['purpose'] ?? null;

        return [
            self::LABELS[$row->action] ?? self::transitionLabel($metadata),
            $case !== null && is_string($purpose) && in_array($row->action, self::WITH_DOCUMENT, true)
                ? $documents->get($case->procurement_type_id.'|'.$purpose)
                : null,
            $names->get($row->actor_user_id) ?? 'A Colleague',
        ];
    }

    /** The vendor's own status changes, by their status pair (OWN_TRANSITIONS). */
    private static function transitionLabel(array $metadata): string
    {
        $from = CaseStatus::tryFrom((string) ($metadata['from'] ?? ''));

        return match (CaseStatus::tryFrom((string) ($metadata['to'] ?? ''))) {
            CaseStatus::WITHDRAWN => 'Request Withdrawn',
            CaseStatus::RETRACTED => 'Request Retracted',
            default => $from === CaseStatus::RETRACTED ? 'Request Re-submitted' : 'Request Submitted',
        };
    }

    private static function dayLabel(CarbonImmutable $local): string
    {
        $today = CarbonImmutable::now(self::TIMEZONE);

        return match ($local->format('Y-m-d')) {
            $today->format('Y-m-d') => 'Today',
            $today->subDay()->format('Y-m-d') => 'Yesterday',
            default => $local->format('l, j M Y'),
        };
    }
}
