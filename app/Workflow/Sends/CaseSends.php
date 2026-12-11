<?php

namespace App\Workflow\Sends;

use App\Documents\DocumentUploadService;
use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\DocumentPurpose;
use App\Enums\DocumentVisibility;
use App\Enums\Permission;
use App\Enums\ScanStatus;
use App\Events\LetterReplaced;
use App\Models\CaseSend;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\QueryRoute;
use App\Models\User;
use App\Queries\QueryAccess;
use App\Queries\QueryService;
use App\Support\Audit;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\CaseTransitionService;
use App\Workflow\Exceptions\GateNotPassed;
use App\Workflow\Exceptions\InvalidTransition;
use App\Workflow\Exceptions\StaleTransition;
use App\Workflow\ShortProcess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-10 (Vendor, CMO, Vendor): the CMO's answer to the vendor, a
 * non-objection letter or a query, sent now or in 24 hours.
 *
 * - One send waits on a case at a time, and it can be cancelled until it goes.
 * - It goes as the person who chose it; their permission is checked again then.
 * - A letter is INTERNAL until it is sent, and goes only once its virus check
 *   has passed ("immediately" means as soon as that is done).
 * - A waiting send is cancelled when the case moves for any other reason
 *   (cancelFor, called by CaseTransitionService), so a retracted and
 *   re-submitted request never receives an earlier letter.
 * - Audit rows carry ids, dates and flags only, never the query's text.
 */
final class CaseSends
{
    public const DELAY_HOURS = 24;

    public function __construct(
        private readonly DocumentUploadService $uploads,
        private readonly CaseTransitionService $transitions,
        private readonly QueryService $queries,
    ) {}

    /** @throws ValidationException */
    public function letter(ProcurementCase $case, User $actor, UploadedFile $file, string $letterDate, bool $now): CaseSend
    {
        $this->authorise($case, $actor);
        $this->requireOpen($case);
        $letterDate = $this->letterDate($letterDate);

        $document = $this->uploads->storeFromMinistry($case, $actor, DocumentPurpose::non_objection_letter, $file);

        return $this->create($case, $actor, $now, [
            'kind' => CaseSend::LETTER,
            'document_id' => $document->getKey(),
            'letter_date' => $letterDate,
        ]);
    }

    /** A new file for an issued letter: the vendor keeps the earlier one until this one passes its virus check. */
    public function replaceLetter(ProcurementCase $case, User $actor, UploadedFile $file, string $letterDate): CaseSend
    {
        $this->authorise($case, $actor);
        if (! self::canReplace($case, $actor)) {
            throw ValidationException::withMessages(['file' => 'Only an issued letter can be replaced.']);
        }
        $this->refuseSecond($case);
        $letterDate = $this->letterDate($letterDate);

        $document = $this->uploads->storeFromMinistry($case, $actor, DocumentPurpose::non_objection_letter, $file);

        return $this->create($case, $actor, true, [
            'kind' => CaseSend::REPLACEMENT,
            'document_id' => $document->getKey(),
            'letter_date' => $letterDate,
        ]);
    }

    /** @throws ValidationException */
    public function query(ProcurementCase $case, User $actor, ?string $subject, string $body, bool $now): CaseSend
    {
        $this->authorise($case, $actor);
        $route = self::vendorRoute($actor, $case)
            ?? throw ValidationException::withMessages(['body' => 'You cannot query the vendor on this case now.']);

        return $this->create($case, $actor, $now, [
            'kind' => CaseSend::QUERY,
            'route_id' => $route->getKey(),
            'subject' => blank($subject) ? null : trim($subject),
            'body' => trim($body),
        ]);
    }

