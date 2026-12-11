<?php

namespace App\Http\Resources\Cases;

use App\Enums\DocumentPurpose;
use App\Enums\ScanStatus;
use App\Models\CaseSend;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Queries\QueryService;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\Sends\CaseSends;
use App\Workflow\ShortProcess;
use Carbon\CarbonImmutable;

/**
 * Kyle, 2026-12-10: the staff page's `flow` prop, the CMO's guided read of a
 * case under the short process. Null for anyone who cannot answer the vendor
 * or replace its letter now. Display only; CaseSends checks everything again.
 */
final class CaseFlow
{
    /** @return array<string, mixed>|null */
    public static function for(ProcurementCase $case, User $user): ?array
    {
        $guided = CaseSends::canAnswer($case, $user);
        $canReplace = CaseSends::canReplace($case, $user);
        if (! $guided && ! $canReplace) {
            return null;
        }

        $sends = CaseSend::withoutGlobalScopes()->with(['document', 'creator:id,name'])
            ->where('case_id', $case->getKey())->orderByDesc('created_at')->orderByDesc('id');
        $waiting = (clone $sends)->waiting()->first();
        $latest = $sends->first();

        return [
            'guided' => $guided,
            'hardcopy_answer' => match (true) {
                $case->hardcopyReceived() => 'yes',
                $case->hardcopyAnswered() => 'no',
                default => null,
            },
            'hardcopy_scan' => self::file($case, DocumentPurpose::hardcopy_request),
            // 'priority' and 'hardcopy': what Complete still waits for.
            'unanswered' => ShortProcess::unanswered($case),
            'can_query' => $guided && CaseSends::vendorRoute($user, $case) !== null,
            'can_replace_letter' => $canReplace,
            'waiting' => $waiting === null ? null : self::send($waiting),
            // Why the latest one did not go; gone once another is sent.
            'failure' => $latest?->failed_at !== null ? (CaseSend::FAILURES[$latest->failure] ?? CaseSend::FAILURES['error']) : null,
            'today' => CarbonImmutable::now(RecordHardcopy::TIMEZONE)->toDateString(),
            'limits' => [
                'max_size_kb' => (int) config('documents.max_size_kb'),
                'subject' => QueryService::SUBJECT_MAX,
                'body_min' => QueryService::BODY_MIN,
                'body' => QueryService::BODY_MAX,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function send(CaseSend $send): array
    {
        return [
            'id' => (string) $send->getKey(),
            'kind' => $send->kind,
            'scheduled' => $send->due_at->isFuture(),
            'due_label' => $send->due_at->copy()->setTimezone(RecordHardcopy::TIMEZONE)->format('j M Y, g:i a'),
            'checking' => $send->document?->scan_status === ScanStatus::PENDING,
            'file_name' => $send->document?->original_name,
            'subject' => $send->subject,
            'body' => $send->body,
            'by' => $send->creator?->name,
        ];
    }

    /** @return array{name: string, state: string}|null the current file of this kind: checking, ready or refused */
    private static function file(ProcurementCase $case, DocumentPurpose $purpose): ?array
    {
        $document = Document::withoutGlobalScopes()->current()
            ->where('case_id', $case->getKey())->where('purpose', $purpose->value)
            ->orderByDesc('version')->first();

        return $document === null ? null : [
            'name' => $document->original_name,
            'state' => match ($document->scan_status) {
                ScanStatus::PENDING => 'checking',
                ScanStatus::CLEAN => 'ready',
                default => 'refused',
            },
        ];
    }
}
