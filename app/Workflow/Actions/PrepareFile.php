<?php

namespace App\Workflow\Actions;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Support\Audit;
use App\Workflow\CaseTransitionService;
use App\Workflow\Exceptions\GateNotPassed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Create File Number" (Kyle, 2026-12-03, Group D2; was Mark Ready for File and
 * Prepare File). In one transaction: lock the case; while it is IN_REVIEW, run
 * T4 (IN_REVIEW -> READY_FOR_FILE, the gate guard decides); write the file
 * number; run T5 (READY_FOR_FILE -> FILE_PREPARED, its guard checks file_no);
 * audit with the file number. Both history rows are written, so the timeline
 * still shows the gate passing. A case already READY_FOR_FILE (from before
 * this change) runs T5 only. Any failure rolls back all of it (fail closed).
 *
 * The file number is pre-filled with the next running number in the series
 * (suggest(): config cases.file_no_prefix, "/", four digits) and stays
 * editable, so the Registry's own number can be typed instead (Kyle, 2026-12-03).
 * It is not unique: a typed number may repeat.
 */
final class PrepareFile
{
    public const FILE_NO_MAX = 30;

    /** GateNotPassed keys to the messages shown to staff. */
    public const GATE_MESSAGES = [
        'technical' => 'Technical review is not favourable yet',
        'funding' => 'Funding is not confirmed yet',
        'hardcopy' => 'Hardcopy has not been received',
    ];

    public function __construct(private readonly CaseTransitionService $transitions) {}

    /** @param  list<string>  $missing  @return list<string> */
    public static function gateMessages(array $missing): array
    {
        return array_values(array_map(fn (string $key) => self::GATE_MESSAGES[$key] ?? $key, $missing));
    }

    /**
     * The next running number in the series: the highest "{prefix}/{n}" in use
     * plus one, four digits ("HE:8/2/50/0001" first). Numbers typed in another
     * shape are ignored.
     */
    public static function suggest(): string
    {
        $prefix = (string) config('cases.file_no_prefix');
        $highest = ProcurementCase::withoutGlobalScopes()
            ->where('file_no', 'like', str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $prefix).'/%')
            ->pluck('file_no')
            ->map(fn ($no) => substr((string) $no, strlen($prefix) + 1))
            ->filter(fn (string $n) => $n !== '' && ctype_digit($n))
            ->map(fn (string $n) => (int) $n)
            ->max() ?? 0;

        return sprintf('%s/%04d', $prefix, $highest + 1);
    }

    /** @throws ValidationException */
    public function handle(ProcurementCase $case, User $actor, ?string $fileNo): StepResult
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $case);

        $fileNo = trim((string) $fileNo);
        if ($fileNo === '' || mb_strlen($fileNo) > self::FILE_NO_MAX) {
            throw ValidationException::withMessages(['file_no' => 'Enter the file number (1 to '.self::FILE_NO_MAX.' characters).']);
        }

        return DB::transaction(function () use ($case, $actor, $gate, $fileNo) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            $gate->authorize('act', [$locked, Permission::FilePrepare->value]);

            if (! in_array($locked->status, [CaseStatus::IN_REVIEW, CaseStatus::READY_FOR_FILE], true)) {
                return $this->alreadyPrepared($locked) ?? throw ValidationException::withMessages([
                    'prepare' => 'A file number can be created only once the case has passed review.',
                ]);
            }

            if ($locked->status === CaseStatus::IN_REVIEW) {
                try {
                    $this->transitions->transition($locked, CaseStatus::READY_FOR_FILE, $actor);
                } catch (GateNotPassed $e) {
                    // One message: Inertia passes only the first message per key to the page.
                    throw ValidationException::withMessages([
                        'prepare' => 'Not ready for a file number: '.implode('; ', self::gateMessages($e->missing)).'.',
                    ]);
                }
                $locked->refresh();
            }

            $locked->forceFill([
                'file_no' => $fileNo,
                'file_prepared_at' => CarbonImmutable::now('UTC'),
            ])->save();

            $this->transitions->transition($locked, CaseStatus::FILE_PREPARED, $actor);

            Audit::record(
                AuditAction::CaseFilePrepared,
                ['type' => 'case', 'id' => $locked->getKey()],
                $locked->getKey(),
                ['file_no' => $fileNo],
                $actor,
            );

            return StepResult::done($locked->refresh());
        });
    }

    /** The file number was created before: who did it and when, from the T5 history row. */
    private function alreadyPrepared(ProcurementCase $case): ?StepResult
    {
        $row = CaseTransition::query()->with('actor:id,name')
            ->where('case_id', $case->getKey())
            ->where('from_status', CaseStatus::READY_FOR_FILE->value)
            ->where('to_status', CaseStatus::FILE_PREPARED->value)
            ->orderByDesc('id')
            ->first();

        return $row ? StepResult::already($case, $row->actor?->name, $row->created_at, $case->file_no) : null;
    }
}
