<?php

use App\Enums\CaseStatus as S;
use App\Enums\ReviewDesk;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\CaseAssignment;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\Actions\SendToLegal;
use App\Workflow\NextStep;
use App\Workflow\StageWording;
use Carbon\CarbonImmutable;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// NEXT-STEP-1 (Step 4): the Next Step DTO over status x permission. Actions
// come from TransitionRules through CasePolicy::act; words from StageWording.
// DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    // Kyle, 2026-12-03 (D3): the CMO's "Query the Vendor" needs the cmo -> vendor route (the seeder adds only what is missing).
    $this->seed(QueryRouteSeeder::class);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** The eight staff actors of the brief. Reviewers, Legal and registry are assigned to each case they act on. */
function nsActors(): array
{
    return [
        'cmo' => caseUser(Role::Cmo, ['name' => 'NS CMO']),
        'technocrat' => caseUser(Role::Technocrat, ['name' => 'NS Tech '.Str::upper(Str::random(4))]),
        'cab' => caseUser(Role::CabOfficer, ['name' => 'NS CAB '.Str::upper(Str::random(4))]),
        'legal' => caseUser(Role::LegalOfficer, ['name' => 'NS Legal '.Str::upper(Str::random(4))]),
        'ps' => caseUser(Role::PsOffice, ['name' => 'NS PS']),
        'registry' => caseUser(Role::CmoRegistry, ['name' => 'NS Registry']),
        'system_admin' => caseUser(Role::SystemAdmin),
        'auditor' => caseUser(Role::Auditor),
    ];
}

function nsRow(ProcurementCase $case, string $role, ?User $user, ?string $purpose): void
{
    (new CaseAssignment)->forceFill([
        'case_id' => $case->id, 'role' => $role, 'purpose' => $purpose,
        'user_id' => $user?->id, 'assigned_at' => CarbonImmutable::now('UTC')->subDay(),
    ])->save();
}

/** A case at $status, with every desk assigned (so visibility is never why an action is missing). */
function nsCase(S $status, array $actors, array $attributes = []): ProcurementCase
{
    $case = makeCase([
        'status' => $status,
        'reference_no' => 'NR-NS-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(6),
        'technical_track' => $status === S::SUBMITTED || $status === S::CMO_INTAKE ? null : TrackStatus::FAVOURABLE,
        'funding_track' => $status === S::SUBMITTED || $status === S::CMO_INTAKE ? null : TrackStatus::CONFIRMED,
        'hardcopy_received_on' => CarbonImmutable::now('America/Port_of_Spain')->subDays(2)->toDateString(),
        'hardcopy_received_at' => CarbonImmutable::now('UTC')->subDays(2),
        'hardcopy_received_by' => $actors['registry']->id,
        'file_no' => in_array($status, [S::READY_FOR_FILE, S::IN_REVIEW, S::CMO_INTAKE, S::SUBMITTED], true) ? null : 'HE:NS/1',
        ...$attributes,
    ]);

    nsRow($case, Role::CmoRegistry->value, null, null);
    nsRow($case, ReviewDesk::Technical->assignmentRole(), $actors['technocrat'], ReviewDesk::Technical->value);
    nsRow($case, ReviewDesk::Funding->assignmentRole(), $actors['cab'], ReviewDesk::Funding->value);
    nsRow($case, SendToLegal::assignmentRole(), $actors['legal'], SendToLegal::PURPOSE);

    return ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
}

function nsKeys(array $next): array
{
    return array_column($next['actions'], 'key');
}

/** The step actions, without the CMO desk's "Query the Vendor" (tested on its own below). */
function nsStepKeys(array $next): array
{
    return array_values(array_diff(nsKeys($next), ['raise_vendor_query']));
}

