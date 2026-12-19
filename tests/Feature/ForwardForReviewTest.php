<?php

use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\ReviewDesk;
use App\Enums\Role;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\Actions\ForwardForReview;
use App\Workflow\EligibleReviewers;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

// Slice 10a: send for review (T3, CMO_INTAKE -> IN_REVIEW). DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

const ALL_ROLES_10A = ['cmo', 'cmo_registry', 'technocrat', 'cab_officer', 'legal_officer', 'ps_office', 'system_admin', 'auditor', 'vendor'];

/**
 * A CMO_INTAKE case (Kyle, 2026-12-03: SubmitCase moves a submitted case there
 * itself, as the system) with a completed registry pool row and an active
 * cmo_registry row for one registry officer. T3 does not touch either. Returns
 * [case, that officer].
 *
 * @return array{0: ProcurementCase, 1: User}
 */
function intakeCase10a(array $attributes = []): array
{
    $case = makeCase([
        'status' => CaseStatus::CMO_INTAKE,
        'reference_no' => 'NR-10A-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(2),
        'current_holder_role' => 'cmo',
        ...$attributes,
    ]);
    $acceptor = caseUser(Role::CmoRegistry);
    assign($case, Role::CmoRegistry, completed: true);
    $row = assign($case, Role::CmoRegistry, $acceptor);
    $row->forceFill(['purpose' => 'intake'])->save();

    return [$case, $acceptor];
}

/** A user in $role who can at least see $case (assigned staff get an active row). */
function actorFor10a(string $role, ProcurementCase $case): User
{
    if ($role === 'vendor') {
        return vendorUser($case->organisation()->first());
    }

    $user = caseUser($role);
    if (in_array($role, ['cmo_registry', 'technocrat', 'cab_officer', 'legal_officer'], true)) {
        assign($case, $role, $user);
    }

    return $user;
}

function reviewer10a(Role $role, array $attributes = []): User
{
    return caseUser($role, ['name' => $role->label().' '.Str::upper(Str::random(6)), ...$attributes]);
}

/**
 * Kyle, 2026-12-03 (Group C): the form posts only the instruction; the case goes
 * to every member of both units.
 *
 * @return array{instruction?: string}
 */
function payload10a(?string $instruction = null): array
{
    return $instruction === null ? [] : ['instruction' => $instruction];
}

/** @return list<int> the active eligible members of a unit right now */
function unit10a(ReviewDesk $desk): array
{
    return array_column(app(EligibleReviewers::class)->for($desk), 'id');
}

/** Empties a unit inside the test transaction (rolled back afterwards). */
function emptyUnit10a(ReviewDesk $desk): void
{
    $ids = unit10a($desk);
    if ($ids !== []) {
        DB::table('users')->whereIn('id', $ids)->update(['status' => User::STATUS_DISABLED]);
    }
    expect(unit10a($desk))->toBe([]);
}

function caseRow10a(ProcurementCase $case): object
{
    return DB::table('cases')->where('id', $case->id)->first();
}

function auditCount10a(ProcurementCase $case, string $action): int
{
    return DB::table('audit_logs')->where('case_id', $case->id)->where('action', $action)->count();
}

/** Row counts that a refused forward must leave unchanged. */
function snapshot10a(ProcurementCase $case): array
{
    $row = caseRow10a($case);

    return [
        'status' => $row->status,
        'technical_track' => $row->technical_track,
        'funding_track' => $row->funding_track,
        'transitions' => DB::table('case_transitions')->where('case_id', $case->id)->count(),
        'assignments' => DB::table('case_assignments')->where('case_id', $case->id)->count(),
        'audit' => DB::table('audit_logs')->where('case_id', $case->id)->count(),
    ];
}

function forward10a(User $actor, ProcurementCase $case, array $payload): TestResponse
{
    return test()->actingAs($actor)->post(route('cases.forward', $case), $payload);
}

// 1. Policy matrix --------------------------------------------------------------

function expectedForward(string $role, CaseStatus $status): string
{
    return match (true) {
        $role === 'vendor' => 'forbidden',                                  // route middleware
        $role === 'auditor' => 'notfound',                                   // never sees a case (the Super Admin reads them: forbidden below)
        $status === CaseStatus::DRAFT => 'notfound',                         // staff never see drafts
        $role !== 'cmo' => 'forbidden',                                      // no case.route_to_review
        $status->isTerminal() => 'forbidden',                                // act() refuses terminal cases
        $status === CaseStatus::CMO_INTAKE => 'ok',
        default => 'error',                                                  // wrong status, never sent
    };
}

