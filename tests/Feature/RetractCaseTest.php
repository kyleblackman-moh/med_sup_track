<?php

use App\Enums\CaseStatus as S;
use App\Enums\QueryStatus;
use App\Enums\Role;
use App\Models\CaseQuery;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Models\QueryRoute;
use App\Submissions\RetractCase;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-04: retract by choosing the application from a list (T18). DatabaseTransactions only;
// helpers in tests/Support/CaseHelpers.php.

const RC_REASON = 'Wrong strength, Quokka-9921 must stay out of the audit';

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Mail::fake();

    $this->org = vendorOrg();
    $this->vendor = vendorUser($this->org);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** reference_no has a filtered unique index (cases_reference_no_unique): one reference per case. */
function rcCase($t, S $status = S::IN_REVIEW, ?string $din = '02', string $drug = 'Paracetamol', $org = null, string $reference = 'ABC-123'): ProcurementCase
{
    $org ??= $t->org;
    $case = makeCase([
        'org_id' => $org->id,
        'created_by' => $t->vendor->id,
        'status' => $status,
        'reference_no' => $reference,
        'submitted_at' => now()->subDays(2),
    ]);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => $drug, 'din' => $din])->save();

    return ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
}

function rcBody(ProcurementCase $case, array $over = []): array
{
    return ['case' => $case->id, 'reason' => RC_REASON, ...$over];
}

it('retracts the chosen application from IN_REVIEW', function () {
    $case = rcCase($this, S::IN_REVIEW);
    $technocrat = caseUser(Role::Technocrat);
    $active = assign($case, Role::Technocrat, $technocrat);
    $done = assign($case, Role::CabOfficer, caseUser(Role::CabOfficer), completed: true);

    $this->actingAs($this->vendor)
        ->post(route('requests.retract'), rcBody($case, ['reason' => RC_REASON]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('requests.edit', $case));

    $fresh = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
    expect($fresh->status)->toBe(S::RETRACTED)
        ->and($fresh->retraction_count)->toBe(1);

    expect(DB::table('case_assignments')->where('id', $active->id)->value('cancelled_at'))->not->toBeNull()
        ->and(DB::table('case_assignments')->where('id', $done->id)->value('cancelled_at'))->toBeNull();

    $row = DB::table('case_transitions')->where('case_id', $case->id)->where('to_status', 'RETRACTED')->sole();
    expect($row->from_status)->toBe('IN_REVIEW')->and($row->reason)->toBe(RC_REASON);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.retracted')->sole();
    $meta = json_decode($audit->metadata, true);
    expect($meta['has_reason'])->toBeTrue()
        ->and($meta['reason_length'])->toBe(mb_strlen(RC_REASON))
        ->and($audit->metadata)->not->toContain('Quokka-9921');
});

it('gives the same message for another organisation, a decided case and an unknown id', function () {
    $mine = rcCase($this, S::IN_REVIEW, reference: 'ABC-999');
    $other = rcCase($this, S::IN_REVIEW, '02', 'Paracetamol', vendorOrg(), 'ABC-123');
    $decided = rcCase($this, S::CLOSED, '02', 'Ibuprofen', reference: 'ABC-777');

    $messages = [];
    foreach ([$other->id, $decided->id, 'not-a-real-id'] as $id) {
        $this->actingAs($this->vendor)->post(route('requests.retract'), ['case' => $id, 'reason' => RC_REASON])->assertSessionHasErrors('case');
        $messages[] = session('errors')->first('case');
    }

    expect(array_unique($messages))->toBe([RetractCase::NO_MATCH]);
    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($mine->id)->status)->toBe(S::IN_REVIEW)
        ->and(ProcurementCase::withoutGlobalScopes()->findOrFail($other->id)->status)->toBe(S::IN_REVIEW)
        ->and(ProcurementCase::withoutGlobalScopes()->findOrFail($decided->id)->status)->toBe(S::CLOSED);
});

it('closes open query threads so they stay readable', function () {
    $case = rcCase($this, S::WITH_PS);
    $ps = caseUser(Role::PsOffice);
    assign($case, Role::PsOffice, $ps);
    $route = QueryRoute::query()->where('from_role', Role::PsOffice->value)->firstOrFail();
    $query = (new CaseQuery)->forceFill([
        'case_id' => $case->id, 'type' => $route->query_type, 'subject' => $route->query_type->label(),
        'raised_by_role' => $route->from_role, 'raised_by_user_id' => $ps->id, 'raised_to_role' => $route->to_role,
        'via_cmo' => false, 'status' => QueryStatus::OPEN,
    ]);
    $query->save();

    $before = DB::table('query_messages')->where('query_id', $query->id)->count();

    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody($case))->assertSessionHasNoErrors();

    expect(CaseQuery::withoutGlobalScopes()->findOrFail($query->id)->status)->toBe(QueryStatus::CLOSED)
        ->and(DB::table('query_messages')->where('query_id', $query->id)->count())->toBe($before);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'query.closed')->sole();
    expect(json_decode($audit->metadata, true)['cause'])->toBe('retracted');
});

it('answers a second retract with the neutral message', function () {
    $case = rcCase($this);

    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody($case))->assertSessionHasNoErrors();
    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody($case))
        ->assertSessionHasErrors(['case' => RetractCase::NO_MATCH]);

    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id)->retraction_count)->toBe(1);
});