/** status => [actor => expected action keys]; anyone not listed has none. */
function nsMatrix(): array
{
    return [
        // Kyle, 2026-12-03 (Group D1): intake is automatic, so SUBMITTED has no action.
        'Submitted' => [S::SUBMITTED, []],
        'CMO Intake' => [S::CMO_INTAKE, ['cmo' => ['forward_for_review']]],
        // Group D2: one "Create File Number" step (prepare_file) once the gate passes.
        'In Review' => [S::IN_REVIEW, ['cmo' => ['prepare_file'], 'technocrat' => ['record_technical'], 'cab' => ['record_funding']]],
        'Ready for File' => [S::READY_FOR_FILE, ['cmo' => ['prepare_file']]],
        'File Prepared' => [S::FILE_PREPARED, ['cmo' => ['send_to_legal']]],
        'With Legal' => [S::WITH_LEGAL, ['legal' => ['legal_decision']]],
        'With PS' => [S::WITH_PS, ['ps' => ['ps_decision']]],
        'Non-Objection Granted' => [S::NON_OBJECTION_GRANTED, ['cmo' => ['issue_letter']]],
        'Letter Issued' => [S::LETTER_ISSUED, ['cmo' => ['close_case']]],
        'Returned to CMO' => [S::RETURNED_TO_CMO, ['cmo' => ['route_technocrats', 'route_legal']]],
        'Closed' => [S::CLOSED, []],
    ];
}

const NS_HOLDERS = [
    'SUBMITTED' => "CMO's Office", 'CMO_INTAKE' => "CMO's Office", 'IN_REVIEW' => 'Technocrats and CAB',
    'READY_FOR_FILE' => "CMO's Office", 'FILE_PREPARED' => "CMO's Office", 'WITH_LEGAL' => 'Legal Unit',
    'WITH_PS' => 'PS Office', 'NON_OBJECTION_GRANTED' => "CMO's Office", 'LETTER_ISSUED' => "CMO's Office",
    'RETURNED_TO_CMO' => "CMO's Office", 'CLOSED' => null,
];

// 1. The matrix -----------------------------------------------------------------

it('gives each actor exactly the actions their permission allows, and everyone the holder and instruction', function (S $status, array $expected) {
    $actors = nsActors();
    $case = nsCase($status, $actors);

    foreach ($actors as $name => $user) {
        $next = NextStep::for($case, $user);

        expect(nsStepKeys($next))->toBe($expected[$name] ?? [], "{$status->value} as {$name}")
            ->and($next['holder'])->toBe(NS_HOLDERS[$status->value])
            ->and($next['stage'])->toBe(StageWording::STAGES[$status->value]['stage'])
            ->and($next['instruction'])->toBeString()->not->toBe('');

        if ($status !== S::RETURNED_TO_CMO) {
            expect($next['instruction'])->toBe(StageWording::vendor(StageWording::STAGES[$status->value]['instruction'], $case->organisation->name));
        }

        // At most one primary, and only when there are step actions ("Query the Vendor" is never primary).
        expect(count(array_filter(array_column($next['actions'], 'primary'))))->toBe(nsStepKeys($next) === [] ? 0 : 1);
    }
})->with(nsMatrix());

it('never gives a Technocrat a CMO action', function () {
    $actors = nsActors();

    foreach (nsMatrix() as [$status]) {
        $keys = nsKeys(NextStep::for(nsCase($status, $actors), $actors['technocrat']));
        expect(array_diff($keys, ['record_technical']))->toBe([], $status->value);
    }
});

// Kyle, 2026-12-03 (D3): the CMO's desk may query the vendor from the Next Step card.
it('offers the CMO desk "Query the Vendor" first, never primary, on every open case', function (S $status) {
    $actors = nsActors();
    $case = nsCase($status, $actors);

    $next = NextStep::for($case, $actors['cmo']);
    $query = $next['actions'][0];

    expect($query)->toMatchArray([
        'key' => 'raise_vendor_query',
        'label' => 'Query the Vendor',
        'destination' => $case->organisation->name,
        'enabled' => true,
        'primary' => false,
    ])
        ->and($query['confirm']['title'])->toBe('Query '.$case->organisation->name)
        ->and(collect($next['actions'])->where('key', 'raise_vendor_query'))->toHaveCount(1);

    foreach (['technocrat', 'cab', 'legal', 'ps', 'registry'] as $who) {
        expect(nsKeys(NextStep::for($case, $actors[$who])))->not->toContain('raise_vendor_query', "{$status->value} as {$who}");
    }
})->with([S::SUBMITTED, S::CMO_INTAKE, S::IN_REVIEW, S::FILE_PREPARED, S::RETURNED_TO_CMO, S::LETTER_ISSUED]);

