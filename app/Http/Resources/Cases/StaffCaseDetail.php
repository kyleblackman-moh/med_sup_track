<?php

namespace App\Http\Resources\Cases;

use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\DocumentPurpose;
use App\Enums\DocumentVisibility;
use App\Enums\Permission;
use App\Enums\ReturnKind;
use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;
use App\Enums\Role;
use App\Enums\ScanStatus;
use App\Enums\TrackStatus;
use App\Http\Controllers\DocumentController;
use App\Http\Resources\Requests\RequestDetailResource;
use App\Http\Resources\Requests\RequestSummary;
use App\Models\CaseAssignment;
use App\Models\CaseQuotation;
use App\Models\CaseRetractionSnapshot;
use App\Models\CaseTrackEvent;
use App\Models\CaseTransition;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Models\User;
use App\Policies\CaseAccess;
use App\Queries\QueryAccess;
use App\Queries\QueryView;
use App\Submissions\ExpiryRisk;
use App\Support\Display;
use App\Workflow\Actions\EndCase;
use App\Workflow\Actions\PrepareFile;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\Actions\RecordLegalDecision;
use App\Workflow\Actions\RecordPsDecision;
use App\Workflow\Actions\RouteReturnedCase;
use App\Workflow\Actions\SendToLegal;
use App\Workflow\Actions\SetCasePriority;
use App\Workflow\FileTracking;
use App\Workflow\FundingTicks;
use App\Workflow\NextStep;
use App\Workflow\Sends\CaseSends;
use App\Workflow\ShortProcess;
use App\Workflow\StageWording;
use App\Workflow\TrackCalculator;
use App\Workflow\TransitionRules;
use App\Workflow\ViewerScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Props for the read-only staff case view (slice 9a), built field by field.
 *
 * - Requisition content comes from RequestDetailResource::requisitionContent,
 *   the same server-side figures the vendor sees.
 * - Quotation technical_* fields are left out for everyone (decision B).
 * - Documents: current and CLEAN only; never storage keys, hashes, mime or
 *   scan internals.
 */
final class StaffCaseDetail
{
    /** Kyle, 2026-12-04: the History divider text at the retraction row (Task 8 draws it). */
    public const RETRACTED_DIVIDER = 'Retracted by the vendor, earlier round above';

    /**
     * Kyle, 2026-12-16: the checks the page repeats for every message, file and panel, asked once
     * and kept for this case object (CaseMemo). For showing the page only: an action loads its own
     * case and is checked afresh.
     */
    public static function load(ProcurementCase $case, User $user): void
    {
        CaseAccess::load($user, [$case]);
        foreach (ReviewDesk::cases() as $desk) {
            TrackCalculator::load([$case], $desk);
        }
        QueryAccess::loadRaisableRoutes($user, $case);
    }

    /** The props the page refreshes by itself while something is sent or checked (PageRefresh). */
    public const REFRESHED = ['flow', 'documents'];