it('allows send for review exactly as the policy matrix says', function (string $role, CaseStatus $status) {
    [$case] = intakeCase10a(['status' => $status]);
    $actor = actorFor10a($role, $case);
    $expected = expectedForward($role, $status);
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);

    $response = forward10a($actor, $case, payload10a());

    match ($expected) {
        'ok' => $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success'),
        'error' => $response->assertRedirect()->assertSessionHasErrors('forward'),
        'forbidden' => $response->assertForbidden(),
        'notfound' => $response->assertNotFound(),
    };

    expect(caseRow10a($case)->status)->toBe($expected === 'ok' ? 'IN_REVIEW' : $status->value);
})->with(ALL_ROLES_10A)->with([
    CaseStatus::DRAFT, CaseStatus::SUBMITTED, CaseStatus::CMO_INTAKE, CaseStatus::IN_REVIEW,
    CaseStatus::READY_FOR_FILE, CaseStatus::WITH_PS, CaseStatus::CLOSED, CaseStatus::WITHDRAWN,
]);

// 2. Effects ---------------------------------------------------------------------

it('moves the case to IN_REVIEW, sets both tracks pending and assigns every member of both units', function () {
    [$case, $acceptor] = intakeCase10a();
    $cmo = caseUser(Role::Cmo);
    $tech = reviewer10a(Role::Technocrat);
    $cab = reviewer10a(Role::CabOfficer);
    $technocrats = unit10a(ReviewDesk::Technical);
    $cabOfficers = unit10a(ReviewDesk::Funding);
    $acceptorRowBefore = DB::table('case_assignments')->where('case_id', $case->id)->where('user_id', $acceptor->id)->first();

    forward10a($cmo, $case, payload10a('  Please check the stock figures.  '))
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Case sent to the Technocrats and CAB.');

    $row = caseRow10a($case);
    $transitions = DB::table('case_transitions')->where('case_id', $case->id)->get();
    $rows = fn (string $purpose) => DB::table('case_assignments')->where('case_id', $case->id)->where('purpose', $purpose)->orderBy('id')->get();
    $techRows = $rows('technical');
    $cabRows = $rows('funding');
    $acceptorRowAfter = DB::table('case_assignments')->where('id', $acceptorRowBefore->id)->first();
    $ids = fn ($rows) => $rows->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $sorted = function (array $ids) {
        sort($ids);

        return $ids;
    };

    expect($row->status)->toBe('IN_REVIEW')
        ->and($row->current_holder_role)->toBeNull()
        ->and($row->technical_track)->toBe('PENDING')
        ->and($row->funding_track)->toBe('PENDING')
        ->and($transitions)->toHaveCount(1)
        ->and($transitions->first()->from_status)->toBe('CMO_INTAKE')
        ->and($transitions->first()->to_status)->toBe('IN_REVIEW')
        ->and($transitions->first()->reason)->toBe('Please check the stock figures.')
        ->and((int) $transitions->first()->actor_id)->toBe($cmo->id)
        ->and($technocrats)->toContain($tech->id)
        ->and($cabOfficers)->toContain($cab->id)
        ->and($ids($techRows))->toBe($sorted($technocrats))
        ->and($ids($cabRows))->toBe($sorted($cabOfficers))
        ->and($techRows->pluck('role')->unique()->values()->all())->toBe(['technocrat'])
        ->and($cabRows->pluck('role')->unique()->values()->all())->toBe(['cab_officer'])
        ->and($techRows->every(fn ($r) => (int) $r->assigned_by === $cmo->id && $r->completed_at === null))->toBeTrue()
        ->and($acceptorRowAfter)->toEqual($acceptorRowBefore)
        ->and(auditCount10a($case, 'case.transitioned'))->toBe(1)
        ->and(auditCount10a($case, 'case.assignment_created'))->toBe(count($technocrats) + count($cabOfficers))
        ->and(auditCount10a($case, 'case.forwarded_for_review'))->toBe(1);

    $metadata = json_decode(DB::table('audit_logs')->where('case_id', $case->id)->where('action', 'case.forwarded_for_review')->value('metadata'), true);
    expect($metadata)->toBe(['technocrats' => count($technocrats), 'cab_officers' => count($cabOfficers), 'instruction_given' => true]);
});