it('does not offer "Query the Vendor" on a closed case', function () {
    $actors = nsActors();

    expect(nsKeys(NextStep::for(nsCase(S::CLOSED, $actors), $actors['cmo'])))->toBe([]);
});

it('gives the auditor no case page and no actions', function () {
    $actors = nsActors();
    $case = nsCase(S::IN_REVIEW, $actors);

    // IT-ADMIN: no case work at all, so the whole case area is 404 (EnsureCaseAreaAccess), the list included.
    $this->actingAs($actors['auditor'])->get(route('cases.index'))->assertNotFound();
    $this->actingAs($actors['auditor'])->get(route('cases.show', $case))->assertNotFound();
    expect(NextStep::for($case, $actors['auditor'])['actions'])->toBe([]);
});

// Kyle, 2026-12-13: the Super Admin reads the case but acts on it only by acting as another user.
it('shows system_admin the case page with no actions', function () {
    $actors = nsActors();
    $case = nsCase(S::IN_REVIEW, $actors);

    $this->actingAs($actors['system_admin'])->get(route('cases.index'))->assertOk();
    $this->actingAs($actors['system_admin'])->get(route('cases.show', $case))->assertOk();
    expect(NextStep::for($case, $actors['system_admin'])['actions'])->toBe([]);
});

// 2. Destinations, labels and confirmations --------------------------------------

it('labels each forwarding button with its destination and repeats it in the confirmation', function (S $status, string $actor, string $key, ?string $destination) {
    $actors = nsActors();
    $case = nsCase($status, $actors);
    $destination ??= $case->organisation->name; // the letter goes to the vendor

    $action = collect(NextStep::for($case, $actors[$actor])['actions'])->firstWhere('key', $key);

    expect($action['destination'])->toBe($destination)
        ->and($action['label'])->toEndWith($destination)
        ->and($action['confirm']['button'])->toBe($action['label'])
        ->and($action['confirm']['title'])->toContain($destination)
        ->and($action['confirm']['body'])->not->toBe('')
        // On a returned case the suggested route is the primary one (Technocrats after a Legal query).
        ->and($action['primary'])->toBe($key !== 'route_legal');
})->with([
    'intake to review' => [S::CMO_INTAKE, 'cmo', 'forward_for_review', 'Technocrats and CAB'],
    'file to Legal' => [S::FILE_PREPARED, 'cmo', 'send_to_legal', 'Legal Unit'],
    'returned to Technocrats' => [S::RETURNED_TO_CMO, 'cmo', 'route_technocrats', 'Technocrats'],
    'returned to Legal' => [S::RETURNED_TO_CMO, 'cmo', 'route_legal', 'Legal Unit'],
    'letter to vendor' => [S::NON_OBJECTION_GRANTED, 'cmo', 'issue_letter', null],
]);

it('takes the vendor name from the organisation', function () {
    $actors = nsActors();
    $case = nsCase(S::NON_OBJECTION_GRANTED, $actors);
    $case->organisation->forceFill(['name' => 'Renamed Supplies Ltd '.Str::random(4)])->save();
    $case->unsetRelation('organisation');
    $name = $case->organisation()->value('name');

    $next = NextStep::for($case, $actors['cmo']);

    expect(collect($next['actions'])->firstWhere('key', 'issue_letter')['label'])->toBe('Issue Letter to '.$name)
        ->and($next['instruction'])->toContain($name);
});