    /**
     * Those props alone, exactly as for() sends them.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public static function parts(ProcurementCase $case, User $user, array $names): array
    {
        CaseAccess::load($user, [$case]);

        return array_intersect_key([
            'flow' => fn () => CaseFlow::for($case, $user),
            'documents' => fn () => self::documents($case, $user),
        ], array_flip($names));
    }

    public static function for(ProcurementCase $case, User $user): array
    {
        $case->loadMissing([
            'organisation:id,name', 'procurementType',
            'requisition', 'quotations', 'tenderAwards', 'purchaseOrders', 'previousOrders', 'stockExpiries',
        ]);

        $canForward = $case->status === CaseStatus::CMO_INTAKE
            && TransitionRules::find(CaseStatus::CMO_INTAKE, CaseStatus::IN_REVIEW) !== null // off in the short process
            && Gate::forUser($user)->allows('act', [$case, Permission::CaseRouteToReview->value]);
        $reviewForms = self::reviewForms($case, $user);
        // Kyle, 2026-12-10: the short process hides Where Is The File, History and Raise Query.
        $short = ShortProcess::covers($case);
        $queries = QueryView::forStaff($case, $user);

        // Slice 10c: the same checks PrepareFile, SendToLegal and RecordLegalDecision run.
        // Kyle, 2026-12-03 (Group D2): Create File Number shows once the gate passes (In review)
        // or on a case already Ready for file.
        $canPrepare = ($case->status === CaseStatus::READY_FOR_FILE
                || ($case->status === CaseStatus::IN_REVIEW && TransitionRules::gateMissing($case) === []))
            && Gate::forUser($user)->allows('act', [$case, Permission::FilePrepare->value]);
        $canSendToLegal = $case->status === CaseStatus::FILE_PREPARED
            && Gate::forUser($user)->allows('act', [$case, Permission::FilePrepare->value]);
        $canDecide = $case->status === CaseStatus::WITH_LEGAL
            && Gate::forUser($user)->allows('act', [$case, Permission::LegalConfirm->value])
            && RecordLegalDecision::isAssigned($case, $user);
        // Slice 10d: the same check RecordPsDecision runs.
        $canPsDecide = $case->status === CaseStatus::WITH_PS
            && Gate::forUser($user)->allows('act', [$case, Permission::NonObjectionGrant->value]);
        // Slice 10e: the same checks RouteReturnedCase runs.
        $canRoute = RouteReturnedCase::canRoute($case, $user);
        // Slice 10f: the same checks IssueLetter and CloseCase run.
        $canIssueLetter = $case->status === CaseStatus::NON_OBJECTION_GRANTED
            && Gate::forUser($user)->allows('act', [$case, Permission::LetterIssue->value]);
        $canClose = $case->status === CaseStatus::LETTER_ISSUED
            && Gate::forUser($user)->allows('act', [$case, Permission::LetterIssue->value]);

        return [
            'query_only' => false,
            'case' => [
                ...StaffCaseSummary::fields($case),
                'item_description' => $case->requisition?->item_description,
                'category' => $case->procurementType?->category?->value, // null for AD_HOC
                // Slice 10c: staff only (the vendor DTOs never carry it).
                'file_no' => $case->file_no,
                ...RequestDetailResource::requisitionContent($case, forStaff: true),
            ],
            // Slice 10c: the prepare-file form's starting value (config cases.file_no_prefix).
            // Slice 10e: the case's existing file number when it has one (a second round), else the config prefix.
            // NEXT-STEP-1: the Next Step card (staff only; the vendor DTOs never carry it).
            'next_step' => NextStep::for($case, $user),
            // Kyle, 2026-12-10: the CMO's guided read (Vendor, CMO, Vendor); null for everyone else.
            'flow' => CaseFlow::for($case, $user),
            // Kyle, 2026-12-03: the next running number in the series (PrepareFile::suggest), editable.
            'file_no_default' => $canPrepare ? (filled($case->file_no) ? (string) $case->file_no : PrepareFile::suggest()) : null,
            'legal_form' => $canDecide ? [
                'decisions' => array_map(fn (string $d) => [
                    'value' => $d,
                    'label' => $d === RecordLegalDecision::CONFIRMED ? 'Contract confirmed' : 'Return to CMO with a query',
                    'needs_reason' => $d === RecordLegalDecision::RETURN_TO_CMO,
                    'next' => $d === RecordLegalDecision::RETURN_TO_CMO ? 'The file returns to the '.StageWording::CMO_OFFICE.'.' : 'The file goes to the '.StageWording::PS_OFFICE.'.',
                ], RecordLegalDecision::DECISIONS),
            ] : null,
            'returned' => self::returned($case),
            // Slice 10d: the PS decision form (only for a user who may decide now),
            // the latest PS outcome (replaces the form once decided), and the grant line.
            'ps_form' => $canPsDecide ? [
                'decisions' => [
                    ['value' => RecordPsDecision::GRANT, 'label' => 'Grant non-objection', 'needs_reason' => false, 'next' => 'The file returns to the '.StageWording::CMO_OFFICE.' to issue the letter.'],
                    ['value' => RecordPsDecision::RETURN_TO_CMO, 'label' => 'Return to CMO with a query', 'needs_reason' => true, 'next' => 'The file returns to the '.StageWording::CMO_OFFICE.'.'],
                ],
                'kinds' => array_map(fn (ReturnKind $k) => ['value' => $k->value, 'label' => $k->label()], ReturnKind::cases()),
            ] : null,
            'ps_outcome' => $canPsDecide ? null : self::psOutcome($case),
            'granted' => self::granted($case),
            // Slice 10e: the Send onward panel, only for a user who may route this returned case now.
            'route_panel' => $canRoute ? self::routePanel($case, $user) : null,
            // Slice 10f: the recorded letter (staff only), and the latest date the issue form accepts.
            'letter' => self::letter($case),
            'letter_dates' => $canIssueLetter ? ['today' => CarbonImmutable::now(RecordHardcopy::TIMEZONE)->toDateString()] : null,
            'hardcopy' => self::hardcopy($case),
            // Bounds for the date input; the server re-checks both.
            'hardcopy_dates' => [
                'today' => CarbonImmutable::now(RecordHardcopy::TIMEZONE)->toDateString(),
                'earliest' => null, // Kyle, 2026-12-07: any past date
            ],
            'documents' => self::documents($case, $user),
            // V2-3: the one RequestSummary (as the vendor sees it, with the staff document rules);
            // null for the old Pharm and Non-Pharm types, which keep RequisitionView.
            // NEXT part 5: without Documents; the case page has its own document list with actions.
            'summary' => RequestSummary::for($case, $user, forStaff: true, withDocuments: false),
            // Kyle, 2026-11-26: the figures CAB confirms funding on, at the top of Request Details.
            'funding_summary' => $user->can(ReviewDesk::Funding->permission()->value) ? self::fundingSummary($case) : null,
            // Kyle, 2026-11-23: stock may expire before use (advisory; ExpiryRisk::flag). Null when nothing to flag.
            'expiry_flag' => ExpiryRisk::flag($case),
            // Kyle, 2026-12-03 (Group E): History and Where Is The File are not sent to
            // Technocrats, CAB or Legal (case.history.view, tracking.view), so the page has nothing to show.
            'timeline' => ! $short && $user->can(Permission::CaseHistoryView->value) ? self::timeline($case) : null,
            // Kyle, 2026-11-24: the Where Is The File tab: where the file is, days per unit and every stage visit.
            // Kyle, 2026-11-26: "Where Is The File" adds the lanes (FileTracking::path).
            // Kyle, 2026-11-26: a Technocrat, CAB or Legal officer sees the times of their own part only (ViewerScope).
            'tracking' => $short || ! $user->can(Permission::TrackingView->value) ? null : (function () use ($case, $user) {
                $stages = FileTracking::timeline($case);

                return FileTracking::forViewer([
                    ...FileTracking::units(CaseTransition::query()->where('case_id', $case->getKey())->orderBy('created_at')->orderBy('id')->get()),
                    'stages' => $stages,
                    'path' => FileTracking::path($case, $stages),
                ], ViewerScope::lanes($user));
            })(),
            'assignments' => $user->can(Permission::CaseHistoryView->value) ? self::assignments($case) : [],
            'gate' => self::gate($case),
            // Slice 10b: the outcome forms this user may use (empty for everyone else).
            'review_forms' => $reviewForms,
            // OVERNIGHT-2 (D2): the queries this user may see, and the routes they may raise one on.
            'queries' => $short ? [...$queries, 'raise' => null] : $queries,
            // A page prop named "can" replaces the shared one, so the shared
            // navigation flags are repeated here (as in RequestController).
            'can' => [
                'requests' => $user->can(Permission::CaseSubmit->value),
                'cases' => Gate::forUser($user)->allows('viewStaffCases', ProcurementCase::class),
                'download_documents' => $user->can(Permission::DocumentDownload->value),
                // Slice 9b actions: the same policy checks the services run.
                // (Kyle, 2026-12-03: intake is automatic on submit; there is no intake action.)
                'record_hardcopy' => in_array($case->status, RecordHardcopy::STATUSES, true)
                    && Gate::forUser($user)->allows('act', [$case, Permission::HardcopyConfirm->value]),
                // Slice 10a: the same check ForwardForReview runs.
                'forward_for_review' => $canForward,
                // Slice 10b: the same checks RecordReviewOutcome runs.
                'record_review' => $reviewForms !== [],
                // Kyle, 2026-12-03: Create File Number (Mark Ready for File is gone).
                'prepare_file' => $canPrepare,
                'send_to_legal' => $canSendToLegal,
                'record_legal_decision' => $canDecide,
                'record_ps_decision' => $canPsDecide,
                'route_onward' => $canRoute,
                'issue_letter' => $canIssueLetter,
                'close_case' => $canClose,
                // TERMINAL-1: the same checks EndCase (CaseTransitionService) runs.
                'withdraw' => EndCase::canWithdraw($user, $case),
                'reject_final' => EndCase::canRejectFinal($user, $case),
                // Kyle, 2026-12-08: the same check SetCasePriority runs (the CMO only).
                'set_priority' => SetCasePriority::allowed($user, $case),
            ],
            // Kyle, 2026-12-08: the choices, for the user who may set the priority.
            'priority_options' => SetCasePriority::allowed($user, $case)
                ? array_map(fn (CasePriority $p) => $p->toArray(), CasePriority::cases())
                : [],
            // TERMINAL-1: why a withdrawn or rejected case ended (staff see the reason).
            'ended' => self::ended($case),
        ];
    }

    /**
     * TERMINAL-1: null unless the case is WITHDRAWN or REJECTED_FINAL. From the
     * transition into that status: who, when, the internal reason, the message
     * the vendor was given and (for a rejection) the PS-instruction flag.
     *
     * @return array{label: string, by: string|null, at: string|null, at_label: string|null, reason: string|null, vendor_message: string, on_ps_instruction: bool|null}|null
     */
    private static function ended(ProcurementCase $case): ?array
    {
        if ($case->status !== CaseStatus::WITHDRAWN && $case->status !== CaseStatus::REJECTED_FINAL) {
            return null;
        }

        $row = CaseTransition::query()->with('actor:id,name')
            ->where('case_id', $case->getKey())
            ->where('to_status', $case->status->value)
            ->orderByDesc('id')
            ->first();

        return [
            'label' => $case->status->label(),
            'by' => $row?->actor?->name,
            'at' => $row?->created_at?->copy()->utc()->toIso8601ZuluString(),
            'at_label' => $row?->created_at?->copy()->setTimezone('America/Port_of_Spain')->format('j M Y, g:i a'),
            'reason' => $row?->reason,
            'vendor_message' => filled($row?->external_message) ? (string) $row->external_message : EndCase::NO_DETAILS,
            'on_ps_instruction' => $row?->on_ps_instruction,
        ];
    }