    /** @throws ValidationException */
    public function cancel(ProcurementCase $case, string $sendId, User $actor): void
    {
        $this->authorise($case, $actor);

        DB::transaction(function () use ($case, $sendId, $actor) {
            $this->lockCase((string) $case->getKey());
            $send = CaseSend::withoutGlobalScopes()->where('case_id', $case->getKey())->whereKey($sendId)->lockForUpdate()->first();
            abort_if($send === null, 404);

            if (! $send->isWaiting()) {
                throw ValidationException::withMessages(['send' => $send->sent_at !== null ? 'It has already been sent.' : 'It is no longer waiting to be sent.']);
            }

            self::markCancelled($send, $actor, 'user');
        });
    }

    /** Sends it if it is due, still waiting and (a letter) virus-checked; otherwise does nothing. */
    public function deliver(string $sendId): void
    {
        $caseId = CaseSend::withoutGlobalScopes()->whereKey($sendId)->value('case_id');
        if ($caseId === null) {
            return;
        }

        try {
            DB::transaction(function () use ($caseId, $sendId) {
                $case = $this->lockCase((string) $caseId);
                $send = CaseSend::withoutGlobalScopes()->whereKey($sendId)->lockForUpdate()->firstOrFail();

                if (! $send->isWaiting() || $send->due_at->isFuture()) {
                    return;
                }

                $actor = User::query()->findOrFail($send->created_by);
                if ($actor->status !== User::STATUS_ACTIVE) {
                    throw new AuthorizationException;
                }
                Gate::forUser($actor)->authorize('act', [$case, Permission::LetterIssue->value]);

                if ($send->kind === CaseSend::QUERY) {
                    if (self::vendorRoute($actor, $case) === null) {
                        $this->markFailed($send, 'query_open');

                        return;
                    }
                    $this->markSent($send, $actor);
                    $this->queries->raise($case, $actor, (int) $send->route_id, (string) $send->body, $send->subject);

                    return;
                }

                $document = Document::withoutGlobalScopes()->whereKey($send->document_id)->lockForUpdate()->firstOrFail();
                if ($document->scan_status === ScanStatus::PENDING) {
                    return; // documentChecked() comes back for it
                }
                if ($document->scan_status !== ScanStatus::CLEAN || ! $document->isCurrent()) {
                    $this->markFailed($send, 'letter_scan');

                    return;
                }

                $this->deliverLetter($case, $send, $document, $actor);
            });
        } catch (AuthorizationException) {
            $this->fail($sendId, 'not_allowed');
        } catch (GateNotPassed) {
            $this->fail($sendId, 'not_ready');
        } catch (InvalidTransition|StaleTransition|ValidationException) {
            $this->fail($sendId, 'error');
        }
    }

    private function deliverLetter(ProcurementCase $case, CaseSend $send, Document $document, User $actor): void
    {
        // The vendor sees the latest letter only; an earlier one stays in the records.
        Document::withoutGlobalScopes()
            ->where('case_id', $case->getKey())
            ->where('purpose', DocumentPurpose::non_objection_letter->value)
            ->update(['visibility' => DocumentVisibility::INTERNAL->value]);
        $document->forceFill(['visibility' => DocumentVisibility::EXTERNAL])->save();

        $case->forceFill([
            'letter_date' => $send->letter_date->toDateString(),
            'letter_recorded_by' => $actor->getKey(),
            'letter_recorded_at' => CarbonImmutable::now('UTC'),
        ])->save();

        // Marked first: the transition below cancels whatever is still waiting.
        $this->markSent($send, $actor);

        if ($send->kind === CaseSend::LETTER) {
            $this->transitions->transition($case, CaseStatus::LETTER_ISSUED, $actor);
        } else {
            $caseId = (string) $case->getKey();
            DB::afterCommit(fn () => LetterReplaced::dispatch($caseId));
        }

        Audit::record(
            AuditAction::CaseLetterIssued,
            ['type' => 'case', 'id' => $case->getKey()],
            $case->getKey(),
            [
                'letter_date' => $send->letter_date->toDateString(),
                'document_id' => $document->getKey(),
                'replacement' => $send->kind === CaseSend::REPLACEMENT,
            ],
            $actor,
        );
    }