it('stores no reason when no instruction is given', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);

    forward10a(caseUser(Role::Cmo), $case, payload10a('   '))->assertSessionHasNoErrors();

    expect(DB::table('case_transitions')->where('case_id', $case->id)->value('reason'))->toBeNull();
});

it('does not require the hardcopy', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    expect(caseRow10a($case)->hardcopy_received_at)->toBeNull();

    forward10a(caseUser(Role::Cmo), $case, payload10a())->assertSessionHasNoErrors();

    expect(caseRow10a($case)->status)->toBe('IN_REVIEW');
});

it('lets every member of both units see the case, and nobody else new', function () {
    [$case, $acceptor] = intakeCase10a();
    $tech = reviewer10a(Role::Technocrat);
    $cab = reviewer10a(Role::CabOfficer);
    $otherTech = reviewer10a(Role::Technocrat);
    $disabledTech = reviewer10a(Role::Technocrat, ['status' => User::STATUS_DISABLED]);
    $legal = caseUser(Role::LegalOfficer);
    $otherRegistry = caseUser(Role::CmoRegistry);

    $this->actingAs($tech)->get(route('cases.show', $case))->assertNotFound();

    forward10a(caseUser(Role::Cmo), $case, payload10a())->assertSessionHasNoErrors();

    $this->actingAs($tech)->get(route('cases.show', $case))->assertOk();
    $this->actingAs($otherTech)->get(route('cases.show', $case))->assertOk();
    $this->actingAs($cab)->get(route('cases.show', $case))->assertOk();
    $this->actingAs($acceptor)->get(route('cases.show', $case))->assertOk();
    $this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case))->assertOk();
    $this->actingAs(caseUser(Role::PsOffice))->get(route('cases.show', $case))->assertOk();
    $this->actingAs($legal)->get(route('cases.show', $case))->assertNotFound();
    $this->actingAs($otherRegistry)->get(route('cases.show', $case))->assertNotFound();

    expect(DB::table('case_assignments')->where('case_id', $case->id)->where('user_id', $disabledTech->id)->exists())->toBeFalse();

    $listed = fn (User $u) => collect(pageProps($this->actingAs($u)->get(route('cases.index')))['cases']['data'])->pluck('id')->all();
    expect($listed($tech))->toContain($case->id)
        ->and($listed($otherTech))->toContain($case->id)
        ->and($listed($legal))->not->toContain($case->id);
});

it('ignores any officer ids posted by an old form and still sends to the whole unit', function () {
    [$case] = intakeCase10a();
    $tech = reviewer10a(Role::Technocrat);
    $otherTech = reviewer10a(Role::Technocrat);
    $cab = reviewer10a(Role::CabOfficer);

    forward10a(caseUser(Role::Cmo), $case, ['technocrats' => [$tech->id], 'cab_officers' => [$cab->id]])
        ->assertRedirect()->assertSessionHasNoErrors();

    $assigned = DB::table('case_assignments')->where('case_id', $case->id)->where('purpose', 'technical')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    expect($assigned)->toContain($tech->id)->toContain($otherTech->id);
});

it('gives each unit member exactly one active assignment', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);

    app(ForwardForReview::class)->handle($case, caseUser(Role::Cmo));

    foreach (['technical', 'funding'] as $purpose) {
        $ids = DB::table('case_assignments')->where('case_id', $case->id)->where('purpose', $purpose)->pluck('user_id')->all();
        expect($ids)->not->toBe([])->and(count(array_unique($ids)))->toBe(count($ids));
    }
});

// 3. Validation ------------------------------------------------------------------

it('refuses an instruction that is too long, with no state change', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    $before = snapshot10a($case);

    forward10a(caseUser(Role::Cmo), $case, payload10a(str_repeat('a', 501)))
        ->assertRedirect()->assertSessionHasErrors('instruction');

    expect(snapshot10a($case))->toBe($before);
});

// Kyle, 2026-12-03 (Group C): a unit with nobody in it stops the send.
it('refuses to send when a unit has nobody in it, with no state change', function (ReviewDesk $empty, string $key, string $message) {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    $cmo = caseUser(Role::Cmo);
    emptyUnit10a($empty);
    $before = snapshot10a($case);

    forward10a($cmo, $case, payload10a())
        ->assertRedirect()->assertSessionHasErrors([$key => $message]);

    expect(snapshot10a($case))->toBe($before);
})->with([
    'no Technocrats' => [ReviewDesk::Technical, 'technocrats', 'There is no one in Technocrats yet. Ask ICT to give an officer the role.'],
    'no CAB' => [ReviewDesk::Funding, 'cab_officers', 'There is no one in CAB yet. Ask ICT to give an officer the role.'],
]);

