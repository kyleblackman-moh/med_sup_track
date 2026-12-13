<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\CaseTransitionService;
use App\Workflow\Exceptions\InvalidTransition;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

// Slice 9b: CMO intake (T2, automatic since 2026-12-03) and hardcopy received. DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

const ALL_ROLES_9B = ['cmo', 'cmo_registry', 'technocrat', 'cab_officer', 'legal_officer', 'ps_office', 'system_admin', 'auditor', 'vendor'];

/**
 * A case as SubmitCase leaves it: SUBMITTED, a reference, submitted two days
 * ago (Port of Spain), and an active cmo_registry pool row.
 */
function submittedCase9b(array $attributes = []): ProcurementCase
{
    $case = makeCase([
        'status' => CaseStatus::SUBMITTED,
        'reference_no' => 'NR-9B-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('America/Port_of_Spain')->subDays(2)->setTime(10, 0)->utc(),
        'current_holder_role' => 'cmo_registry',
        ...$attributes,
    ]);
    assign($case, Role::CmoRegistry);

    return $case;
}

/** A user in $role who can at least see $case (assigned staff get an active row). */
function actorFor9b(string $role, ProcurementCase $case): User
{
    if ($role === 'vendor') {
        return vendorUser($case->organisation()->first());
    }

    $user = caseUser($role);
    // The auditor never holds assignments, so it sees no case; system_admin reads every case but does no case work.
    if (in_array($role, ['technocrat', 'cab_officer', 'legal_officer'], true)) {
        assign($case, $role, $user);
    }

    return $user;
}

function caseRow9b(ProcurementCase $case): object
{
    return DB::table('cases')->where('id', $case->id)->first();
}

function auditCount9b(ProcurementCase $case, string $action): int
{
    return DB::table('audit_logs')->where('case_id', $case->id)->where('action', $action)->count();
}

function poSToday(): string
{
    return CarbonImmutable::now('America/Port_of_Spain')->toDateString();
}

/** Asserts the response refused the request in one of the expected ways. */
function expectOutcome(TestResponse $response, string $expected, string $errorKey): void
{
    match ($expected) {
        'ok' => $response->assertRedirect()->assertSessionHasNoErrors(),
        'error' => $response->assertRedirect()->assertSessionHasErrors($errorKey),
        'forbidden' => $response->assertForbidden(),
        'notfound' => $response->assertNotFound(),
    };
}

// 1. Intake is automatic -----------------------------------------------------------
// Kyle, 2026-12-03 (Group D1): SubmitCase runs T2 itself, as the system (see
// SubmitCaseTest). There is no manual intake step, route or action.

it('has no manual intake route', function () {
    expect(Route::has('cases.intake'))->toBeFalse()
        ->and(class_exists('App\\Workflow\\Actions\\IntakeCase'))->toBeFalse();
});

it('refuses T2 to any user: only the system moves a case to CMO_INTAKE', function (string $role) {
    $case = submittedCase9b();
    $actor = caseUser($role);

    expect(fn () => app(CaseTransitionService::class)->transition($case, CaseStatus::CMO_INTAKE, $actor))
        ->toThrow(InvalidTransition::class);

    expect(caseRow9b($case)->status)->toBe('SUBMITTED')
        ->and(DB::table('case_transitions')->where('case_id', $case->id)->count())->toBe(0);
})->with(['cmo', 'cmo_registry']);

// 3. Hardcopy policy matrix ------------------------------------------------------

function expectedHardcopy(string $role, CaseStatus $status): string
{
    return match (true) {
        $role === 'vendor' => 'forbidden',
        $role === 'auditor' => 'notfound', // Kyle, 2026-12-13: the Super Admin sees the case (view_all), so it falls through to forbidden
        $status === CaseStatus::DRAFT => 'notfound',
        ! in_array($role, ['cmo', 'cmo_registry'], true) => 'forbidden', // no hardcopy.confirm
        $status->isTerminal() => 'forbidden',
        // Kyle, 2026-12-07: recordable from submission until the case closes (was up to In review).
        in_array($status, RecordHardcopy::STATUSES, true) => 'ok',
        default => 'error',
    };
}

const HARDCOPY_STATUSES = [
    CaseStatus::DRAFT, CaseStatus::SUBMITTED, CaseStatus::CMO_INTAKE, CaseStatus::IN_REVIEW,
    CaseStatus::READY_FOR_FILE, CaseStatus::FILE_PREPARED, CaseStatus::WITH_LEGAL, CaseStatus::CLOSED,
];

