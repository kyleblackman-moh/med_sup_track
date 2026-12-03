<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Enums\ReviewDesk;
use App\Enums\ReviewOutcome;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Notifications\CaseNotification;
use App\Notifications\Cases\FundingReviewRecorded;
use App\Notifications\Cases\ReadyToPrepareFile;
use App\Workflow\Actions\RecordFundingConfirmation;
use App\Workflow\FundingTicks;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-11-24, revised 2026-12-03 (Group E): the CAB funding status is
// three tick boxes in any combination (FundingTicks). Funding is confirmed only
// with Availability of Funds AND Verified by Accounts and no Virement Required;
// one box alone leaves the track Pending; Virement Required sets Not Confirmed
// (the CMO is told) and needs an internal reason. The new tick rule itself is
// covered by CabFundingTicksTest. DatabaseTransactions only.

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

/** An IN_REVIEW case with one CAB officer assigned; technical favourable and hardcopy in when $gateReady. */
function fsCase(bool $gateReady = false): array
{
    $vendor = vendorUser(vendorOrg());
    $case = makeCase([
        'org_id' => $vendor->org_id,
        'created_by' => $vendor->id,
        'status' => CaseStatus::IN_REVIEW,
        'reference_no' => 'NR-FS-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDay(),
        'technical_track' => $gateReady ? TrackStatus::FAVOURABLE : TrackStatus::PENDING,
        'funding_track' => TrackStatus::PENDING,
    ]);
    if ($gateReady) {
        DB::table('cases')->where('id', $case->id)->update([
            'hardcopy_received_at' => now(), 'hardcopy_received_by' => caseUser(Role::CmoRegistry)->id,
            'hardcopy_received_on' => CarbonImmutable::now('America/Port_of_Spain')->toDateString(),
        ]);
    }
    $cab = caseUser(Role::CabOfficer);
    (new CaseAssignment)->forceFill([
        'case_id' => $case->id, 'role' => 'cab_officer', 'purpose' => 'funding', 'user_id' => $cab->id, 'assigned_at' => now()->subMinute(),
    ])->save();

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $cab, $vendor];
}

/** $outcome: an old outcome value (read as the ticks it stood for) or FundingTicks. */
function fsRecord(ProcurementCase $case, User $cab, FundingTicks|string $outcome, ?string $reason = null): ProcurementCase
{
    return app(RecordFundingConfirmation::class)->handle($case, $cab, $outcome, $reason);
}

/** The form fields for the three boxes. */
function fsBoxes(bool $funds = false, bool $verified = false, bool $virement = false): array
{
    return ['funds_available' => $funds, 'verified_by_accounts' => $verified, 'virement_required' => $virement];
}

it('labels the three boxes', function () {
    expect([FundingTicks::FUNDS, FundingTicks::VERIFIED, FundingTicks::VIREMENT])
        ->toBe(['Availability of Funds', 'Verified by Accounts', 'Virement Required'])
        ->and(array_map(fn (ReviewOutcome $o) => $o->label(), ReviewDesk::Funding->outcomes()))
        ->toBe(['Availability of Funds', 'Verified by Accounts', 'Virement Required']);
});

it('confirms funding only with Availability of Funds and Verified by Accounts both ticked', function () {
    [$case, $cab] = fsCase();

    expect(fsRecord($case, $cab, 'funds_and_verified')->funding_track)->toBe(TrackStatus::CONFIRMED);
});

it('leaves the track Pending with one positive box alone', function (string $outcome) {
    [$case, $cab] = fsCase();

    expect(fsRecord($case, $cab, $outcome)->funding_track)->toBe(TrackStatus::PENDING);
})->with(['availability of funds only' => ['confirmed'], 'verified by accounts only' => ['verified_by_accounts']]);

it('sets Not Confirmed for Virement Required', function () {
    [$case, $cab] = fsCase();

    expect(fsRecord($case, $cab, 'not_confirmed', 'Funds must be moved from vote 12.')->funding_track)
        ->toBe(TrackStatus::NOT_CONFIRMED)
        ->and(TrackStatus::NOT_CONFIRMED)->not->toBe(ReviewDesk::Funding->positiveTrack());
});