// 4. Concurrency -----------------------------------------------------------------

it('returns AlreadyForwarded on a second send, naming the first user, with no extra rows', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    $first = caseUser(Role::Cmo, ['name' => 'First Sender']);
    $second = caseUser(Role::Cmo);

    forward10a($first, $case, payload10a())->assertSessionHasNoErrors();
    $after = snapshot10a($case);

    forward10a($second, $case, payload10a())
        ->assertRedirect()->assertSessionHasNoErrors()
        ->assertSessionHas('info', fn (string $m) => str_contains($m, 'already sent for review by First Sender'));

    expect(snapshot10a($case))->toBe($after);
});

it('treats a stale case instance the same way', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    $stale = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
    $first = caseUser(Role::Cmo, ['name' => 'First Sender']);

    app(ForwardForReview::class)->handle($case, $first);
    $after = snapshot10a($case);

    expect($stale->status)->toBe(CaseStatus::CMO_INTAKE);
    $result = app(ForwardForReview::class)->handle($stale, caseUser(Role::Cmo));

    expect($result->alreadyForwarded)->toBeTrue()
        ->and($result->forwardedBy)->toBe('First Sender')
        ->and($result->forwardedAt)->not->toBeNull()
        ->and(snapshot10a($case))->toBe($after);
});

// 5. Fail closed -----------------------------------------------------------------

it('rolls back status, tracks and assignments when an audit write fails', function () {
    [$case] = intakeCase10a();
    reviewer10a(Role::Technocrat);
    reviewer10a(Role::CabOfficer);
    $before = snapshot10a($case);

    // Fail the LAST audit write, so everything before it must roll back too.
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'audit_logs') && in_array('case.forwarded_for_review', $query->bindings, true)) {
            throw new RuntimeException('audit store unavailable');
        }
    });

    expect(fn () => app(ForwardForReview::class)->handle($case, caseUser(Role::Cmo)))
        ->toThrow(RuntimeException::class, 'audit store unavailable');

    expect(snapshot10a($case))->toBe($before)
        ->and($before['technical_track'])->toBeNull()
        ->and($before['status'])->toBe('CMO_INTAKE');
});

// 6. Lookup ----------------------------------------------------------------------

it('lists only active eligible staff, with id and name only', function () {
    $tech = reviewer10a(Role::Technocrat);
    $cab = reviewer10a(Role::CabOfficer);
    $disabled = reviewer10a(Role::Technocrat, ['status' => User::STATUS_DISABLED]);
    $admin = caseUser(Role::SystemAdmin);
    $cmo = caseUser(Role::Cmo);
    $vendor = vendorUser(vendorOrg());
    $vendor->givePermissionTo(Permission::TechnicalConsider->value);
    $direct = caseUser(null);
    $direct->givePermissionTo(Permission::FundingConfirm->value);

    $lookup = app(EligibleReviewers::class);
    $technical = $lookup->for(ReviewDesk::Technical);
    $funding = $lookup->for(ReviewDesk::Funding);
    $ids = fn (array $rows) => array_column($rows, 'id');

    expect($ids($technical))->toContain($tech->id)
        ->not->toContain($disabled->id)
        ->not->toContain($cab->id)
        ->not->toContain($admin->id)
        ->not->toContain($cmo->id)
        ->not->toContain($vendor->id)
        ->and($ids($funding))->toContain($cab->id)->toContain($direct->id)->not->toContain($tech->id);

    foreach ([...$technical, ...$funding] as $row) {
        expect(array_keys($row))->toBe(['id', 'name'])
            ->and($row['id'])->toBeInt()
            ->and($row['name'])->toBeString();
    }

    $names = array_column($technical, 'name');
    $sorted = $names;
    sort($sorted, SORT_STRING | SORT_FLAG_CASE);
    expect(array_map('mb_strtolower', $names))->toBe(array_map('mb_strtolower', $sorted));
});

// 7. Props -----------------------------------------------------------------------

