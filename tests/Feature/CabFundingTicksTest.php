<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use App\Notifications\Cases\FundingReviewRecorded;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-03 (Group E): "Record Funding Confirmation", three tick boxes in
// any combination. Confirmed only with funds AND verified AND no virement (the
// assumption stated to Kyle); otherwise the track stays open and the CMO is told.
// DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Storage::fake('documents');
    Queue::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** An IN_REVIEW case with one CAB officer assigned. */
function cftCase(): array
{
    $vendor = vendorUser(vendorOrg());
    $case = makeCase([
        'org_id' => $vendor->org_id,
        'created_by' => $vendor->id,
        'status' => CaseStatus::IN_REVIEW,
        'reference_no' => 'NR-CFT-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDay(),
        'technical_track' => TrackStatus::PENDING,
        'funding_track' => TrackStatus::PENDING,
    ]);
    $cab = caseUser(Role::CabOfficer);
    (new CaseAssignment)->forceFill([
        'case_id' => $case->id, 'role' => 'cab_officer', 'purpose' => 'funding', 'user_id' => $cab->id, 'assigned_at' => now()->subMinute(),
    ])->save();

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $cab];
}

/** @param array<string, mixed> $input */
function cftPost(ProcurementCase $case, $cab, array $input)
{
    return test()->actingAs($cab)->post(route('cases.funding', $case), $input);
}

it('sets the funding track from the ticks', function (array $ticks, string $track) {
    [$case, $cab] = cftCase();

    cftPost($case, $cab, [...$ticks, 'reason' => ($ticks['virement_required'] ?? false) ? 'A virement from vote 12 is needed.' : null])
        ->assertSessionHasNoErrors();

    expect(DB::table('cases')->where('id', $case->id)->value('funding_track'))->toBe($track);
})->with([
    'funds and verified' => [['funds_available' => true, 'verified_by_accounts' => true, 'virement_required' => false], 'CONFIRMED'],
    'all three' => [['funds_available' => true, 'verified_by_accounts' => true, 'virement_required' => true], 'NOT_CONFIRMED'],
    'funds only' => [['funds_available' => true, 'verified_by_accounts' => false, 'virement_required' => false], 'PENDING'],
    'verified only' => [['funds_available' => false, 'verified_by_accounts' => true, 'virement_required' => false], 'PENDING'],
    'virement only' => [['funds_available' => false, 'verified_by_accounts' => false, 'virement_required' => true], 'NOT_CONFIRMED'],
]);

it('requires a reason when Virement Required is ticked, and at least one box', function () {
    [$case, $cab] = cftCase();

    cftPost($case, $cab, ['funds_available' => true, 'virement_required' => true])->assertSessionHasErrors('reason');
    cftPost($case, $cab, ['virement_required' => true, 'reason' => 'short'])->assertSessionHasErrors('reason');
    cftPost($case, $cab, [])->assertSessionHasErrors('outcome');
    cftPost($case, $cab, ['funds_available' => true, 'verified_by_accounts' => true])->assertSessionHasNoErrors();
});

it('stores the ticks on the row and keeps a reason only with a virement', function () {
    [$case, $cab] = cftCase();

    cftPost($case, $cab, ['funds_available' => true, 'reason' => 'Not needed here.'])->assertSessionHasNoErrors();
    cftPost($case, $cab, ['funds_available' => true, 'virement_required' => true, 'reason' => 'A virement from vote 12 is needed.'])->assertSessionHasNoErrors();

    $rows = DB::table('case_track_events')->where('case_id', $case->id)->orderBy('id')->get();

    expect($rows->map(fn ($r) => [(bool) $r->funds_available, (bool) $r->verified_by_accounts, (bool) $r->virement_required, $r->outcome, $r->reason])->all())->toBe([
        [true, false, false, 'confirmed', null],
        [true, false, true, 'not_confirmed', 'A virement from vote 12 is needed.'],
    ]);
});

it('audits every save with the old and new ticks, never the reason text', function () {
    [$case, $cab] = cftCase();

    cftPost($case, $cab, ['funds_available' => true]);
    cftPost($case, $cab, ['funds_available' => true, 'verified_by_accounts' => true, 'virement_required' => true, 'reason' => 'A virement from vote 12 is needed.']);
    cftPost($case, $cab, ['funds_available' => true, 'verified_by_accounts' => true]);

    $audits = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseFundingRecorded->value)
        ->orderBy('id')->pluck('metadata')->map(fn ($m) => json_decode($m, true));
    $t = fn (bool $f, bool $v, bool $w) => ['funds_available' => $f, 'verified_by_accounts' => $v, 'virement_required' => $w];

    expect($audits->map(fn ($m) => [$m['previous_ticks'], $m['ticks'], $m['funding_confirmed']])->all())->toBe([
        [null, $t(true, false, false), false],
        [$t(true, false, false), $t(true, true, true), false],
        [$t(true, true, true), $t(true, true, false), true],
    ])->and($audits->toJson())->not->toContain('vote 12');
});

it('tells the CMO (bell) when funding is recorded but not confirmed', function () {
    Notification::fake();
    $cmo = caseUser(Role::Cmo);
    [$case, $cab] = cftCase();

    cftPost($case, $cab, ['funds_available' => true, 'virement_required' => true, 'reason' => 'A virement from vote 12 is needed.'])->assertSessionHasNoErrors();

    Notification::assertSentTo($cmo, FundingReviewRecorded::class);
});

it('sends the CAB form as three boxes, with the current ticks', function () {
    [$case, $cab] = cftCase();
    cftPost($case, $cab, ['funds_available' => true, 'virement_required' => true, 'reason' => 'A virement from vote 12 is needed.']);

    $form = collect(pageProps($this->actingAs($cab)->get(route('cases.show', $case))->assertOk())['review_forms'])->firstWhere('track', 'funding');

    expect($form['outcomes'])->toBe([])
        ->and($form['current']['ticks'])->toBe(['funds_available' => true, 'verified_by_accounts' => false, 'virement_required' => true])
        ->and($form['current']['label'])->toBe('Availability of Funds; Virement Required');
});