it('requires a reason for Virement Required only', function () {
    [$case, $cab] = fsCase();

    expect(fn () => fsRecord($case, $cab, 'not_confirmed'))->toThrow(ValidationException::class)
        ->and(fn () => fsRecord($case, $cab, 'not_confirmed', 'short'))->toThrow(ValidationException::class)
        ->and(fsRecord($case, $cab, 'funds_and_verified')->funding_track)->toBe(TrackStatus::CONFIRMED);
});

it('requires the reason through the form too, and accepts the boxes', function () {
    [$case, $cab] = fsCase();

    $this->actingAs($cab)->post(route('cases.funding', $case), fsBoxes(virement: true))
        ->assertSessionHasErrors(['reason' => 'Give a reason of 10 to 500 characters.']);
    $this->actingAs($cab)->post(route('cases.funding', $case), fsBoxes(funds: true, verified: true))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', "Funding status recorded for {$case->reference_no}.");

    expect(DB::table('cases')->where('id', $case->id)->value('funding_track'))->toBe('CONFIRMED');
});

it('refuses the form with no box ticked', function () {
    [$case, $cab] = fsCase();

    $this->actingAs($cab)->post(route('cases.funding', $case), fsBoxes())
        ->assertSessionHasErrors(['outcome' => 'Tick at least one box.']);
    $this->actingAs($cab)->post(route('cases.funding', $case), [])
        ->assertSessionHasErrors(['outcome' => 'Tick at least one box.']);

    expect(DB::table('case_track_events')->where('case_id', $case->id)->count())->toBe(0);
});

it('checks the gate only when funding is confirmed', function (string $outcome, ?string $reason, bool $ready) {
    Notification::fake();
    $cmo = caseUser(Role::Cmo);
    [$case, $cab] = fsCase(gateReady: true);

    fsRecord($case, $cab, $outcome, $reason);

    $ready
        ? Notification::assertSentTo($cmo, ReadyToPrepareFile::class)
        : Notification::assertNotSentTo($cmo, ReadyToPrepareFile::class);
})->with([
    'both positive boxes' => ['funds_and_verified', null, true],
    'availability of funds only' => ['confirmed', null, false],
    'verified by accounts only' => ['verified_by_accounts', null, false],
    'virement required' => ['not_confirmed', 'Funds must be moved from vote 12.', false],
]);

it('tells the CMO (info) when a virement is required, without the reason', function () {
    Notification::fake();
    $cmo = caseUser(Role::Cmo);
    [$case, $cab] = fsCase();

    fsRecord($case, $cab, 'not_confirmed', 'Funds must be moved from vote 12.');

    Notification::assertSentTo($cmo, FundingReviewRecorded::class, fn (FundingReviewRecorded $n) => $n->kind() === CaseNotification::INFO
        && str_contains($n->title(), 'Virement Required')
        && ! str_contains($n->title(), 'vote 12'));
});

it('lets CAB change the status later, auditing old and new ticks and the reason id only', function () {
    [$case, $cab] = fsCase();
    fsRecord($case, $cab, 'confirmed');
    fsRecord($case, $cab, 'not_confirmed', 'Funds must be moved from vote 12.');
    $case = fsRecord($case, $cab, 'funds_and_verified');

    $audits = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseFundingRecorded->value)
        ->orderBy('id')->pluck('metadata')->map(fn ($m) => json_decode($m, true));
    $events = DB::table('case_track_events')->where('case_id', $case->id)->orderBy('id')->pluck('id')->all();

    expect($case->funding_track)->toBe(TrackStatus::CONFIRMED)
        ->and($audits->map(fn ($m) => [$m['previous_outcome'], $m['outcome'], $m['reason_id']])->all())->toBe([
            [null, 'confirmed', null],
            ['confirmed', 'not_confirmed', (int) $events[1]],
            ['not_confirmed', 'funds_and_verified', null],
        ])
        ->and($audits->map(fn ($m) => [$m['previous_ticks'], $m['ticks'], $m['funding_confirmed']])->all())->toBe([
            [null, fsBoxes(funds: true), false],
            [fsBoxes(funds: true), fsBoxes(virement: true), false],
            [fsBoxes(virement: true), fsBoxes(funds: true, verified: true), true],
        ])
        ->and($audits->toJson())->not->toContain('vote 12');
});

