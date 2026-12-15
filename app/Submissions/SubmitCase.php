<?php

namespace App\Submissions;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\OrderKind;
use App\Enums\RfqAudience;
use App\Enums\TrackStatus;
use App\Enums\VariationRowKind;
use App\Models\CaseAssignment;
use App\Models\CasePurchaseOrder;
use App\Models\CaseQuotation;
use App\Models\CaseRequisition;
use App\Models\CaseStockExpiry;
use App\Models\CaseTenderAward;
use App\Models\CaseTransition;
use App\Models\CaseVariationRow;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Submissions\Exceptions\SubmissionNotReady;
use App\Support\Audit;
use App\Workflow\CaseTransitionService;
use App\Workflow\TransitionRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A vendor submits a DRAFT (T1, DRAFT -> SUBMITTED; a RETRACTED case re-submits as T19), in one transaction:
 * lock the case, re-check readiness, allocate the reference number, transition,
 * stamp submitted_at and put the case in the registry's pool.
 *
 * Any failure (including an audit write) rolls back status, reference, counter,
 * assignment and audit together. A second call on a case already past DRAFT or RETRACTED
 * changes nothing and returns AlreadySubmitted.
 */
final class SubmitCase
{
    public function __construct(
        private readonly SubmissionReadiness $readiness,
        private readonly ReferenceNumberAllocator $references,
        private readonly CaseTransitionService $transitions,
    ) {}