    /** The virus check of a document ended: a letter waiting on it goes, or fails now so the CMO can upload it again. */
    public function documentChecked(Document $document): void
    {
        if ($document->purpose !== DocumentPurpose::non_objection_letter) {
            return;
        }

        $ids = CaseSend::withoutGlobalScopes()->waiting()->where('document_id', $document->getKey())->pluck('id');
        foreach ($ids as $id) {
            $document->scan_status === ScanStatus::CLEAN
                ? DeliverCaseSend::dispatch((string) $id)
                : $this->fail((string) $id, 'letter_scan');
        }
    }

    public function fail(string $sendId, string $code): void
    {
        DB::transaction(function () use ($sendId, $code) {
            $send = CaseSend::withoutGlobalScopes()->whereKey($sendId)->lockForUpdate()->first();
            if ($send !== null && $send->isWaiting()) {
                $this->markFailed($send, $code);
            }
        });
    }

    /** The case moved: whatever still waits on it is cancelled, in the caller's transaction. */
    public static function cancelFor(ProcurementCase $case, User $actor): void
    {
        $waiting = CaseSend::withoutGlobalScopes()->waiting()->where('case_id', $case->getKey())->lockForUpdate()->get();

        foreach ($waiting as $send) {
            self::markCancelled($send, $actor, 'case_moved');
        }
    }

    // What the page may offer --------------------------------------------------------

    /** The CMO may answer the vendor on this case now (the endpoints check again). */
    public static function canAnswer(ProcurementCase $case, User $user): bool
    {
        return ShortProcess::on()
            && $case->status === CaseStatus::CMO_INTAKE
            && Gate::forUser($user)->allows('act', [$case, Permission::LetterIssue->value]);
    }

    /** An issued letter that was sent from here (one recorded by hand has no file to replace). */
    public static function canReplace(ProcurementCase $case, User $user): bool
    {
        return $case->status === CaseStatus::LETTER_ISSUED
            && Gate::forUser($user)->allows('act', [$case, Permission::LetterIssue->value])
            && self::issuedLetter($case) !== null;
    }

    /** The letter the vendor sees: the latest one sent. A replacement counts once its virus check has passed. */
    public static function issuedLetter(ProcurementCase $case): ?Document
    {
        if (! in_array($case->status, [CaseStatus::LETTER_ISSUED, CaseStatus::CLOSED], true)) {
            return null;
        }

        return Document::withoutGlobalScopes()
            ->where('case_id', $case->getKey())
            ->where('purpose', DocumentPurpose::non_objection_letter->value)
            ->where('visibility', DocumentVisibility::EXTERNAL->value)
            ->where('scan_status', ScanStatus::CLEAN->value)
            ->whereNull('withdrawn_at')
            ->orderByDesc('version')->orderByDesc('uploaded_at')
            ->first();
    }

    /** The route a query to the vendor takes for this user, or null. */
    public static function vendorRoute(User $user, ProcurementCase $case): ?QueryRoute
    {
        return QueryAccess::raisableRoutes($user, $case)
            ->first(fn (QueryRoute $route) => QueryAccess::isVendorRole((string) $route->to_role));
    }

    // Helpers -----------------------------------------------------------------------