it('keeps the ticks on the row and labels it with every box ticked', function () {
    [$case, $cab] = fsCase();

    $this->actingAs($cab)->post(route('cases.funding', $case), [...fsBoxes(funds: true, virement: true), 'reason' => 'Funds must be moved from vote 12.'])
        ->assertSessionHasNoErrors();

    $event = DB::table('case_track_events')->where('case_id', $case->id)->sole();
    $props = pageProps($this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case))->assertOk());
    $funding = collect($props['gate']['rows'])->firstWhere('key', 'funding');

    expect($event->outcome)->toBe('not_confirmed')
        ->and((bool) $event->funds_available)->toBeTrue()
        ->and((bool) $event->verified_by_accounts)->toBeFalse()
        ->and((bool) $event->virement_required)->toBeTrue()
        ->and(DB::table('cases')->where('id', $case->id)->value('funding_track'))->toBe('NOT_CONFIRMED')
        ->and($funding['history'][0]['outcome'])->toBe('Availability of Funds; Virement Required');
});

it('never shows the funding status or reason to the vendor', function () {
    [$case, $cab, $vendor] = fsCase();
    fsRecord($case, $cab, 'not_confirmed', 'Funds must be moved from vote 12.');

    $body = $this->actingAs($vendor)->get("/requests/{$case->id}")->assertOk()->getContent();

    expect($body)->not->toContain('vote 12')
        ->not->toContain('Virement')
        ->not->toContain('not_confirmed');
});

it('sends the CAB officer\'s review form no outcome list, and the current ticks', function () {
    [$case, $cab] = fsCase();

    $form = fn () => collect(pageProps($this->actingAs($cab)->get(route('cases.show', $case))->assertOk())['review_forms'])->firstWhere('track', 'funding');

    expect($form()['outcomes'])->toBe([])
        ->and($form()['current'])->toBeNull();

    fsRecord($case, $cab, 'funds_and_verified');

    expect($form()['current'])->toMatchArray([
        'outcome' => 'funds_and_verified',
        'label' => 'Availability of Funds; Verified by Accounts',
        'ticks' => fsBoxes(funds: true, verified: true),
    ]);
});

// Kyle, 2026-12-02: an optional Vote #.
it('confirms funding with both boxes ticked and keeps the Vote # on the row, out of the audit', function () {
    [$case, $cab] = fsCase();

    $this->actingAs($cab)->post(route('cases.funding', $case), [...fsBoxes(funds: true, verified: true), 'vote_number' => ' 07-123 '])
        ->assertSessionHasNoErrors();

    $event = DB::table('case_track_events')->where('case_id', $case->id)->sole();
    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', AuditAction::CaseFundingRecorded->value)->orderByDesc('id')->first();

    expect(DB::table('cases')->where('id', $case->id)->value('funding_track'))->toBe('CONFIRMED')
        ->and($event->outcome)->toBe('funds_and_verified')
        ->and($event->vote_number)->toBe('07-123')
        ->and((string) $audit->metadata)->toContain('"vote_number_given":true')->not->toContain('07-123')
        ->and(ReviewOutcome::FundsAndVerified->label())->toBe('Availability of Funds; Verified by Accounts');
});

it('shows the Vote # to staff on the case and the review form', function () {
    [$case, $cab] = fsCase();
    app(RecordFundingConfirmation::class)->handle($case, $cab, 'funds_and_verified', null, 'V-9');

    $props = pageProps($this->actingAs($cab)->get(route('cases.show', $case))->assertOk());
    $funding = collect($props['gate']['rows'])->firstWhere('key', 'funding');

    expect($funding['reviewers'][0]['vote_number'])->toBe('V-9')
        ->and($funding['history'][0]['vote_number'])->toBe('V-9')
        ->and(collect($props['review_forms'])->firstWhere('track', 'funding')['current']['vote_number'])->toBe('V-9');
});

it('leaves the Vote # optional and caps it at 50 characters', function () {
    [$case, $cab] = fsCase();

    $this->actingAs($cab)->post(route('cases.funding', $case), [...fsBoxes(funds: true), 'vote_number' => str_repeat('9', 51)])
        ->assertSessionHasErrors('vote_number');
    $this->actingAs($cab)->post(route('cases.funding', $case), fsBoxes(funds: true))->assertSessionHasNoErrors();

    expect(DB::table('case_track_events')->where('case_id', $case->id)->value('vote_number'))->toBeNull();
});