    /**
     * WORKFLOW-2 (R3): the page for an officer the CMO named on a forward who
     * is not assigned to the case: the header (no item description) and the
     * queries they are a party to. Every other key is present but empty, so
     * the page shape is the same; nothing else of the case is sent. React
     * shows only the header and Queries when query_only is true.
     *
     * @return array<string, mixed>
     */
    public static function queryOnly(ProcurementCase $case, User $user): array
    {
        $case->loadMissing(['organisation:id,name', 'procurementType']);

        return [
            'query_only' => true,
            // Kyle, 2026-12-09: url_key is the bare id here: the address never names the item to a query-only viewer.
            'case' => [...StaffCaseSummary::fields($case), 'url_key' => (string) $case->getKey(), 'item_description' => null, 'category' => null, 'file_no' => null],
            'next_step' => null,
            'flow' => null,
            'file_no_default' => null,
            'legal_form' => null,
            'returned' => null,
            'ps_form' => null,
            'ps_outcome' => null,
            'granted' => null,
            'route_panel' => null,
            'letter' => null,
            'letter_dates' => null,
            'hardcopy' => null,
            'hardcopy_dates' => null,
            'documents' => [],
            'summary' => null,
            'funding_summary' => null,
            'timeline' => null,
            'tracking' => null,
            'assignments' => [],
            'gate' => null,
            'review_forms' => [],
            'ended' => null,
            'priority_options' => [],
            'queries' => QueryView::forStaff($case, $user),
            'can' => [
                'requests' => $user->can(Permission::CaseSubmit->value),
                'cases' => Gate::forUser($user)->allows('viewStaffCases', ProcurementCase::class),
                ...array_fill_keys([
                    'download_documents', 'record_hardcopy', 'forward_for_review', 'record_review',
                    'prepare_file', 'send_to_legal', 'record_legal_decision',
                    'record_ps_decision', 'route_onward', 'issue_letter', 'close_case',
                    'withdraw', 'reject_final', 'set_priority',
                ], false),
            ],
        ];
    }

