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

// Kyle, 2026-12-04: retract by reference, drug and DIN (T18). DatabaseTransactions only;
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

function rcCase($t, S $status = S::IN_REVIEW, ?string $din = '02', string $drug = 'Paracetamol', $org = null): ProcurementCase
{
    $org ??= $t->org;
    $case = makeCase([
        'org_id' => $org->id,
        'created_by' => $t->vendor->id,
        'status' => $status,
        'reference_no' => 'ABC-123',
        'submitted_at' => now()->subDays(2),
    ]);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => $drug, 'din' => $din])->save();

    return ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
}

function rcBody(array $over = []): array
{
    return ['reference' => 'ABC-123', 'drug' => 'Paracetamol', 'din' => '02', ...$over];
}

it('retracts a matching application from IN_REVIEW', function () {
    $case = rcCase($this, S::IN_REVIEW);
    $technocrat = caseUser(Role::Technocrat);
    $active = assign($case, Role::Technocrat, $technocrat);
    $done = assign($case, Role::CabOfficer, caseUser(Role::CabOfficer), completed: true);

    $this->actingAs($this->vendor)
        ->post(route('requests.retract'), rcBody(['reason' => RC_REASON]))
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

it('matches ignoring case and surrounding spaces', function () {
    $case = rcCase($this);

    $this->actingAs($this->vendor)
        ->postJson(route('requests.retract.lookup'), ['reference' => '  abc-123 ', 'drug' => 'PARACETAMOL', 'din' => ' 02 '])
        ->assertOk()
        ->assertJsonPath('match.id', $case->id)
        ->assertJsonPath('match.reference', 'ABC-123');
});

it('requires DIN when the application has one', function () {
    rcCase($this, S::IN_REVIEW, '02');

    $this->actingAs($this->vendor)
        ->postJson(route('requests.retract.lookup'), rcBody(['din' => '']))
        ->assertStatus(422)->assertJsonValidationErrors(['reference' => RetractCase::NO_MATCH]);
});

it('matches a blank DIN only when the application has none', function () {
    $case = rcCase($this, S::IN_REVIEW, null);

    $this->actingAs($this->vendor)
        ->postJson(route('requests.retract.lookup'), rcBody(['din' => '']))
        ->assertOk()->assertJsonPath('match.id', $case->id);

    $this->actingAs($this->vendor)
        ->postJson(route('requests.retract.lookup'), rcBody(['din' => '02']))
        ->assertStatus(422);
});

it('gives the same message for another organisation, a wrong drug and a decided case', function () {
    $mine = rcCase($this, S::IN_REVIEW);
    $other = vendorOrg();
    DB::table('cases')->where('id', $mine->id)->update(['reference_no' => 'ABC-999']);
    rcCase($this, S::IN_REVIEW, '02', 'Paracetamol', $other); // ABC-123 in another org
    $decided = rcCase($this, S::CLOSED, '02', 'Ibuprofen');
    DB::table('cases')->where('id', $decided->id)->update(['reference_no' => 'ABC-777']);

    $messages = [];
    foreach ([
        rcBody(),                                                  // another organisation's reference
        rcBody(['reference' => 'ABC-999', 'drug' => 'Aspirin']),   // wrong drug
        rcBody(['reference' => 'ABC-777', 'drug' => 'Ibuprofen']), // decided case
    ] as $body) {
        $response = $this->actingAs($this->vendor)->post(route('requests.retract'), $body);
        $response->assertSessionHasErrors('reference');
        $messages[] = session('errors')->first('reference');
    }

    expect(array_unique($messages))->toBe([RetractCase::NO_MATCH]);
    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($mine->id)->status)->toBe(S::IN_REVIEW)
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

    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody())->assertSessionHasNoErrors();

    expect(CaseQuery::withoutGlobalScopes()->findOrFail($query->id)->status)->toBe(QueryStatus::CLOSED)
        ->and(DB::table('query_messages')->where('query_id', $query->id)->count())->toBe($before);

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'query.closed')->sole();
    expect(json_decode($audit->metadata, true)['cause'])->toBe('retracted');
});

it('answers a second retract with the neutral message', function () {
    $case = rcCase($this);

    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody())->assertSessionHasNoErrors();
    $this->actingAs($this->vendor)->post(route('requests.retract'), rcBody())
        ->assertSessionHasErrors(['reference' => RetractCase::NO_MATCH]);

    expect(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id)->retraction_count)->toBe(1);
});

it('forbids staff', function () {
    rcCase($this);

    $this->actingAs(caseUser(Role::CmoRegistry))->post(route('requests.retract'), rcBody())->assertForbidden();
    $this->actingAs(caseUser(Role::CmoRegistry))->post(route('requests.retract.lookup'), rcBody())->assertForbidden();
});