it('does not claim an email in any confirmation', function (S $status) {
    $actors = nsActors();
    $case = nsCase($status, $actors);

    foreach ($actors as $user) {
        foreach (NextStep::for($case, $user)['actions'] as $action) {
            expect(Str::lower($action['confirm']['body']))->not->toContain('will be emailed')
                ->and(Str::lower($action['confirm']['body']))->not->toContain('notif');
        }
    }
})->with(array_values(array_filter(array_map(fn (array $row) => $row[0], nsMatrix()), fn (S $s) => ! $s->isTerminal())));

it('offers a returned case only the destinations the rules allow, suggesting Technocrats after a Legal query', function () {
    $actors = nsActors();
    $case = nsCase(S::RETURNED_TO_CMO, $actors);
    (new CaseTransition)->forceFill([
        'case_id' => $case->id, 'from_status' => S::WITH_LEGAL, 'to_status' => S::RETURNED_TO_CMO,
        'actor_id' => $actors['legal']->id, 'reason' => 'Query about the contract terms',
    ])->save();

    $next = NextStep::for($case, $actors['cmo']);
    $primary = collect($next['actions'])->firstWhere('primary', true);

    expect(nsKeys($next))->not->toContain('route_ps')
        ->and($primary['key'])->toBe('route_technocrats')
        ->and($primary['route'])->toBe('technocrats')
        ->and($next['instruction'])->toContain('Legal Unit')->toContain('Technocrats');
});

// 3. The In Review gate ------------------------------------------------------------

// Kyle, 2026-12-07: the hardcopy no longer blocks; it stays on the checklist as information.
it('blocks Create File Number until technical and funding are done, naming the unit that holds each missing one, never the hardcopy', function () {
    $actors = nsActors();
    $case = nsCase(S::IN_REVIEW, $actors, [
        'technical_track' => TrackStatus::PENDING,
        'hardcopy_received_on' => null, 'hardcopy_received_at' => null, 'hardcopy_received_by' => null,
    ]);

    $next = NextStep::for($case, $actors['cmo']);
    $ready = collect($next['actions'])->firstWhere('key', 'prepare_file');
    $checklist = collect($next['checklist'])->keyBy('key');

    // Kyle, 2026-12-03 (Group C): the unit, never a named officer.
    expect($ready['label'])->toBe('Create File Number')
        ->and($ready['primary'])->toBeTrue()
        ->and($ready['enabled'])->toBeFalse()
        ->and($ready['disabled_reason'])->toContain('Technical Consideration (Technocrats)')
        ->not->toContain($actors['technocrat']->name)
        ->not->toContain('Hardcopy')
        ->not->toContain('Funding')
        ->and($checklist->keys()->all())->toBe(['hardcopy', 'technical', 'funding'])
        ->and($checklist['funding']['done'])->toBeTrue()
        ->and($checklist['technical']['done'])->toBeFalse()
        ->and($checklist['technical']['people'])->toBe([])
        ->and($checklist['funding']['holder'])->toBe('CAB')
        // The CMO may record the hardcopy, so the inline form is there.
        ->and($checklist['hardcopy']['hardcopy_form'])->not->toBeNull()
        ->and($checklist['hardcopy']['hardcopy_form']['earliest'])->toBeNull() // any past date
        ->and($checklist['hardcopy']['done'])->toBeFalse();

    // With technical done too, Create File Number is open although the hardcopy is still missing.
    $open = nsCase(S::IN_REVIEW, $actors, [
        'technical_track' => TrackStatus::FAVOURABLE, 'funding_track' => TrackStatus::CONFIRMED,
        'hardcopy_received_on' => null, 'hardcopy_received_at' => null, 'hardcopy_received_by' => null,
    ]);
    $openReady = collect(NextStep::for($open, $actors['cmo'])['actions'])->firstWhere('key', 'prepare_file');
    expect($openReady['enabled'])->toBeTrue()->and($openReady['disabled_reason'])->toBeNull();

    // Kyle, 2026-11-26: a Technocrat sees only their own item (no hardcopy, no funding) and no CMO button;
    // CAB sees only theirs, ticked once recorded.
    $tech = NextStep::for($case, $actors['technocrat']);
    $cab = NextStep::for($case, $actors['cab']);
    expect(array_column($tech['checklist'], 'key'))->toBe(['technical'])
        ->and(nsKeys($tech))->toBe(['record_technical'])
        ->and(array_column($cab['checklist'], 'key'))->toBe(['funding'])
        ->and($cab['checklist'][0]['finished'])->toBeTrue()
        ->and($cab['holder'])->toBe('CAB');

    // All three done: enabled, no reason.
    $done = nsCase(S::IN_REVIEW, $actors);
    $ready = collect(NextStep::for($done, $actors['cmo'])['actions'])->firstWhere('key', 'prepare_file');
    expect($ready['enabled'])->toBeTrue()->and($ready['disabled_reason'])->toBeNull();
});