    /**
     * The "returned to CMO" banner (slice 10c): null unless the case is
     * RETURNED_TO_CMO. From the latest transition into that status; the source
     * comes from its from_status (CaseStatus::returnedBySource). Staff only.
     */
    /**
     * Kyle, 2026-11-26: what CAB needs to confirm funding, in one place: the
     * drug, its DIN, the recommended supplier, quantity and unit price, and the
     * money (QuotationPrice, never typed). The total is the case's total cost
     * (every recommended quotation, VAT included). Null without a recommended
     * quotation.
     *
     * @return array{fields: list<array{label: string, value: string}>, total: array{label: string, value: string}}|null
     */
    private static function fundingSummary(ProcurementCase $case): ?array
    {
        $case->loadMissing(['requisition', 'quotations']);
        $recommended = $case->recommendedQuotations();
        if ($recommended->isEmpty()) {
            return null;
        }

        // Kyle, 2026-12-15: more than one may be recommended; each then has its own numbered figures.
        $quotes = $recommended->flatMap(function (CaseQuotation $q, int $i) use ($recommended) {
            $n = $recommended->count() > 1 ? ' '.($i + 1) : '';
            $price = $q->recommendedPrice();

            return [
                ['label' => 'Recommended Supplier'.$n, 'value' => Display::text($q->supplier_name)],
                ['label' => 'Quantity'.$n, 'value' => Display::quantity($q->quantityToBuy())],
                ['label' => 'Unit Price'.$n, 'value' => Display::price($q->unit_price)],
                ['label' => 'Subtotal'.$n, 'value' => Display::money($price['subtotal'] ?? null)],
                ['label' => 'VAT'.$n, 'value' => Display::money($price['vat'] ?? null)],
            ];
        })->all();

        return [
            'fields' => [
                ['label' => 'Drug', 'value' => Display::text($case->requisition?->item_description)],
                ['label' => 'DIN', 'value' => Display::text($case->requisition?->din)],
                ...$quotes,
            ],
            'total' => ['label' => 'Total Cost Incl. VAT', 'value' => Display::money($case->totalCost())],
        ];
    }

