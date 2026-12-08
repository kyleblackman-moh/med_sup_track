<?php

namespace App\Submissions;

use App\Enums\CaseStatus;
use App\Http\Resources\Requests\RequestSummary;
use App\Letters\RequestLetter;
use App\Models\CaseRetractionSnapshot;
use App\Models\ProcurementCase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kyle, 2026-12-08: keeps the application exactly as it was submitted when the
 * vendor retracts it: the request form (RequestSummary, as the vendor sees it)
 * and the request letter PDF. Called by RetractCase right after the RETRACTED
 * transition, in the same transaction: the saved form has not changed yet, and
 * the letter keeps its submission date (only a DRAFT prints as a draft). A letter that cannot
 * be rendered does not stop the retraction: the form is still kept, and the
 * failure is logged (ids only).
 */
final class RetractionSnapshot
{
    public const DISK = 'documents';

    public function capture(ProcurementCase $case, User $vendor, CaseStatus $from, int $number, ?int $transitionId): CaseRetractionSnapshot
    {
        $summary = RequestSummary::for($case, $vendor) ?? [];

        $key = null;
        $hash = null;
        try {
            $bytes = RequestLetter::for($case)?->pdf();
            if ($bytes !== null) {
                $key = 'retractions/'.$case->getKey().'/'.$number.'-'.Str::lower((string) Str::ulid()).'.pdf';
                Storage::disk(self::DISK)->put($key, $bytes);
                $hash = hash('sha256', $bytes);
                // A rolled-back retraction leaves no file behind.
                $stored = $key;
                DB::afterRollBack(fn () => Storage::disk(self::DISK)->delete($stored));
            }
        } catch (Throwable $e) {
            Log::warning('Retraction letter copy failed.', ['case_id' => $case->getKey(), 'exception' => $e::class]);
            $key = null;
            $hash = null;
        }

        return CaseRetractionSnapshot::query()->create([
            'case_id' => $case->getKey(),
            'transition_id' => $transitionId,
            'retraction_number' => $number,
            'reference_no' => $case->reference_no,
            'from_status' => $from->value,
            'summary' => $summary,
            'pdf_key' => $key,
            'pdf_sha256' => $hash,
            'created_by' => $vendor->getKey(),
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