it('needs a reason (Kyle, 2026-12-10)', function (?string $reason) {
    $case = rcCase($this);

    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody($case, ['reason' => $reason]))
        ->assertSessionHasErrors(['reason' => 'Enter the reason for retracting.']);

    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id)->status)->toBe(S::IN_REVIEW)
        ->and(file_get_contents(resource_path('js/components/requests/retract-request-dialog.tsx')))
        ->toContain("const ready = match !== null && data.reason.trim() !== '';")
        ->toContain('disabled={!ready}');
})->with(['none' => null, 'blank' => '   ']);

it('forbids staff', function () {
    $case = rcCase($this);

    $this->actingAs(caseUser(Role::CmoRegistry))->post(route('requests.retract'), rcBody($case))->assertForbidden();
});

it('lists only the own organisation\'s retractable applications, with the listed fields', function () {
    $b = rcCase($this, S::IN_REVIEW, null, 'Zinc', reference: 'ABC-200');
    $a = rcCase($this, S::WITH_PS, '02', 'Paracetamol', reference: 'ABC-100');
    rcCase($this, S::DRAFT, '03', 'Draft drug', reference: 'ABC-300');
    rcCase($this, S::CLOSED, '04', 'Closed drug', reference: 'ABC-400');
    rcCase($this, S::IN_REVIEW, '05', 'Other org drug', vendorOrg(), 'ABC-500');

    $this->actingAs($this->vendor)->get(route('requests.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('retractable', 2)
            ->where('retractable.0', [
                'id' => $a->id, 'reference' => 'ABC-100', 'item' => 'Paracetamol', 'din' => '02',
                'vendor_status_label' => $a->status->vendorLabel(),
            ])
            ->where('retractable.1', [
                'id' => $b->id, 'reference' => 'ABC-200', 'item' => 'Zinc', 'din' => null,
                'vendor_status_label' => $b->status->vendorLabel(),
            ]));
});

it('puts Retract beside New Request, not on the rows, in a dialog with stacked full-width fields', function () {
    // Kyle, 2026-12-09.
    $page = file_get_contents(resource_path('js/pages/requests/index.tsx'));
    $dialog = file_get_contents(resource_path('js/components/requests/retract-request-dialog.tsx'));

    // Kyle, 2026-12-16: Withdraw sits between Retract and New Request.
    expect($page)->toContain('<RetractRequestDialog retractable={retractable} />}
                        {/* Kyle, 2026-12-16: Withdraw Application beside Retract (Kyle, 2026-12-19: any submitted application). */}
                        {can.withdraw && withdrawable.length > 0 && <WithdrawRequestDialog withdrawable={withdrawable} />}
                        {can.create && <NewRequestButton />}')
        ->and(substr_count($page, '<RetractRequestDialog'))->toBe(1)
        ->and($dialog)->not->toContain('caseId')
        ->and($dialog)->toContain('<Undo2')
        // The teal top line, divided header and footer, Cancel and Continue on the right.
        ->and($dialog)->toContain('className="border-t-secondary gap-0 border-t-4 p-0"')
        ->and($dialog)->toContain("const FOOTER = 'border-accent border-t px-6 py-4 sm:justify-end';")
        // A fieldset is as wide as its widest option unless min-w-0: the fields fit edge to edge.
        ->and($dialog)->toContain('fieldset w-full min-w-0')
        ->and($dialog)->toContain('className="select w-full max-w-full min-w-0"')
        ->and($dialog)->toContain('placeholder="For example, the quantity needs to change before the Ministry reviews it."');
});

it('lists only the own organisation\'s submitted applications for Withdraw, beside Retract', function () {
    // Kyle, 2026-12-16: the Withdraw dialog on the Requests list (T15V: any submitted step; Kyle, 2026-12-19).
    $granted = rcCase($this, S::NON_OBJECTION_GRANTED, '07', 'Amoxicillin', reference: 'ABC-700');
    $issued = rcCase($this, S::LETTER_ISSUED, null, 'Bisoprolol', reference: 'ABC-600');
    $review = rcCase($this, S::IN_REVIEW, '03', 'Under review', reference: 'ABC-300'); // retract or withdraw
    rcCase($this, S::CLOSED, '04', 'Closed drug', reference: 'ABC-400');
    rcCase($this, S::LETTER_ISSUED, '05', 'Other org drug', vendorOrg(), 'ABC-500');

    $this->actingAs($this->vendor)->get(route('requests.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.withdraw', true)
            ->has('withdrawable', 3)
            ->where('withdrawable.0.id', $review->id)
            ->where('withdrawable.1', [
                'id' => $issued->id, 'reference' => 'ABC-600', 'item' => 'Bisoprolol', 'din' => null,
                'vendor_status_label' => $issued->status->vendorLabel(),
            ])
            ->where('withdrawable.2', [
                'id' => $granted->id, 'reference' => 'ABC-700', 'item' => 'Amoxicillin', 'din' => '07',
                'vendor_status_label' => $granted->status->vendorLabel(),
            ]));
});

it('withdraws an application chosen on the Requests list through the request page\'s route', function () {
    $case = rcCase($this, S::LETTER_ISSUED, reference: 'ABC-800');

    $this->actingAs($this->vendor)->from(route('requests.index'))
        ->post(route('requests.withdraw', $case->id), ['reason' => RC_REASON])
        ->assertRedirect(route('requests.show', $case));

    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id)->status)->toBe(S::WITHDRAWN);
});