    private static function returned(ProcurementCase $case): ?array
    {
        if ($case->status !== CaseStatus::RETURNED_TO_CMO) {
            return null;
        }

        $row = CaseTransition::query()->with('actor:id,name')
            ->where('case_id', $case->getKey())
            ->where('to_status', CaseStatus::RETURNED_TO_CMO->value)
            // By id only, like RouteReturnedCase::latestReturn and the T17 guard.
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'source' => $row->from_status?->returnedBySource(),
            // Slice 10d: "legal-related query" / "technical query" on a PS return; null otherwise.
            'kind' => $row->return_kind?->queryLabel(),
            'reason' => $row->reason,
            'by' => $row->actor?->name,
            'at' => $row->created_at?->copy()->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * The Send onward side panel (slice 10e). Only the destinations this user
     * may choose now, the suggested one, a plain sentence for each, the eligible
     * Technocrats (when Technocrats is offered) and the last 8 history rows,
     * newest first. No funding amounts, no quotation data.
     */
    private static function routePanel(ProcurementCase $case, User $user): array
    {
        $destinations = RouteReturnedCase::destinationsFor($case, $user);
        $legalNames = CaseAssignment::query()->with('user:id,name')
            ->where('case_id', $case->getKey())
            ->where('purpose', SendToLegal::PURPOSE)
            ->whereNotNull('user_id')
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->orderBy('id')->get()
            ->map(fn (CaseAssignment $a) => $a->user?->name)->filter()->unique()->values()->all();

        $options = array_map(fn (string $d) => match ($d) {
            RouteReturnedCase::TECHNOCRATS => [
                'value' => $d,
                'label' => StageWording::ROUTE_DESTINATIONS[$d],
                'consequence' => 'The case returns to In review. The technical review restarts with everyone in the Technocrats unit; funding and hardcopy stay as recorded.',
                'available' => true,
            ],
            RouteReturnedCase::LEGAL => [
                'value' => $d,
                'label' => StageWording::ROUTE_DESTINATIONS[$d],
                'consequence' => $legalNames === []
                    ? RouteReturnedCase::NO_LEGAL_OFFICER.'.'
                    : 'The case goes back to With Legal, to the Legal Unit.',
                'available' => $legalNames !== [],
            ],
            RouteReturnedCase::PS => [
                'value' => $d,
                'label' => StageWording::ROUTE_DESTINATIONS[$d],
                'consequence' => 'The case goes back to the '.StageWording::PS_OFFICE.' for a decision.',
                'available' => true,
            ],
        }, $destinations);
        // NEXT-STEP-1: the confirm button names the destination.
        $options = array_map(fn (array $o) => [...$o, 'button' => 'Send to '.$o['label']], $options);

        $available = array_values(array_filter($options, fn (array $o) => $o['available']));
        $suggested = RouteReturnedCase::suggested($case);
        if (! in_array($suggested, array_column($available, 'value'), true)) {
            $suggested = $available[0]['value'] ?? null;
        }
        $suggestedLabel = collect($options)->firstWhere('value', $suggested)['label'] ?? null;

        return [
            'destinations' => $options,
            'suggested' => $suggested,
            'suggested_line' => $suggestedLabel !== null ? "Suggested: {$suggestedLabel}" : null,
            'note_min' => RouteReturnedCase::NOTE_MIN,
            'note_max' => RouteReturnedCase::NOTE_MAX,
            'timeline' => array_slice(array_reverse(self::timeline($case)), 0, 8),
        ];
    }

    /**
     * "Letter issued: dated ..., reference ..., emailed on ..., hardcopy sent
     * on ..., recorded by ..., on ..." (slice 10f): null unless the case is
     * LETTER_ISSUED or CLOSED and a letter is on record. Staff only.
     */
    private static function letter(ProcurementCase $case): ?array
    {
        if (! in_array($case->status, [CaseStatus::LETTER_ISSUED, CaseStatus::CLOSED], true) || $case->letter_date === null) {
            return null;
        }

        return [
            'date' => $case->letter_date->toDateString(),
            'reference' => $case->letter_reference,
            'emailed_on' => $case->letter_emailed_on?->toDateString(),
            'hardcopy_sent_on' => $case->letter_hardcopy_sent_on?->toDateString(),
            'recorded_by' => User::query()->whereKey($case->letter_recorded_by)->value('name'),
            'recorded_at' => $case->letter_recorded_at?->copy()->utc()->toIso8601ZuluString(),
            // Kyle, 2026-12-11: View Letter, the PDF that was sent (null for one recorded by hand).
            'document_id' => CaseSends::issuedLetter($case)?->id,
        ];
    }

    /**
     * "Non-objection granted by <name>, <date>" plus the optional note (slice
     * 10d): null unless the case is NON_OBJECTION_GRANTED. Staff only.
     */
    private static function granted(ProcurementCase $case): ?array
    {
        if ($case->status !== CaseStatus::NON_OBJECTION_GRANTED) {
            return null;
        }

        $row = RecordPsDecision::latestRow($case);
        if ($row === null || $row->to_status !== CaseStatus::NON_OBJECTION_GRANTED) {
            return null;
        }

        return [
            'by' => $row->actor?->name,
            'at' => $row->created_at?->copy()->utc()->toIso8601ZuluString(),
            'note' => $row->reason,
        ];
    }

    /**
     * The latest PS decision as a plain statement (outcome, who, when), shown
     * in the Actions tab in place of the form. Null when there is none.
     */
    private static function psOutcome(ProcurementCase $case): ?array
    {
        $row = RecordPsDecision::latestRow($case);

        return $row === null ? null : [
            'outcome' => RecordPsDecision::outcomeLabel($row),
            'by' => $row->actor?->name,
            'at' => $row->created_at?->copy()->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * The gate tracker (slice 10b; was the 10a Review progress panel). Null
     * before the case is sent for review. Three rows: technical and funding with
     * each assigned reviewer's latest outcome (the reason of a negative outcome
     * is included: this DTO is staff-only), and hardcopy. `open` and `missing`
     * come from TransitionRules::gateMissing, the same check the T4 guard runs.
     * No deadlines, no lateness.
     */
    private static function gate(ProcurementCase $case): ?array
    {
        if ($case->technical_track === null && $case->funding_track === null) {
            return null;
        }

        $rows = array_map(function (ReviewDesk $desk) use ($case) {
            $track = $case->{$desk->track()};

            return [
                'key' => $desk->value,
                'label' => $desk->label(),
                'done' => $track === $desk->positiveTrack(),
                'state' => $track instanceof TrackStatus ? $track->label() : 'Not started',
                'reviewers' => TrackCalculator::reviewers($case, $desk)->map(fn (array $r) => [
                    'name' => $r['assignment']->user?->name,
                    'outcome' => $r['latest']?->label(),
                    'recorded_at' => $r['latest']?->created_at?->copy()->utc()->toIso8601ZuluString(),
                    'reason' => $r['latest'] !== null && $r['latest']->outcome->isNegative() ? $r['latest']->reason : null,
                    'vote_number' => $r['latest']?->vote_number, // Kyle, 2026-12-02 (staff-only DTO)
                ])->values()->all(),
                // Backlog, 2026-11-25: every outcome recorded on this desk, oldest first (the CAB status history).
                'history' => self::trackHistory($case, $desk),
                'received_on' => null,
                'recorded_by' => null,
                'recorded_at' => null,
            ];
        }, ReviewDesk::cases());

        $hardcopy = self::hardcopy($case);
        $rows[] = [
            'key' => 'hardcopy',
            'label' => 'Hardcopy Received',
            'done' => $case->hardcopyReceived(),
            'state' => $case->hardcopyReceived() ? 'Received' : 'Not received',
            'reviewers' => [],
            'history' => [],
            'received_on' => $hardcopy['received_on'] ?? null,
            'recorded_by' => $hardcopy['recorded_by'] ?? null,
            'recorded_at' => $hardcopy['recorded_at'] ?? null,
        ];

        $inReview = $case->status === CaseStatus::IN_REVIEW;
        $missing = TransitionRules::gateMissing($case);

        return [
            'rows' => $rows,
            'open' => $inReview && $missing === [],
            'missing' => $inReview ? PrepareFile::gateMessages($missing) : [],
        ];
    }

    /**
     * Every outcome on one desk, oldest first, from the insert-only
     * case_track_events (a changed outcome is a new row, so this is the full
     * history). Staff-only DTO: the reason of a negative outcome is included,
     * as on the reviewer rows.
     *
     * @return list<array{outcome: string, by: string|null, at: string|null, reason: string|null, vote_number: string|null}>
     */
    private static function trackHistory(ProcurementCase $case, ReviewDesk $desk): array
    {
        return CaseTrackEvent::query()
            ->where('case_id', $case->getKey())
            ->where('track', $desk->value)
            ->with('actor:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (CaseTrackEvent $e) => [
                'outcome' => $e->label(),
                'by' => $e->actor?->name,
                'at' => $e->created_at?->copy()->utc()->toIso8601ZuluString(),
                'reason' => $e->outcome->isNegative() ? $e->reason : null,
                'vote_number' => $e->vote_number,
            ])
            ->values()
            ->all();
    }

    /**
     * The outcome forms this user may use: one per desk where they hold the
     * permission (CasePolicy::act) AND an active assignment, while IN_REVIEW.
     * The same checks RecordReviewOutcome runs. Includes their current outcome.
     *
     * @return list<array<string, mixed>>
     */
    private static function reviewForms(ProcurementCase $case, User $user): array
    {
        if ($case->status !== CaseStatus::IN_REVIEW) {
            return [];
        }

        $forms = [];
        foreach (ReviewDesk::cases() as $desk) {
            if (! TrackCalculator::canRecordReview($case, $user, $desk)) {
                continue;
            }

            $latest = TrackCalculator::reviewers($case, $desk)[(int) $user->getKey()]['latest'];
            $forms[] = [
                'track' => $desk->value,
                'label' => $desk->label(),
                // Kyle, 2026-12-03 (Group E): funding is three tick boxes in any combination
                // (FundingTicks); the form sends funds_available, verified_by_accounts, virement_required.
                'outcomes' => $desk === ReviewDesk::Funding ? [] : array_map(
                    fn (ReviewOutcome $o) => ['value' => $o->value, 'label' => $o->label(), 'positive' => $o->isPositive()],
                    $desk->outcomes(),
                ),
                'current' => $latest === null ? null : [
                    'outcome' => $latest->outcome->value,
                    'label' => $latest->label(),
                    'ticks' => $desk === ReviewDesk::Funding ? FundingTicks::fromEvent($latest)->toArray() : null,
                    'reason' => $latest->reason,
                    'vote_number' => $latest->vote_number,
                    'recorded_at' => $latest->created_at?->copy()->utc()->toIso8601ZuluString(),
                ],
            ];
        }

        return $forms;
    }

    /** Received date, who recorded it and when; null when not received. */
    private static function hardcopy(ProcurementCase $case): ?array
    {
        if (! $case->hardcopyReceived()) {
            return null;
        }

        return [
            'received_on' => $case->hardcopy_received_on->toDateString(),
            'recorded_by' => User::query()->whereKey($case->hardcopy_received_by)->value('name'),
            'recorded_at' => $case->hardcopy_received_at?->copy()->utc()->toIso8601ZuluString(),
        ];
    }

    private static function documents(ProcurementCase $case, User $user): array
    {
        $gate = Gate::forUser($user);
        $labels = ProcurementTypeDocument::where('procurement_type_id', $case->procurement_type_id)
            ->get(['purpose', 'label'])
            ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->purpose->value => $d->label]);