it('allows marking the hardcopy exactly as the policy matrix says', function (string $role, CaseStatus $status) {
    $case = submittedCase9b(['status' => $status]);
    $actor = actorFor9b($role, $case);
    $expected = expectedHardcopy($role, $status);

    expectOutcome($this->actingAs($actor)->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()]), $expected, 'hardcopy');

    $row = caseRow9b($case);
    if ($expected !== 'ok') {
        expect($row->hardcopy_received_on)->toBeNull();
    } else {
        expect(substr((string) $row->hardcopy_received_on, 0, 10))->toBe(poSToday())
            ->and((int) $row->hardcopy_received_by)->toBe($actor->id)
            ->and($row->hardcopy_received_at)->not->toBeNull()
            ->and(auditCount9b($case, 'case.hardcopy_received'))->toBe(1);
    }
})->with(ALL_ROLES_9B)->with(HARDCOPY_STATUSES);

it('allows reversing the hardcopy exactly as the policy matrix says', function (string $role, CaseStatus $status) {
    $case = submittedCase9b(['status' => $status, 'hardcopy_received_on' => poSToday(), 'hardcopy_received_at' => now(), 'hardcopy_received_by' => caseUser(Role::Cmo)->id]);
    $actor = actorFor9b($role, $case);
    $expected = expectedHardcopy($role, $status);

    expectOutcome($this->actingAs($actor)->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Recorded on the wrong case']), $expected, 'hardcopy');

    $row = caseRow9b($case);
    if ($expected === 'ok') {
        expect($row->hardcopy_received_on)->toBeNull()
            ->and($row->hardcopy_received_at)->toBeNull()
            ->and($row->hardcopy_received_by)->toBeNull();
    } else {
        expect($row->hardcopy_received_on)->not->toBeNull();
    }
})->with(ALL_ROLES_9B)->with(HARDCOPY_STATUSES);

// 4. Hardcopy rules -------------------------------------------------------------

it('validates the received date', function (string $date, bool $ok) {
    $case = submittedCase9b();
    $submitted = CarbonImmutable::parse($case->submitted_at)->setTimezone('America/Port_of_Spain');
    $value = match ($date) {
        'today' => poSToday(),
        'submission day' => $submitted->toDateString(),
        'tomorrow' => CarbonImmutable::now('America/Port_of_Spain')->addDay()->toDateString(),
        'day before submission' => $submitted->subDay()->toDateString(),
        default => $date,
    };

    $response = $this->actingAs(caseUser(Role::Cmo))->post(route('cases.hardcopy.store', $case), ['received_on' => $value]);

    $ok ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('received_on');
    expect(caseRow9b($case)->hardcopy_received_on === null)->toBe(! $ok);
})->with([
    ['today', true],
    ['submission day', true],
    ['tomorrow', false],
    ['day before submission', true], // Kyle, 2026-12-07: any past date
    ['2026-02-30', false],
    ['13/11/2026', false],
    ['', false],
]);

it('leaves the first record alone when the hardcopy is marked twice', function () {
    $case = submittedCase9b();
    $first = caseUser(Role::CmoRegistry);
    $yesterday = CarbonImmutable::now('America/Port_of_Spain')->subDay()->toDateString();

    $this->actingAs($first)->post(route('cases.hardcopy.store', $case), ['received_on' => $yesterday])->assertSessionHasNoErrors();
    $before = caseRow9b($case);

    $this->actingAs(caseUser(Role::Cmo))->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()])
        ->assertSessionHasErrors('received_on');

    $after = caseRow9b($case);
    expect($after->hardcopy_received_on)->toBe($before->hardcopy_received_on)
        ->and((int) $after->hardcopy_received_by)->toBe($first->id)
        ->and(auditCount9b($case, 'case.hardcopy_received'))->toBe(1);
});

it('requires a reason of 10 to 500 characters to reverse', function (?string $reason) {
    $case = submittedCase9b(['hardcopy_received_on' => poSToday(), 'hardcopy_received_at' => now(), 'hardcopy_received_by' => caseUser(Role::Cmo)->id]);

    $this->actingAs(caseUser(Role::Cmo))->post(route('cases.hardcopy.reverse', $case), ['reason' => $reason])
        ->assertSessionHasErrors('reason');

    expect(caseRow9b($case)->hardcopy_received_on)->not->toBeNull();
})->with([null, '', 'too short', str_repeat('x', 501), '          padded   ']);

it('clears the record and audits the reason and previous date', function () {
    $recorder = caseUser(Role::CmoRegistry);
    $case = submittedCase9b(['hardcopy_received_on' => poSToday(), 'hardcopy_received_at' => now(), 'hardcopy_received_by' => $recorder->id]);

    $this->actingAs(caseUser(Role::Cmo))->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Logged against the wrong file'])
        ->assertSessionHasNoErrors()->assertSessionHas('success');

    $audit = DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.hardcopy_reversed')->sole();
    $metadata = json_decode($audit->metadata, true);

    expect(caseRow9b($case)->hardcopy_received_on)->toBeNull()
        ->and($metadata['reason'])->toBe('Logged against the wrong file')
        ->and($metadata['previous_received_on'])->toBe(poSToday())
        ->and($metadata['previous_recorded_by'])->toBe($recorder->id);
});

