<?php

namespace App\Http\Controllers;

use App\Models\CaseSend;
use App\Models\ProcurementCase;
use App\Queries\QueryService;
use App\Support\StaffFormMessages;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\Sends\CaseSends;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Kyle, 2026-12-10 (Vendor, CMO, Vendor): the CMO's answers on the case page:
 * the hardcopy "No" and its scan, and the letter or vendor query sent now or
 * in 24 hours. Thin: rules and authorisation live in CaseSends and
 * RecordHardcopy (CasePolicy::act). A hidden case is 404.
 */
class CaseSendController extends Controller
{
    public const NOW = 'now';

    public const LATER = 'in_24_hours';

    public function hardcopyNo(Request $request, ProcurementCase $procurementCase, RecordHardcopy $hardcopy): RedirectResponse
    {
        $hardcopy->notReceived($procurementCase, $request->user());

        return back()->with('success', 'Hardcopy recorded as not received.');
    }

    public function hardcopyScan(Request $request, ProcurementCase $procurementCase, RecordHardcopy $hardcopy): RedirectResponse
    {
        $this->check($request, ['file' => ['required', 'file']]);
        $hardcopy->scan($procurementCase, $request->user(), $request->file('file'));

        return back()->with('success', 'Hardcopy uploaded. It will be checked for viruses before it can be opened.');
    }

    public function letter(Request $request, ProcurementCase $procurementCase, CaseSends $sends): RedirectResponse
    {
        $validated = $this->check($request, [
            'file' => ['required', 'file'],
            'letter_date' => ['required', 'string', 'date_format:Y-m-d'],
            'when' => ['required', Rule::in([self::NOW, self::LATER])],
        ]);

        $send = $sends->letter($procurementCase, $request->user(), $request->file('file'), $validated['letter_date'], $validated['when'] === self::NOW);

        return $this->done($send, 'Letter sent to the vendor.');
    }

    public function replaceLetter(Request $request, ProcurementCase $procurementCase, CaseSends $sends): RedirectResponse
    {
        $validated = $this->check($request, [
            'file' => ['required', 'file'],
            'letter_date' => ['required', 'string', 'date_format:Y-m-d'],
        ]);

        return $this->done($sends->replaceLetter($procurementCase, $request->user(), $request->file('file'), $validated['letter_date']), 'Letter replaced.');
    }

    public function query(Request $request, ProcurementCase $procurementCase, CaseSends $sends): RedirectResponse
    {
        $validated = $this->check($request, [
            'subject' => ['nullable', 'string', 'max:'.QueryService::SUBJECT_MAX],
            'body' => ['required', 'string', 'min:'.QueryService::BODY_MIN, 'max:'.QueryService::BODY_MAX],
            'when' => ['required', Rule::in([self::NOW, self::LATER])],
        ]);

        return $this->done(
            $sends->query($procurementCase, $request->user(), $validated['subject'] ?? null, $validated['body'], $validated['when'] === self::NOW),
            'Query sent to the vendor.',
        );
    }

    public function cancel(Request $request, ProcurementCase $procurementCase, string $send, CaseSends $sends): RedirectResponse
    {
        $sends->cancel($procurementCase, $send, $request->user());

        return back()->with('success', 'Cancelled. Nothing was sent to the vendor.');
    }

    private function done(CaseSend $send, string $sent): RedirectResponse
    {
        return match (true) {
            $send->failed_at !== null => back()->with('error', CaseSend::FAILURES[$send->failure] ?? CaseSend::FAILURES['error']),
            $send->sent_at !== null => back()->with('success', $sent),
            $send->due_at->isFuture() => back()->with('success', 'It will be sent to the vendor in 24 hours. You can cancel it until then.'),
            default => back()->with('success', 'The letter is being checked for viruses and then goes to the vendor.'),
        };
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function check(Request $request, array $rules): array
    {
        return $request->validate($rules, [
            ...StaffFormMessages::FALLBACK,
            'file.required' => 'Choose a PDF file.',
            'file.file' => 'Choose a PDF file.',
            'file.uploaded' => 'The file could not be uploaded. Check that it is within the size limit.',
            'letter_date.required' => 'Enter the date on the letter.',
            'letter_date.date_format' => 'Enter the date on the letter.',
            'when.required' => 'Choose when to send it.',
            'when.in' => 'Choose when to send it.',
        ], [...StaffFormMessages::ATTRIBUTES, 'subject' => 'Subject', 'body' => 'Query']);
    }
}
