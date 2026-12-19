<?php

namespace App\Http\Controllers;

use App\Enums\CasePriority;
use App\Enums\ReturnKind;
use App\Models\ProcurementCase;
use App\Support\StaffFormMessages;
use App\Workflow\Actions\CloseCase;
use App\Workflow\Actions\EndCase;
use App\Workflow\Actions\ForwardForReview;
use App\Workflow\Actions\IssueLetter;
use App\Workflow\Actions\PrepareFile;
use App\Workflow\Actions\RecordFundingConfirmation;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\Actions\RecordLegalDecision;
use App\Workflow\Actions\RecordPsDecision;
use App\Workflow\Actions\RecordReviewOutcome;
use App\Workflow\Actions\RecordTechnicalReview;
use App\Workflow\Actions\RouteReturnedCase;
use App\Workflow\Actions\SendToLegal;
use App\Workflow\Actions\SetCasePriority;
use App\Workflow\Exceptions\InvalidTransition;
use App\Workflow\Exceptions\StaleTransition;
use App\Workflow\FundingTicks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff case actions (slice 9b). Thin: rules and authorisation live in
 * App\Workflow\Actions (CasePolicy::act with case.intake / hardcopy.confirm).
 * Cases are bound through the visibility scope, so hidden and DRAFT cases are
 * 404; a visible case the user may not act on is 403.
 */