        return Document::query()->current()
            ->where('case_id', $case->getKey())
            ->where('scan_status', ScanStatus::CLEAN->value) // staff never see unscanned or rejected files
            ->with('uploader:id,name')
            ->orderBy('uploaded_at')->orderBy('id')
            ->get()
            ->each(fn (Document $d) => $d->onCase($case))
            ->filter(fn (Document $d) => $gate->allows('view', $d))
            // Kyle, 2026-12-10: the letter is listed once it has been sent.
            ->reject(fn (Document $d) => $d->purpose === DocumentPurpose::non_objection_letter && $d->visibility === DocumentVisibility::INTERNAL)
            ->map(fn (Document $d) => [
                'id' => $d->id,
                'display_name' => $d->original_name,
                'purpose_label' => $labels[$d->purpose->value] ?? Str::headline($d->purpose->value),
                'version' => $d->version,
                'uploaded_at' => $d->uploaded_at?->copy()->utc()->toIso8601ZuluString(),
                'uploaded_by' => $d->uploader?->name,
                'visibility' => $d->visibility === DocumentVisibility::INTERNAL ? 'Internal' : 'External',
                'can_download' => $gate->allows('download', $d),
                // Kyle, 2026-12-09: what the View pop-up shows it as ('pdf' or 'image'); null when it can only be downloaded.
                'view_as' => match (true) {
                    ! in_array($d->mime, DocumentController::VIEWABLE, true) => null,
                    $d->mime === 'application/pdf' => 'pdf',
                    default => 'image',
                },
            ])->values()->all();
    }

    private static function timeline(ProcurementCase $case): array
    {
        // Kyle, 2026-12-08: the kept copy (as submitted) for each retraction, by its transition.
        $copies = CaseRetractionSnapshot::query()->where('case_id', $case->getKey())->whereNotNull('transition_id')
            ->whereNotNull('pdf_key')->pluck('id', 'transition_id');

        return $case->transitions()->with(['actor:id,name', 'actingFor:id,name'])->get()
            ->map(fn (CaseTransition $t) => [
                'id' => $t->id,
                'from_label' => $t->from_status?->label(),
                'to_label' => $t->to_status->label(),
                'actor' => $t->actor?->name,
                'acting_for' => $t->actingFor?->name,
                'reason' => $t->reason,
                // Kyle, 2026-12-04: the row where the vendor took the request back. The earlier
                // round stays above it; Task 8 draws the divider from this text.
                'divider' => $t->to_status === CaseStatus::RETRACTED ? self::RETRACTED_DIVIDER : null,
                'copy_url' => isset($copies[$t->id]) ? route('cases.retraction-copy', [$case, $copies[$t->id]]) : null,
                'at' => $t->created_at?->copy()->utc()->toIso8601ZuluString(),
            ])->values()->all();
    }

    private static function assignments(ProcurementCase $case): array
    {
        return $case->assignments()->with('user:id,name')
            ->orderBy('assigned_at')->orderBy('id')->get()
            ->map(fn (CaseAssignment $a) => [
                'id' => $a->id,
                'role_label' => Role::tryFrom($a->role)?->label() ?? Str::headline($a->role),
                'user' => $a->user?->name, // null: any user in the role (pool)
                'state' => match (true) {
                    $a->cancelled_at !== null => 'Cancelled',
                    $a->completed_at !== null => 'Completed',
                    default => 'Active',
                },
                'assigned_at' => $a->assigned_at?->copy()->utc()->toIso8601ZuluString(),
                'completed_at' => $a->completed_at?->copy()->utc()->toIso8601ZuluString(),
            ])->values()->all();
    }
}