it('names no assigned officer, only the plain date the file arrived', function () {
    $actors = nsActors();
    $case = nsCase(S::WITH_LEGAL, $actors);
    (new CaseTransition)->forceFill([
        'case_id' => $case->id, 'from_status' => S::FILE_PREPARED, 'to_status' => S::WITH_LEGAL,
        'actor_id' => $actors['cmo']->id, 'created_at' => CarbonImmutable::parse('2026-03-04 15:00:00', 'UTC'),
    ])->save();

    $next = NextStep::for($case, $actors['ps']);

    // Kyle, 2026-12-03 (Group C): the case is with the Legal Unit, not a named officer.
    expect($next['assigned'])->toBe([])
        ->and($next['holder'])->toBe('Legal Unit')
        ->and($next['since'])->toBe('2026-03-04')
        ->and($next['since_label'])->toBe('4 Mar 2026')
        ->and($next['actions'])->toBe([]);
});

// 4. The page and the vendor --------------------------------------------------------

it('sends the Next Step to the staff case page', function () {
    $actors = nsActors();
    $case = nsCase(S::CMO_INTAKE, $actors);

    $props = pageProps($this->actingAs($actors['cmo'])->get(route('cases.show', $case))->assertOk());

    expect($props['next_step'])->toBe(NextStep::for($case, $actors['cmo']))
        ->and(collect($props['next_step']['actions'])->firstWhere('primary', true)['label'])->toBe('Send to Technocrats and CAB');
});

it('never gives a vendor any of the Next Step', function (S $status) {
    $actors = nsActors();
    $case = nsCase($status, $actors);
    $vendor = vendorUser($case->organisation()->first());

    $this->actingAs($vendor)->get(route('cases.show', $case))->assertForbidden();

    $props = Arr::except(pageProps($this->actingAs($vendor)->get(route('requests.show', $case))->assertOk()), ['quote']);
    $scan = scanProps($props);
    foreach (['next_step', 'checklist', 'disabled_reason', 'since_label', 'holder', 'assigned'] as $key) {
        expect($scan['keys'])->not->toContain($key);
    }
    $words = [StageWording::TECHNOCRATS_AND_CAB, StageWording::LEGAL_UNIT, StageWording::PS_OFFICE, StageWording::CMO_OFFICE, 'Where This File Is',
        ...array_column(StageWording::STAGES, 'instruction')];
    foreach ($scan['strings'] as $string) {
        foreach ($words as $word) {
            expect($string)->not->toContain($word);
        }
    }
})->with([S::IN_REVIEW, S::WITH_LEGAL, S::WITH_PS, S::RETURNED_TO_CMO]);

// 5. Static guard: React renders the DTO and holds no status or destination names ------