class StaffCaseActionController extends Controller
{
    /**
     * T3 (slice 10a). Kyle, 2026-12-03 (Group C): the case goes to the Technocrats and
     * CAB as units (every active member is assigned); nobody is chosen.
     */
    public function forwardForReview(Request $request, ProcurementCase $procurementCase, ForwardForReview $forward): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'instruction' => ['nullable', 'string', 'max:'.ForwardForReview::INSTRUCTION_MAX],
        ]);

        try {
            $result = $forward->handle($procurementCase, $request->user(), $validated['instruction'] ?? null);
        } catch (InvalidTransition|StaleTransition) {
            return back()->withErrors(['forward' => 'This case cannot be sent for review in its current status.']);
        }

        if ($result->alreadyForwarded) {
            $when = $result->forwardedAt?->copy()->setTimezone(RecordHardcopy::TIMEZONE)->format('j M Y, g:i a');

            return back()->with('info', 'This case was already sent for review by '.($result->forwardedBy ?? 'another user').($when ? " on {$when}" : '').'.');
        }

        return back()->with('success', 'Case sent to the Technocrats and CAB.');
    }

    /** Slice 10b: a technocrat records favourable | not_favourable. */
    public function technicalReview(Request $request, ProcurementCase $procurementCase, RecordTechnicalReview $record): RedirectResponse
    {
        $validated = $this->outcomeInput($request, ['favourable', 'not_favourable'], 'not_favourable');

        $record->handle($procurementCase, $request->user(), $validated['outcome'], $validated['reason'] ?? null);

        // Kyle, 2026-11-26: their part is done, so back to To Do (the task has left it).
        return redirect()->route('dashboard')->with('success', 'Technical review recorded for '.($procurementCase->reference_no ?? 'the case').'.');
    }

    /**
     * A CAB officer records the funding status (Kyle, 2026-12-03, Group E): three
     * tick boxes in any combination, a reason when Virement Required is ticked,
     * and an optional Vote #. RecordReviewOutcome applies the gate rule (FundingTicks).
     */
    public function funding(Request $request, ProcurementCase $procurementCase, RecordFundingConfirmation $record): RedirectResponse
    {
        $min = RecordReviewOutcome::REASON_MIN;
        $max = RecordReviewOutcome::REASON_MAX;
        $validated = $this->validateForm($request, [
            'funds_available' => ['sometimes', 'boolean'],
            'verified_by_accounts' => ['sometimes', 'boolean'],
            'virement_required' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', "max:{$max}", 'required_if_accepted:virement_required'],
            'vote_number' => ['nullable', 'string', 'max:'.RecordReviewOutcome::VOTE_NUMBER_MAX],
        ], [
            'reason.required_if_accepted' => "Give a reason of {$min} to {$max} characters.",
            'reason.max' => "The reason can be at most {$max} characters.",
            'vote_number.max' => 'The Vote # can be at most '.RecordReviewOutcome::VOTE_NUMBER_MAX.' characters.',
        ]);

        $ticks = new FundingTicks(
            (bool) ($validated['funds_available'] ?? false),
            (bool) ($validated['verified_by_accounts'] ?? false),
            (bool) ($validated['virement_required'] ?? false),
        );

        $record->handle($procurementCase, $request->user(), $ticks, $validated['reason'] ?? null, $validated['vote_number'] ?? null);

        // Kyle, 2026-11-26: their part is done, so back to To Do (the task has left it).
        return redirect()->route('dashboard')->with('success', 'Funding status recorded for '.($procurementCase->reference_no ?? 'the case').'.');
    }

    /** Kyle, 2026-12-03 (Group D2): Create File Number, T4 (when In review) then T5. Pre-filled with the next running number, editable. */
    public function prepareFile(Request $request, ProcurementCase $procurementCase, PrepareFile $prepare): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'file_no' => ['required', 'string', 'max:'.PrepareFile::FILE_NO_MAX],
        ], [
            'file_no.required' => 'Enter the file number.',
            'file_no.max' => 'The file number can be at most '.PrepareFile::FILE_NO_MAX.' characters.',
        ]);

        $result = $prepare->handle($procurementCase, $request->user(), $validated['file_no']);

        if ($result->already) {
            return back()->with('info', 'The file number was already created'.($result->detail ? " ({$result->detail})" : '').' by '.$result->byLine().'.');
        }

        // Kyle, 2026-12-03: the page's next action is now "Send to Legal Unit". The show
        // route's parameter is {queryCase}: passing it by position fixes the old
        // "missing required parameter" error (the key used to be 'procurementCase').
        return redirect()->route('cases.show', [$procurementCase])
            ->with('success', 'File number '.$result->case->file_no.' created. Now send it to the Legal Unit.');
    }

    /** Slice 10c: T6. Kyle, 2026-12-03 (Group C): to the Legal Unit (every active member); nobody is chosen. */
    public function sendToLegal(Request $request, ProcurementCase $procurementCase, SendToLegal $send): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'instruction' => ['nullable', 'string', 'max:'.SendToLegal::INSTRUCTION_MAX],
        ]);

        $result = $send->handle($procurementCase, $request->user(), $validated['instruction'] ?? null);

        if ($result->already) {
            return back()->with('info', 'This case was already sent to Legal by '.$result->byLine().'.');
        }

        return back()->with('success', 'Case sent to the Legal Unit.');
    }

    /** Slice 10c: T7 (confirmed) or T8 (return_to_cmo). First decision wins. */
    public function legalDecision(Request $request, ProcurementCase $procurementCase, RecordLegalDecision $record): RedirectResponse
    {
        $min = RecordLegalDecision::REASON_MIN;
        $max = RecordLegalDecision::REASON_MAX;
        $return = RecordLegalDecision::RETURN_TO_CMO;

        $validated = $this->validateForm($request, [
            'decision' => ['required', 'string', 'in:'.implode(',', RecordLegalDecision::DECISIONS)],
            // The 10-character minimum applies to a return only; RecordLegalDecision checks it.
            'reason' => ['nullable', 'string', "max:{$max}", "required_if:decision,{$return}"],
        ], [
            'decision.required' => 'Choose a decision.',
            'decision.in' => 'Choose a decision.',
            'reason.required_if' => "Give a reason of {$min} to {$max} characters.",
            'reason.max' => "The reason can be at most {$max} characters.",
        ]);

        $result = $record->handle($procurementCase, $request->user(), $validated['decision'], $validated['reason'] ?? null);

        if ($result->already) {
            return back()->with('info', 'The Legal decision was already recorded ('.$result->detail.') by '.$result->byLine().'.');
        }

        // Kyle, 2026-11-26: Legal's part is done, so back to To Do.
        return redirect()->route('dashboard')->with('success', $validated['decision'] === RecordLegalDecision::CONFIRMED
            ? 'Contract confirmed. The case is now with the PS office.'
            : 'Case returned to the CMO with a query.');
    }

    /** Slice 10d: T9 (grant) or T10 (return_to_cmo with a return_kind). First decision wins. */
    public function psDecision(Request $request, ProcurementCase $procurementCase, RecordPsDecision $record): RedirectResponse
    {
        $min = RecordPsDecision::REASON_MIN;
        $max = RecordPsDecision::REASON_MAX;
        $return = RecordPsDecision::RETURN_TO_CMO;

        $validated = $this->validateForm($request, [
            'decision' => ['required', 'string', 'in:'.implode(',', RecordPsDecision::DECISIONS)],
            'return_kind' => ['nullable', 'string', "required_if:decision,{$return}", 'in:'.implode(',', ReturnKind::values())],
            // The 10-character minimum applies to a return only; RecordPsDecision checks it.
            'reason' => ['nullable', 'string', "max:{$max}", "required_if:decision,{$return}"],
        ], [
            'decision.required' => 'Choose a decision.',
            'decision.in' => 'Choose a decision.',
            'return_kind.required_if' => 'Choose whether the query is legal-related or technical.',
            'return_kind.in' => 'Choose whether the query is legal-related or technical.',
            'reason.required_if' => "Give a reason of {$min} to {$max} characters.",
            'reason.max' => "The reason can be at most {$max} characters.",
        ]);

        $result = $record->handle(
            $procurementCase,
            $request->user(),
            $validated['decision'],
            $validated['reason'] ?? null,
            $validated['return_kind'] ?? null,
        );

        if ($result->already) {
            return back()->with('info', 'The PS decision was already recorded ('.$result->detail.') by '.$result->byLine().'.');
        }

        return back()->with('success', $validated['decision'] === RecordPsDecision::GRANT
            ? 'Non-objection granted.'
            : 'Case returned to the CMO with a query.');
    }

    /** Slice 10f: T13. Dates are checked (not in the future) by IssueLetter. */
    public function issueLetter(Request $request, ProcurementCase $procurementCase, IssueLetter $issue): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'letter_date' => ['required', 'string', 'date_format:Y-m-d'],
            'letter_reference' => ['nullable', 'string', 'max:'.IssueLetter::REFERENCE_MAX],
            'emailed_on' => ['nullable', 'string', 'date_format:Y-m-d'],
            'hardcopy_sent_on' => ['nullable', 'string', 'date_format:Y-m-d'],
        ], [
            'letter_date.required' => 'Enter the date on the letter.',
            'letter_date.date_format' => 'Enter the date on the letter.',
            'letter_reference.max' => 'The reference can be at most '.IssueLetter::REFERENCE_MAX.' characters.',
            'emailed_on.date_format' => 'Enter the date the letter was emailed.',
            'hardcopy_sent_on.date_format' => 'Enter the date the hardcopy was sent.',
        ]);

        $result = $issue->handle(
            $procurementCase,
            $request->user(),
            $validated['letter_date'],
            $validated['letter_reference'] ?? null,
            $validated['emailed_on'] ?? null,
            $validated['hardcopy_sent_on'] ?? null,
        );

        if ($result->already) {
            return back()->with('info', 'The letter was already recorded as issued by '.$result->byLine().'.');
        }

        return back()->with('success', 'Letter recorded as issued.');
    }

    /** Slice 10f: T14. */
    public function closeCase(Request $request, ProcurementCase $procurementCase, CloseCase $close): RedirectResponse
    {
        $result = $close->handle($procurementCase, $request->user());

        if ($result->already) {
            return back()->with('info', 'This case was already closed by '.$result->byLine().'.');
        }

        return back()->with('success', 'Case closed.');
    }

    /** TERMINAL-1: T15, SUBMITTED | CMO_INTAKE | IN_REVIEW -> WITHDRAWN. Irreversible. */
    public function withdraw(Request $request, ProcurementCase $procurementCase, EndCase $end): RedirectResponse
    {
        $validated = $this->validateForm($request, self::endRules(), self::endMessages());

        $result = $end->withdraw($procurementCase, $request->user(), $validated['reason'], $validated['vendor_message'] ?? null);

        if ($result->already) {
            return back()->with('info', 'This case was already withdrawn by '.$result->byLine().'.');
        }

        return back()->with('success', 'Case withdrawn.');
    }

    /** TERMINAL-1: T16, WITH_PS | RETURNED_TO_CMO -> REJECTED_FINAL, on the PS's instruction. Irreversible. */
    public function rejectFinal(Request $request, ProcurementCase $procurementCase, EndCase $end): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            ...self::endRules(),
            'on_ps_instruction' => ['accepted'],
        ], [
            ...self::endMessages(),
            'on_ps_instruction.accepted' => 'Confirm that the Permanent Secretary instructed this rejection.',
        ]);

        $result = $end->rejectFinal($procurementCase, $request->user(), $validated['reason'], $validated['vendor_message'] ?? null, true);

        if ($result->already) {
            return back()->with('info', 'This case was already rejected by '.$result->byLine().'.');
        }

        return back()->with('success', 'Case rejected (final).');
    }

    /** @return array<string, list<string>> */
    private static function endRules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.EndCase::REASON_MAX],
            'vendor_message' => ['nullable', 'string', 'max:'.EndCase::MESSAGE_MAX],
        ];
    }

    /** @return array<string, string> */
    private static function endMessages(): array
    {
        return [
            'reason.required' => 'Reason is required.',
            'reason.max' => 'Reason needs to be '.EndCase::REASON_MAX.' characters or fewer.',
            'vendor_message.max' => 'Message to vendor needs to be '.EndCase::MESSAGE_MAX.' characters or fewer.',
        ];
    }

    /** Slice 10e: T11 (technocrats), T12 (legal) or T17 (ps) from RETURNED_TO_CMO. */
    public function routeOnward(Request $request, ProcurementCase $procurementCase, RouteReturnedCase $route): RedirectResponse
    {
        $min = RouteReturnedCase::NOTE_MIN;
        $max = RouteReturnedCase::NOTE_MAX;
        $validated = $this->validateForm($request, [
            'destination' => ['required', 'string', 'in:'.implode(',', RouteReturnedCase::DESTINATIONS)],
            // The 10-character minimum is checked by RouteReturnedCase after trimming.
            'note' => ['required', 'string', "max:{$max}"],
        ], [
            'destination.required' => 'Choose where to send the case.',
            'destination.in' => 'Choose where to send the case.',
            'note.required' => "Give a note of {$min} to {$max} characters.",
            'note.max' => "The note can be at most {$max} characters.",
        ]);

        $result = $route->handle(
            $procurementCase,
            $request->user(),
            $validated['destination'],
            $validated['note'],
        );

        if ($result->already) {
            return back()->with('info', 'This case was already sent onward ('.$result->detail.') by '.$result->byLine().'.');
        }

        return back()->with('success', 'Case sent onward: '.$result->case->status->label().'.');
    }

    /**
     * @param  list<string>  $outcomes
     * @param  array<string, list<string>>  $extraRules  more fields for one desk (funding: vote_number)
     * @param  array<string, string>  $extraMessages
     * @return array{outcome: string, reason?: string|null, vote_number?: string|null}
     */
    private function outcomeInput(Request $request, array $outcomes, string $negative, array $extraRules = [], array $extraMessages = []): array
    {
        $min = RecordReviewOutcome::REASON_MIN;
        $max = RecordReviewOutcome::REASON_MAX;

        return $this->validateForm($request, [
            'outcome' => ['required', 'string', 'in:'.implode(',', $outcomes)],
            // The 10-character minimum applies to negative outcomes only; RecordReviewOutcome checks it.
            'reason' => ['nullable', 'string', "max:{$max}", "required_if:outcome,{$negative}"],
            ...$extraRules,
        ], [
            ...$extraMessages,
            'outcome.required' => 'Choose an outcome.',
            'outcome.in' => 'Choose an outcome.',
            'reason.required_if' => "Give a reason of {$min} to {$max} characters.",
            'reason.max' => "The reason can be at most {$max} characters.",
        ]);
    }

    public function markHardcopy(Request $request, ProcurementCase $procurementCase, RecordHardcopy $hardcopy): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'received_on' => ['required', 'date_format:Y-m-d'],
        ], [
            'received_on.required' => 'Enter the date the hardcopy was received.',
            'received_on.date_format' => 'Enter the date the hardcopy was received.',
        ]);

        $hardcopy->mark($procurementCase, $request->user(), $validated['received_on']);

        return back()->with('success', 'Hardcopy recorded as received.');
    }

    /** Kyle, 2026-12-08: the CMO sets Critical, Vital or Essential. */
    public function setPriority(Request $request, ProcurementCase $procurementCase, SetCasePriority $priority): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'priority' => ['required', Rule::enum(CasePriority::class)],
        ], [
            'priority.required' => 'Choose Critical, Vital or Essential.',
            'priority.enum' => 'Choose Critical, Vital or Essential.',
        ]);

        $set = $priority->set($procurementCase, $request->user(), CasePriority::from($validated['priority']));

        return back()->with('success', 'Priority set to '.$set->priority?->label().'.');
    }

    public function reverseHardcopy(Request $request, ProcurementCase $procurementCase, RecordHardcopy $hardcopy): RedirectResponse
    {
        $validated = $this->validateForm($request, [
            'reason' => ['required', 'string', 'min:'.RecordHardcopy::REASON_MIN, 'max:'.RecordHardcopy::REASON_MAX],
        ]);

        $hardcopy->reverse($procurementCase, $request->user(), $validated['reason']);

        return back()->with('success', 'Hardcopy record removed.');
    }

    /**
     * FORM-SAVE-1 (A5e): every staff action form validates through the same
     * wording layer: the action's own messages first, then StaffFormMessages'
     * fallbacks, with fields named as the screen shows them.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    private function validateForm(Request $request, array $rules, array $messages = []): array
    {
        return $request->validate($rules, [...StaffFormMessages::FALLBACK, ...$messages], StaffFormMessages::ATTRIBUTES);
    }
}