    private function authorise(ProcurementCase $case, User $actor): void
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $case);
        $gate->authorize('act', [$case, Permission::LetterIssue->value]);
    }

    /** With the CMO under the short process, both answers given, and nothing waiting. */
    private function requireOpen(ProcurementCase $case): void
    {
        if (! ShortProcess::on() || $case->status !== CaseStatus::CMO_INTAKE) {
            throw ValidationException::withMessages(['send' => 'This case can no longer be answered from here.']);
        }
        if (ShortProcess::unanswered($case) !== []) {
            throw ValidationException::withMessages(['send' => 'Set the priority and answer "Hardcopy Received?" first.']);
        }
        $this->refuseSecond($case);
    }

    private function refuseSecond(ProcurementCase $case): void
    {
        if (CaseSend::withoutGlobalScopes()->waiting()->where('case_id', $case->getKey())->exists()) {
            throw ValidationException::withMessages(['send' => 'Something is already waiting to be sent on this case. Cancel it first.']);
        }
    }

    private function letterDate(string $value): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, RecordHardcopy::TIMEZONE);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages(['letter_date' => 'Enter the date on the letter.']);
        }
        if ($value > CarbonImmutable::now(RecordHardcopy::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['letter_date' => 'The date cannot be in the future.']);
        }

        return $value;
    }

    /** @param array<string, mixed> $fields */
    private function create(ProcurementCase $case, User $actor, bool $now, array $fields): CaseSend
    {
        $send = DB::transaction(function () use ($case, $actor, $now, $fields) {
            $locked = $this->lockCase((string) $case->getKey());
            $fields['kind'] === CaseSend::REPLACEMENT ? $this->refuseSecond($locked) : $this->requireOpen($locked);

            $at = CarbonImmutable::now('UTC');
            $send = (new CaseSend)->forceFill([
                ...$fields,
                'case_id' => $locked->getKey(),
                'due_at' => $now ? $at : $at->addHours(self::DELAY_HOURS),
                'created_by' => $actor->getKey(),
            ]);
            $send->save();

            Audit::record(AuditAction::CaseSendQueued, ['type' => 'case_send', 'id' => $send->getKey()], $locked->getKey(), [
                'kind' => $send->kind,
                'immediately' => $now,
                'due_at' => $send->due_at->toIso8601ZuluString(),
                'document_id' => $send->document_id,
                'body_length' => mb_strlen((string) $send->body),
                'subject_length' => mb_strlen((string) $send->subject),
            ], $actor);

            return $send;
        });

        // A query sent now goes with this request; a letter goes once its virus check is done.
        if ($now) {
            $send->kind === CaseSend::QUERY ? $this->deliver((string) $send->getKey()) : DeliverCaseSend::dispatch((string) $send->getKey());
        } else {
            DeliverCaseSend::dispatch((string) $send->getKey())->delay($send->due_at);

            // The check may have ended before this row existed: a refused letter fails now, not in 24 hours.
            $scan = $send->document_id === null ? null : Document::withoutGlobalScopes()->find($send->document_id)?->scan_status;
            if ($scan === ScanStatus::INFECTED || $scan === ScanStatus::ERROR) {
                $this->fail((string) $send->getKey(), 'letter_scan');
            }
        }

        return $send->refresh();
    }

    private function lockCase(string $caseId): ProcurementCase
    {
        return ProcurementCase::withoutGlobalScopes()->whereKey($caseId)->lockForUpdate()->firstOrFail();
    }

    private function markSent(CaseSend $send, User $actor): void
    {
        $send->forceFill(['sent_at' => CarbonImmutable::now('UTC')])->save();
        self::audit(AuditAction::CaseSendDelivered, $send, $actor);
    }

    private function markFailed(CaseSend $send, string $code): void
    {
        $send->forceFill(['failed_at' => CarbonImmutable::now('UTC'), 'failure' => $code])->save();
        self::audit(AuditAction::CaseSendFailed, $send, Audit::ACTOR_SYSTEM, ['failure' => $code]);
    }

    private static function markCancelled(CaseSend $send, User $actor, string $cause): void
    {
        $send->forceFill(['cancelled_at' => CarbonImmutable::now('UTC'), 'cancelled_by' => $actor->getKey()])->save();
        self::audit(AuditAction::CaseSendCancelled, $send, $actor, ['cause' => $cause]);
    }

    /** @param array<string, mixed> $more */
    private static function audit(AuditAction $action, CaseSend $send, User|string $actor, array $more = []): void
    {
        Audit::record($action, ['type' => 'case_send', 'id' => $send->getKey()], $send->case_id, ['kind' => $send->kind, ...$more], $actor);
    }
}