it('gives the can flag only to a user who may send the case, and no reviewer list to anyone', function () {
    [$case, $acceptor] = intakeCase10a();

    $cmoProps = pageProps($this->actingAs(caseUser(Role::Cmo))->get(route('cases.show', $case))->assertOk());
    $registryProps = pageProps($this->actingAs($acceptor)->get(route('cases.show', $case))->assertOk());
    $psProps = pageProps($this->actingAs(caseUser(Role::PsOffice))->get(route('cases.show', $case))->assertOk());

    expect($cmoProps['can']['forward_for_review'])->toBeTrue()
        ->and($cmoProps['gate'])->toBeNull()
        ->and($registryProps['can']['forward_for_review'])->toBeFalse()
        ->and($psProps['can']['forward_for_review'])->toBeFalse();

    foreach ([$cmoProps, $registryProps, $psProps] as $props) {
        expect($props)->not->toHaveKey('reviewers');
    }
});

it('shows review progress after the case is sent', function () {
    [$case] = intakeCase10a();
    $cmo = caseUser(Role::Cmo);
    $tech = reviewer10a(Role::Technocrat);
    $cab = reviewer10a(Role::CabOfficer);

    forward10a($cmo, $case, payload10a())->assertSessionHasNoErrors();

    $props = pageProps($this->actingAs($cmo)->get(route('cases.show', $case))->assertOk());

    // Slice 10b turned review_progress into the gate tracker (gate.rows). Every unit member is listed.
    $pending = fn (User $u) => ['name' => $u->name, 'outcome' => null, 'recorded_at' => null, 'reason' => null, 'vote_number' => null];
    $rows = collect($props['gate']['rows'])->keyBy('key');

    expect($props['can']['forward_for_review'])->toBeFalse()
        ->and($rows->keys()->all())->toBe(['technical', 'funding', 'hardcopy'])
        ->and($rows['technical'])->toMatchArray(['label' => 'Technical Review', 'done' => false, 'state' => 'Pending', 'history' => []])
        ->and($rows['technical']['reviewers'])->toContain($pending($tech))
        ->and($rows['technical']['reviewers'])->toHaveCount(count(unit10a(ReviewDesk::Technical)))
        ->and($rows['funding'])->toMatchArray(['label' => 'Funding Confirmation', 'done' => false, 'state' => 'Pending', 'history' => []])
        ->and($rows['funding']['reviewers'])->toContain($pending($cab))
        ->and($rows['hardcopy'])->toMatchArray([
            'label' => 'Hardcopy Received', 'done' => false, 'state' => 'Not received', 'reviewers' => [], 'history' => [],
            'received_on' => null, 'recorded_by' => null, 'recorded_at' => null,
        ]);

    $this->actingAs($cmo)->post(route('cases.hardcopy.store', $case), ['received_on' => CarbonImmutable::now('America/Port_of_Spain')->toDateString()])
        ->assertSessionHasNoErrors();
    $props = pageProps($this->actingAs($cmo)->get(route('cases.show', $case))->assertOk());

    expect($props['gate']['rows'][2])->toMatchArray([
        'key' => 'hardcopy', 'label' => 'Hardcopy Received', 'done' => true, 'state' => 'Received', 'reviewers' => [],
        'received_on' => CarbonImmutable::now('America/Port_of_Spain')->toDateString(),
        'recorded_by' => $cmo->name,
    ]);
});

it('shows the vendor no reviewer names and no instruction', function () {
    [$case] = intakeCase10a();
    $vendor = vendorUser($case->organisation()->first());
    reviewer10a(Role::Technocrat, ['name' => 'Reviewer Name Must Not Leak']);
    reviewer10a(Role::CabOfficer, ['name' => 'Budget Name Must Not Leak']);

    forward10a(caseUser(Role::Cmo), $case, payload10a('Instruction must not leak'))->assertSessionHasNoErrors();

    $props = pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk());
    $scan = scanProps(collect($props)->except(['auth'])->all());

    expectVendorSafe($props);
    foreach (['reviewers', 'review_progress', 'gate', 'review_forms', 'assignments', 'timeline', 'reason', 'instruction'] as $key) {
        expect($scan['keys'])->not->toContain($key);
    }
    foreach ($scan['strings'] as $string) {
        expect($string)->not->toContain('Must Not Leak')
            ->and($string)->not->toContain('Instruction must not leak');
    }
});

// 8. Route -----------------------------------------------------------------------

it('throttles the route at 20 a minute per user', function () {
    [$case] = intakeCase10a();
    $cmo = caseUser(Role::Cmo);

    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($cmo)->post(route('cases.forward', $case), [])->assertRedirect();
    }

    $this->actingAs($cmo)->post(route('cases.forward', $case), [])->assertStatus(429);
});