    /** @throws SubmissionNotReady */
    public function handle(ProcurementCase $case, User $actor): SubmitResult
    {
        Gate::forUser($actor)->authorize('view', $case);

        return DB::transaction(function () use ($case, $actor) {
            $locked = ProcurementCase::withoutGlobalScopes()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== CaseStatus::DRAFT && $locked->status !== CaseStatus::RETRACTED) {
                return SubmitResult::alreadySubmitted($locked);
            }

            // Kyle, 2026-12-04: a RETRACTED case is re-submitted under the same reference (T19).
            $from = $locked->status;
            $resubmit = $from === CaseStatus::RETRACTED;

            Gate::forUser($actor)->authorize('act', [$locked, $locked->submitPermission()]);

            // Slice V2-1: data in a section this type hides is discarded, so staff
            // never see stale data. Rolled back with everything else if the submit
            // fails.
            $this->discardHiddenSections($locked, $actor);

            // Never trust the page: evaluate again under the lock.
            $report = $this->readiness->evaluate($locked);
            if (! $report->isReady()) {
                throw new SubmissionNotReady($report);
            }

            if ($resubmit) {
                // The reference and submitted_at stay; the new round resets the review tracks.
                // T19's guard re-checks readiness and the reference.
                $this->transitions->transition($locked, CaseStatus::SUBMITTED, $actor);

                $locked->refresh();
                $locked->forceFill([
                    'technical_track' => TrackStatus::PENDING,
                    'funding_track' => TrackStatus::PENDING,
                    'resubmitted_at' => CarbonImmutable::now('UTC'),
                ])->save();

                Audit::record(
                    AuditAction::CaseResubmitted,
                    ['type' => 'case', 'id' => $locked->getKey()],
                    $locked->getKey(),
                    [
                        'case_id' => $locked->getKey(),
                        'reference' => $locked->reference_no,
                        'retraction_count' => (int) $locked->retraction_count,
                    ],
                    $actor,
                );
            } else {
                $reference = $this->references->allocate();
                $locked->forceFill(['reference_no' => $reference])->save();

                Audit::record(
                    AuditAction::CaseReferenceAssigned,
                    ['type' => 'case', 'id' => $locked->getKey()],
                    $locked->getKey(),
                    ['reference_no' => $reference],
                    $actor,
                );

                // T1's guard re-checks readiness and the reference.
                $this->transitions->transition($locked, CaseStatus::SUBMITTED, $actor);

                $submittedAt = CaseTransition::query()
                    ->where('case_id', $locked->getKey())
                    ->where('to_status', CaseStatus::SUBMITTED->value)
                    ->orderByDesc('id')
                    ->value('created_at');
                $locked->forceFill(['submitted_at' => $submittedAt ?? CarbonImmutable::now('UTC')])->save();
            }

            $this->assignToRegistryPool($locked, $actor, $from);

            // Kyle, 2026-12-03 (Group D1): straight on to CMO intake, as the system (T2),
            // in the same transaction. The registry pool row stays active: the CMO's
            // Office records the hardcopy and sends the file on. The CMO is told by
            // CaseSubmitted (T1).
            $this->transitions->transition($locked->refresh(), CaseStatus::CMO_INTAKE, $actor, system: true);

            return SubmitResult::submitted($locked->refresh(), $resubmit);
        });
    }

    /**
     * Slice V2-1: data in a section the type hides is discarded at submit, so
     * staff never see stale data (RequestSections::discardedAtSubmit; V2-5: the
     * variation details unless the previous-request answer is Yes). Until submit
     * it stays in the draft, in case the answer changes back. Audits the counts only.
     */
    private function discardHiddenSections(ProcurementCase $case, User $actor): void
    {
        $type = (string) $case->procurementType()->value('code');
        if (! ProcurementTypeProfile::for($type)->isAdHocForm()) {
            return;
        }

        // Kyle, 2026-11-30: the form code (a Change of Manufacturer Tender Variation has its own layout).
        $requisition = CaseRequisition::withoutGlobalScopes()->where('case_id', $case->getKey())->first();
        $code = RequestSections::formCode($type, $requisition?->variation_kind);

        $counts = [];
        foreach (RequestSections::discardedAtSubmit($code, SubmissionReadiness::previousRequest($case)) as $section) {
            $counts[$section] = match ($section) {
                'variation_details' => CaseVariationRow::withoutGlobalScopes()->where('case_id', $case->getKey())
                    ->where('kind', VariationRowKind::APPROVED->value)->delete(),
                // Kyle, 2026-11-27: the Approved Tender Excesses rows while that table is hidden.
                RequestSections::PREVIOUS_ORDERS => CasePurchaseOrder::withoutGlobalScopes()->where('case_id', $case->getKey())
                    ->where('order_kind', OrderKind::PREVIOUS_REQUEST->value)->delete(),
                // Kyle, 2026-11-30: the sections the Tender Variation template leaves out, and its own
                // sections on any other form (its text boxes are hidden fields, cleared below).
                'existing_arrangement' => CasePurchaseOrder::withoutGlobalScopes()->where('case_id', $case->getKey())->delete(),
                // Kyle, 2026-12-11: Not Awarded has none (the orders above go first; they point at these).
                'awarded_supplier' => CaseTenderAward::withoutGlobalScopes()->where('case_id', $case->getKey())->delete(),
                'quotation_comparison' => CaseQuotation::withoutGlobalScopes()->where('case_id', $case->getKey())->delete(),
                'variation_requested' => CaseVariationRow::withoutGlobalScopes()->where('case_id', $case->getKey())
                    ->where('kind', VariationRowKind::REQUESTED->value)->delete(),
                'variation_assessment', 'variation_recommendation' => 0,
            };
        }

        // Kyle, 2026-11-30: hidden row sections and row columns (the template's).
        $hidden = RequestSections::hiddenFields($code);
        if (in_array('stock_expiries', $hidden, true)) {
            $counts['stock_expiries'] = CaseStockExpiry::withoutGlobalScopes()->where('case_id', $case->getKey())->delete();
        }
        if (in_array('tender_awards.country_of_origin', $hidden, true)) {
            CaseTenderAward::withoutGlobalScopes()->where('case_id', $case->getKey())
                ->whereNotNull('country_of_origin')->update(['country_of_origin' => null]);
        }

        // Kyle, 2026-11-23: "no stock on hand" follows the batch total, checked again under the lock
        // (after any hidden stock items are discarded).
        StockOnHand::sync($case->getKey());
        ExcessQuotations::sync($case); // Kyle, 2026-12-14: a Tender Excess's quotations are its awards'
        QuotationQuantity::sync($case); // Kyle, 2026-12-02: each quotation's Qty is the Qty Requested

        // Kyle, 2026-11-30: the audit names only the sections that lost rows (counts, never text).
        $counts = array_filter($counts);
        if ($counts !== []) {
            Audit::record(
                AuditAction::CaseDraftRowsDiscarded,
                ['type' => 'case', 'id' => $case->getKey()],
                $case->getKey(),
                ['reason' => 'section_hidden', 'counts' => $counts],
                $actor,
            );
        }

        // Kyle, 2026-11-23: request fields this type hides (the tender and previous price
        // outside Tender Excess) are cleared. The audit names the fields, never their values.
        $requisition?->refresh();
        // Not row sections or columns (above), nor no_stock_on_hand (never null: StockOnHand sets it).
        $cleared = $requisition === null ? [] : array_values(array_filter(
            $hidden,
            fn (string $field) => ! str_contains($field, '.') && ! in_array($field, ['stock_expiries', 'no_stock_on_hand'], true)
                && $requisition->getAttribute($field) !== null,
        ));

        // Kyle, 2026-12-02: the RFQ always goes to all registered suppliers; recorded at submit
        // where the form shows the quotations (no audit: it is not the vendor's answer).
        if ($requisition !== null && ! in_array('rfq_audience', $hidden, true)
            && RequestSections::isVisible($code, 'quotation_comparison', SubmissionReadiness::previousRequest($case))
            // Kyle, 2026-12-10: optional on the Tender Variation template: no quotations, no RFQ to record.
            && (! in_array($code, ProcurementTypeProfile::TEMPLATE_VARIATIONS, true)
                || CaseQuotation::withoutGlobalScopes()->where('case_id', $case->getKey())->exists())
            && $requisition->rfq_audience !== RfqAudience::ALL_REGISTERED) {
            $requisition->forceFill(['rfq_audience' => RfqAudience::ALL_REGISTERED])->save();
        }

        if ($cleared !== []) {
            // Kyle, 2026-12-15: a hidden Qty Requested goes with its typed text.
            $requisition->forceFill([
                ...array_fill_keys($cleared, null),
                ...(in_array('quantity_requested', $cleared, true) ? ['quantity_requested_text' => null] : []),
            ])->save();
            Audit::record(
                AuditAction::CaseDraftFieldsDiscarded,
                ['type' => 'case', 'id' => $case->getKey()],
                $case->getKey(),
                ['reason' => 'field_hidden', 'fields' => $cleared],
                $actor,
            );
        }
    }

    /**
     * T1 or T19: one active pool row for the role that now holds the case
     * (T1's holderRole), so its users can see it through VisibleToUserScope.
     */
    private function assignToRegistryPool(ProcurementCase $case, User $actor, CaseStatus $from): void
    {
        $role = TransitionRules::find($from, CaseStatus::SUBMITTED)?->holderRole;
        if ($role === null) {
            return;
        }

        $exists = CaseAssignment::query()
            ->where('case_id', $case->getKey())
            ->where('role', $role)
            ->whereNull('user_id')
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->exists();
        if ($exists) {
            return;
        }

        $assignment = (new CaseAssignment)->forceFill([
            'case_id' => $case->getKey(),
            'role' => $role,
            'purpose' => 'intake',
            'user_id' => null,
            'assigned_at' => CarbonImmutable::now('UTC'),
        ]);
        $assignment->save();

        Audit::record(
            AuditAction::CaseAssignedToPool,
            ['type' => 'case_assignment', 'id' => $assignment->getKey()],
            $case->getKey(),
            ['role' => $role, 'purpose' => 'intake'],
            $actor,
        );
    }
}