it('refuses to reverse a hardcopy that is not recorded', function () {
    $case = submittedCase9b();

    $this->actingAs(caseUser(Role::Cmo))->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Nothing to reverse here'])
        ->assertSessionHasErrors('reason');

    expect(auditCount9b($case, 'case.hardcopy_reversed'))->toBe(0);
});

it('returns 404 to a vendor of another organisation and 403 to staff without hardcopy.confirm', function () {
    $case = submittedCase9b();
    $technocrat = caseUser(Role::Technocrat);
    assign($case, Role::Technocrat, $technocrat);

    $this->actingAs(vendorUser(vendorOrg()))->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()])->assertNotFound();
    $this->actingAs($technocrat)->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()])->assertForbidden();

    expect(caseRow9b($case)->hardcopy_received_on)->toBeNull();
});

it('throttles the actions at 20 a minute per user', function () {
    $case = submittedCase9b();
    $cmo = caseUser(Role::Cmo);

    foreach (range(1, 20) as $i) {
        $this->actingAs($cmo)->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Nothing recorded yet'])->assertRedirect();
    }

    $this->actingAs($cmo)->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Nothing recorded yet'])->assertStatus(429);
});

// 5. Props ------------------------------------------------------------------------

it('gives the staff view the hardcopy record and can flags from the policy', function () {
    // As SubmitCase leaves it since 2026-12-03: CMO_INTAKE, the registry pool row still active.
    $case = submittedCase9b(['status' => CaseStatus::CMO_INTAKE, 'current_holder_role' => 'cmo']);
    caseHistory($case, CaseStatus::CMO_INTAKE);
    $registry = caseUser(Role::CmoRegistry, ['name' => 'Registry Officer']);
    $technocrat = caseUser(Role::Technocrat);
    assign($case, Role::Technocrat, $technocrat);

    $before = pageProps($this->actingAs($registry)->get(route('cases.show', $case))->assertOk());
    $this->actingAs($registry)->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()])->assertSessionHasNoErrors();
    $after = pageProps($this->actingAs($registry)->get(route('cases.show', $case))->assertOk());
    $tech = pageProps($this->actingAs($technocrat)->get(route('cases.show', $case))->assertOk());

    expect($before['can'])->toMatchArray(['record_hardcopy' => true])
        ->and($before['can'])->not->toHaveKey('intake')
        ->and($before['hardcopy'])->toBeNull()
        ->and($before['hardcopy_dates']['today'])->toBe(poSToday())
        ->and($after['can'])->toMatchArray(['record_hardcopy' => true])
        ->and($after['hardcopy'])->toMatchArray(['received_on' => poSToday(), 'recorded_by' => 'Registry Officer'])
        ->and($after['case']['status_label'])->toBe('CMO to Action') // the pill names who acts next (ActionOwner, 2026-11-26)
        ->and(collect($after['timeline'])->last()['to_label'])->toBe('CMO intake')
        ->and($tech['can'])->toMatchArray(['record_hardcopy' => false]);
});

it('shows the vendor the hardcopy date only: no names, reasons or ids', function () {
    $org = vendorOrg();
    $case = submittedCase9b(['org_id' => $org->id]);
    $vendor = vendorUser($org);
    $cmo = caseUser(Role::Cmo, ['name' => 'Staff Name Must Not Leak']);

    $before = pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk());
    expect($before['case']['hardcopy_received_on'])->toBeNull();

    $this->actingAs($cmo)->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()])->assertSessionHasNoErrors();
    $this->actingAs($cmo)->post(route('cases.hardcopy.reverse', $case), ['reason' => 'Correction reason must not leak']);
    $this->actingAs($cmo)->post(route('cases.hardcopy.store', $case), ['received_on' => poSToday()]);

    $props = pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk());
    $scan = scanProps(collect($props)->except(['auth'])->all());

    expect($props['case']['hardcopy_received_on'])->toBe(poSToday());
    expectVendorSafe($props);
    foreach (['recorded_by', 'recorded_at', 'hardcopy_received_by', 'hardcopy_received_at', 'hardcopy_receipt_method', 'reason', 'previous_received_on'] as $key) {
        expect($scan['keys'])->not->toContain($key);
    }
    foreach ($scan['strings'] as $string) {
        expect($string)->not->toContain('Staff Name Must Not Leak')
            ->and($string)->not->toContain('Correction reason must not leak');
    }
});

it('keeps the actions component free of ad hoc network and storage calls', function () {
    $files = glob(resource_path('js/components/cases/*.tsx'));

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $source = file_get_contents($file);

        foreach (['fetch(', 'axios', 'XMLHttpRequest', 'localStorage', 'sessionStorage', 'IndexedDB', 'indexedDB', 'dangerouslySetInnerHTML'] as $banned) {
            expect(str_contains($source, $banned))->toBeFalse(basename($file)." contains {$banned}");
        }
    }
});