it('keeps status and destination names out of the case React files', function () {
    $root = base_path('resources/js');
    $all = [...glob("{$root}/components/cases/*.tsx"), "{$root}/pages/cases/show.tsx"];
    $actionFiles = array_map(fn (string $f) => "{$root}/components/cases/{$f}.tsx",
        ['next-step-card', 'case-actions', 'send-to-unit', 'legal-actions', 'ps-actions', 'letter-actions', 'review-actions']);

    $codes = array_map(fn (S $s) => $s->value, S::cases());
    foreach ($all as $file) {
        $source = file_get_contents($file);
        foreach ($codes as $code) {
            expect(preg_match("/['\"`]{$code}['\"`]/", $source))->toBe(0, basename($file)." holds the status code {$code}");
        }
    }

    $names = [StageWording::CMO_OFFICE, StageWording::TECHNOCRATS_AND_CAB, StageWording::LEGAL_UNIT, StageWording::PS_OFFICE, 'PS office', 'the CMO'];
    foreach ($actionFiles as $file) {
        $source = nsCodeOnly(file_get_contents($file)); // comments may name a unit; code may not
        foreach ($names as $name) {
            expect($source)->not->toContain($name, basename($file)." holds the destination \"{$name}\"");
        }
        foreach (StageWording::STAGES as $entry) {
            expect($source)->not->toContain($entry['instruction']);
        }
    }
});

/** A TSX source without its comments (block, JSX and line comments). */
function nsCodeOnly(string $source): string
{
    $source = preg_replace('#\{?/\*.*?\*/\}?#s', '', $source);

    return preg_replace('#(^|\s)//[^\n]*#', '$1', $source);
}

// Kyle, 2026-12-09 (CMO Intake pop-up): one footer, Export PDF on the left and the steps
// on the right (secondary first, primary last); a flat status strip; the hardcopy date beside Save.
it('lays out the case actions pop-up with Export PDF left and the steps right', function () {
    $root = base_path('resources/js/components/cases');
    $card = nsCodeOnly(file_get_contents("{$root}/next-step-card.tsx"));

    $export = strpos($card, 'Export PDF');
    $secondary = strpos($card, '{secondary.map(');
    $primary = strpos($card, '{primary.map(');

    expect($export)->not->toBeFalse()
        ->and($secondary)->not->toBeFalse()
        ->and($primary)->not->toBeFalse()
        ->and($export < $secondary && $secondary < $primary)->toBeTrue()
        ->and($card)->toContain('justify-between')
        ->and($card)->toContain('>Held By<')
        ->and($card)->toContain('<HardcopyRecordForm')
        ->and(stripos($card, 'Where This File Is'))->toBeFalse()
        ->and(stripos($card, 'cover-sheet'))->toBeFalse()
        ->and($card)->toContain('<SendToUnit')
        ->and(file_exists("{$root}/forward-for-review.tsx"))->toBeFalse()
        ->and(file_exists("{$root}/send-to-unit.tsx"))->toBeTrue();
});

// Kyle, 2026-12-09: Send to Technocrats and CAB (and Send to Legal Unit) open their Instruction field in the
// Next Step pop-up itself: one pop-up, not two.
it('opens the send-to-unit form inside the Next Step pop-up, not a second pop-up', function () {
    $root = resource_path('js/components/cases');
    $card = file_get_contents("{$root}/next-step-card.tsx");
    $unit = file_get_contents("{$root}/send-to-unit.tsx");

    expect($card)->toContain('const opensInCard = (key: string) => INLINE.includes(key) || key in UNIT_ROUTES;')
        ->and($card)->toContain("case 'forward_for_review':")
        ->and($card)->toContain("case 'send_to_legal':")
        ->and($unit)->toContain('<ActionPanel')
        ->and($unit)->not->toContain('<Dialog')
        ->and($unit)->toContain('Instruction')
        ->and($unit)->toContain('autoFocus');
});

it('counts waiting since from the latest submission when no transition has the current status', function () {
    $actors = nsActors();
    $case = nsCase(S::SUBMITTED, $actors, [
        'submitted_at' => CarbonImmutable::parse('2026-03-01 15:00:00', 'UTC'),
        'resubmitted_at' => CarbonImmutable::parse('2026-03-12 15:00:00', 'UTC'),
    ]);

    $next = NextStep::for($case, $actors['cmo']);

    expect($next['since'])->toBe('2026-03-12')
        ->and($next['since_label'])->toBe('12 Mar 2026');
});
