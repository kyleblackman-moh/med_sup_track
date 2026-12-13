<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus as S;
use App\Enums\QueryStatus;
use App\Enums\Role;
use App\Models\CaseQuery;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\QueryRoute;
use App\Models\User;
use App\Notifications\Queries\DirectQueryActivity;
use App\Notifications\Queries\ForwardRequired;
use App\Notifications\Queries\QueryAnswered;
use App\Notifications\Queries\QueryRaised;
use App\Notifications\Vendor\VendorQueryReceived;
use App\Queries\QueryAccess;
use App\Queries\QueryInbox;
use App\Queries\QueryService;
use App\Queries\QueryView;
use App\Support\WorkQueue;
use App\Workflow\NextStep;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// OVERNIGHT-2 (D2-D5): query loops, driven through the real routes.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    Notification::fake();

    $this->org = vendorOrg();
    $this->a = qlActors($this->org);
    $this->case = qlCase($this->a, S::WITH_LEGAL);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
});

/** @return array<string, User> */
function qlActors($org): array
{
    $tag = Str::upper(Str::random(4));

    return [
        'cmo' => caseUser(Role::Cmo, ['name' => "QL CMO {$tag}"]),
        'technocrat' => caseUser(Role::Technocrat, ['name' => "QL Tech {$tag}"]),
        'other_technocrat' => caseUser(Role::Technocrat, ['name' => "QL Tech Two {$tag}"]),
        'cab' => caseUser(Role::CabOfficer, ['name' => "QL CAB {$tag}"]),
        'legal' => caseUser(Role::LegalOfficer, ['name' => "QL Legal {$tag}"]),
        'ps' => caseUser(Role::PsOffice, ['name' => "QL PS {$tag}"]),
        'registry' => caseUser(Role::CmoRegistry, ['name' => "QL Registry {$tag}"]),
        'vendor' => vendorUser($org, ['name' => "QL Vendor {$tag}"]),
        'other_vendor' => vendorUser(vendorOrg(), ['name' => "QL Other Vendor {$tag}"]),
        'system_admin' => caseUser(Role::SystemAdmin),
        'auditor' => caseUser(Role::Auditor),
    ];
}

/** A case at $status with the Technocrat, CAB and Legal desks assigned (the second Technocrat is not). */
function qlCase(array $a, S $status): ProcurementCase
{
    $case = makeCase([
        'org_id' => $a['vendor']->org_id,
        'created_by' => $a['vendor']->id,
        'status' => $status,
        'reference_no' => 'NR-QL-'.Str::upper(Str::random(8)),
        'submitted_at' => now()->subDays(5),
    ]);
    // With their desk purposes, so the case's own actions (for example the Legal decision) apply.
    foreach ([[Role::Technocrat, 'technocrat', 'technical'], [Role::CabOfficer, 'cab', 'funding'], [Role::LegalOfficer, 'legal', 'legal']] as [$role, $key, $purpose]) {
        DB::table('case_assignments')->where('id', assign($case, $role, $a[$key])->id)->update(['purpose' => $purpose]);
    }

    return ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
}

function qlRoute(string $from, string $to): QueryRoute
{
    return QueryRoute::query()->where('from_role', $from)->where('to_role', $to)->firstOrFail();
}

/** Raise through the real route; returns the new query. */
function qlRaise(User $user, ProcurementCase $case, QueryRoute $route, string $body = 'Please confirm the clause.'): CaseQuery
{
    test()->actingAs($user)->post(route('cases.queries.store', $case), ['route' => $route->id, 'body' => $body])
        ->assertSessionHasNoErrors()->assertRedirect();

    return CaseQuery::withoutGlobalScopes()->where('case_id', $case->id)->latest('created_at')->latest('id')->firstOrFail();
}

function qlHeld(CaseQuery $query): QueryMessage
{
    return QueryMessage::query()->where('query_id', $query->id)->whereNull('forwarded_at')->where('requires_forward', true)->latest('created_at')->firstOrFail();
}

/** The query ids $user sees on $case through the staff DTO. */
function qlSees(User $user, ProcurementCase $case): array
{
    test()->actingAs($user);

    return array_column(QueryView::forStaff(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $user)['queries'], 'id');
}

/** The CMO's desk forwards the latest held message of $query (D4: every route is via the CMO). */
function qlForward(array $a, ProcurementCase $case, CaseQuery $query): void
{
    test()->actingAs($a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qlHeld($query)->id]))
        ->assertSessionHasNoErrors()->assertRedirect();
}

function qlFresh(CaseQuery $query): CaseQuery
{
    return CaseQuery::withoutGlobalScopes()->findOrFail($query->id);
}

// D2: staff flows ---------------------------------------------------------------

it('holds a Legal query for the CMO, then delivers it once forwarded', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'), 'Legal words for the Technocrats');

    expect(qlFresh($query)->status)->toBe(QueryStatus::AWAITING_FORWARD)
        ->and(qlSees($this->a['legal'], $this->case))->toBe([$query->id])
        ->and(qlSees($this->a['cmo'], $this->case))->toBe([$query->id])
        ->and(qlSees($this->a['technocrat'], $this->case))->toBe([]);

    // The Technocrat cannot reach it at all while it is held.
    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'An answer'])->assertNotFound();

    $cmoView = QueryView::forStaff($this->case, $this->a['cmo'])['queries'][0];
    expect($cmoView['messages'][0]['forward']['label'])->toBe('Forward Query to Technocrats')
        ->and($cmoView['waiting_on'])->toBe("Waiting on the CMO's Office to forward it");

    $held = qlHeld($query);
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, $held->id]))
        ->assertSessionHasNoErrors()->assertRedirect();

    $forwarded = QueryMessage::findOrFail($held->id);
    expect((int) $forwarded->forwarded_by_cmo_id)->toBe($this->a['cmo']->id)
        ->and($forwarded->forwarded_at)->not->toBeNull()
        ->and($forwarded->body)->toBe('Legal words for the Technocrats')
        ->and(qlFresh($query)->status)->toBe(QueryStatus::OPEN)
        ->and(qlSees($this->a['technocrat'], $this->case))->toBe([$query->id]);
});

// Kyle, 2026-11-27: forwarding and answering are each a part done: back to To Do, and the
// counts drop. Once the answer is back with the raiser, nothing waits on anyone.
it('goes back to To Do after a forward and an answer, and clears every count once answered', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));
    // This query only (a shared database may hold other open queries).
    $due = fn (User $u) => collect(QueryInbox::due($u))->filter(fn (array $d) => (string) $d['query']->getKey() === (string) $query->id)->count();
    $needs = fn (User $u) => collect(QueryView::forStaff($this->case, $u)['queries'])->firstWhere('id', (string) $query->id);

    expect($due($this->a['cmo']))->toBe(1);
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]))
        ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
    expect($due($this->a['cmo']))->toBe(0)
        ->and($due($this->a['technocrat']))->toBe(1);

    $this->actingAs($this->a['technocrat']);
    expect($needs($this->a['technocrat'])['needs_my_answer'])->toBeTrue();
    $this->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'The technical answer'])
        ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
    expect($due($this->a['technocrat']))->toBe(0);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]))->assertSessionHasNoErrors();

    expect(qlFresh($query)->status)->toBe(QueryStatus::ANSWERED);
    foreach (['cmo', 'technocrat', 'legal'] as $who) {
        $this->actingAs($this->a[$who]);
        $view = $needs($this->a[$who]);
        expect($due($this->a[$who]))->toBe(0)
            ->and($view['needs_my_answer'])->toBeFalse()
            ->and($view['needs_my_forward'])->toBeFalse();
    }
    // The raiser can still reply to the answer, without that counting as waiting work.
    expect($needs($this->a['legal'])['can_reply'])->toBeTrue();
});

it('returns the answer by the reverse route, held for the CMO again', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));

    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'The technical answer'])
        ->assertSessionHasNoErrors();

    $answer = qlHeld($query);
    expect($answer->author_role)->toBe('technocrat')
        ->and($answer->recipient_role)->toBe('legal_officer')
        ->and(qlFresh($query)->status)->toBe(QueryStatus::AWAITING_FORWARD);

    $this->actingAs($this->a['legal']);
    $legalView = QueryView::forStaff($this->case, $this->a['legal'])['queries'][0];
    expect(array_column($legalView['messages'], 'body'))->not->toContain('The technical answer');

    $this->actingAs($this->a['cmo']);
    expect(QueryView::forStaff($this->case, $this->a['cmo'])['queries'][0]['messages'][1]['forward']['label'])->toBe('Forward Query to Legal Unit');
    $this->post(route('cases.queries.forward', [$this->case, $query->id, $answer->id]))->assertSessionHasNoErrors();

    $this->actingAs($this->a['legal']);
    $legalView = QueryView::forStaff($this->case, $this->a['legal'])['queries'][0];
    expect(array_column($legalView['messages'], 'body'))->toContain('The technical answer')
        ->and(qlFresh($query)->status)->toBe(QueryStatus::ANSWERED);
});

// Kyle, 2026-12-03 (D4): a Technocrat's query to the vendor goes via the CMO's Office.
it('holds a Technocrat query to the vendor for the CMO, who forwards it but does not reply', function () {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'));

    expect(qlFresh($query)->status)->toBe(QueryStatus::AWAITING_FORWARD)
        ->and(QueryMessage::where('query_id', $query->id)->value('visibility'))->toBe('external')
        ->and((bool) QueryMessage::where('query_id', $query->id)->value('requires_forward'))->toBeTrue()
        ->and(qlVendorQueries($this->a['vendor'], $this->case))->toBe([]);

    $this->actingAs($this->a['cmo']);
    $cmoView = QueryView::forStaff($this->case, $this->a['cmo'])['queries'][0];
    expect($cmoView['read_only'])->toBeTrue()
        ->and($cmoView['can_reply'])->toBeFalse()
        ->and($cmoView['messages'][0]['forward'])->not->toBeNull();

    $this->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'CMO words'])->assertForbidden();

    qlForward($this->a, $this->case, $query);

    expect(qlFresh($query)->status)->toBe(QueryStatus::OPEN)
        ->and(qlVendorQueries($this->a['vendor'], $this->case))->toHaveCount(1);
});

// D3/D4: the CMO's own query to the vendor needs no forward, and nor does the vendor's answer to it.
it('delivers the CMO\'s own query to the vendor at once, and the answer straight back', function () {
    $query = qlRaise($this->a['cmo'], $this->case, qlRoute('cmo', 'vendor_applicant'), 'CMO question for the vendor');

    expect(qlFresh($query)->status)->toBe(QueryStatus::OPEN)
        ->and((bool) $query->via_cmo)->toBeTrue()
        ->and((bool) QueryMessage::where('query_id', $query->id)->value('requires_forward'))->toBeFalse()
        ->and(qlVendorQueries($this->a['vendor'], $this->case)[0]['messages'][0]['body'])->toBe('CMO question for the vendor')
        ->and(qlNotified(VendorQueryReceived::class))->toBe(qlIds($this->a['vendor']))
        ->and(qlNotified(ForwardRequired::class))->toBe([]);

    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$this->case, $query->id]), ['body' => 'Vendor answer to the CMO'])
        ->assertSessionHasNoErrors()->assertRedirect();

    $reply = QueryMessage::where('query_id', $query->id)->latest('created_at')->latest('id')->firstOrFail();
    expect($reply->recipient_role)->toBe('cmo')
        ->and((bool) $reply->requires_forward)->toBeFalse()
        ->and(qlFresh($query)->status)->toBe(QueryStatus::ANSWERED);
});

it('offers only the active routes for the actor', function (string $actor, array $expected) {
    $this->actingAs($this->a[$actor]);
    $routes = QueryView::forStaff($this->case, $this->a[$actor])['raise']['routes'] ?? [];
    $ids = array_column($routes, 'id');

    $want = collect($expected)->map(fn (array $r) => qlRoute(...$r)->id)->sort()->values()->all();
    expect(collect($ids)->sort()->values()->all())->toBe($want);
})->with([
    'Legal' => ['legal', [['legal_officer', 'technocrat']]],
    'Technocrat' => ['technocrat', [['technocrat', 'vendor_applicant'], ['technocrat', 'cmo']]],
    'PS' => ['ps', [['ps_office', 'technocrat'], ['ps_office', 'legal_officer']]],
    // D3 (2026-12-03): the CMO may query the vendor.
    'CMO' => ['cmo', [['cmo', 'legal_officer'], ['cmo', 'technocrat'], ['cmo', 'vendor_applicant']]],
    'CAB' => ['cab', []],
    'Registry' => ['registry', []],
]);

it('refuses a route that is not the actor\'s, or switched off', function () {
    $this->actingAs($this->a['legal'])->post(route('cases.queries.store', $this->case), ['route' => qlRoute('ps_office', 'technocrat')->id, 'body' => 'Hello there'])
        ->assertSessionHasErrors('route');

    DB::table('query_routes')->where('from_role', 'legal_officer')->update(['active' => false]);
    $this->actingAs($this->a['legal'])->post(route('cases.queries.store', $this->case), ['route' => qlRoute('legal_officer', 'technocrat')->id, 'body' => 'Hello there'])
        ->assertForbidden();

    expect(CaseQuery::withoutGlobalScopes()->where('case_id', $this->case->id)->count())->toBe(0);
});

it('lets either side or the CMO close a query, and then nobody adds to it', function (string $closer) {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'));

    $this->actingAs($this->a[$closer])->post(route('cases.queries.close', [$this->case, $query->id]))->assertSessionHasNoErrors();

    expect(qlFresh($query)->status)->toBe(QueryStatus::CLOSED)
        ->and((int) qlFresh($query)->resolved_by)->toBe($this->a[$closer]->id);

    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'Late words'])->assertForbidden();
})->with(['technocrat', 'cmo']);

it('never changes the case status and records no message text in the audit log', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'), 'Very private legal wording');
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));
    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'Private technical wording']);
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.close', [$this->case, $query->id]));

    $rows = DB::table('audit_logs')->where('case_id', $this->case->id)->where('action', 'like', 'query.%')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([
        AuditAction::QueryRaised->value, AuditAction::QueryForwarded->value, AuditAction::QueryMessagePosted->value, AuditAction::QueryClosed->value,
    ]);
    foreach ($rows as $row) {
        expect((string) $row->metadata)->not->toContain('wording');
    }
    expect(ProcurementCase::withoutGlobalScopes()->find($this->case->id)->status)->toBe(S::WITH_LEGAL);
});

it('returns 404 for a query on another case, and for staff who cannot see the case', function () {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'));
    $other = qlCase($this->a, S::IN_REVIEW);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.close', [$other, $query->id]))->assertNotFound();
    $this->actingAs($this->a['other_technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'Hi there'])->assertNotFound();
    $this->actingAs($this->a['auditor'])->post(route('cases.queries.store', $this->case), ['route' => 1, 'body' => 'Hi there'])->assertNotFound();
    // Kyle, 2026-12-13: the Super Admin sees the case but raises no query: 403, not 404.
    $this->actingAs($this->a['system_admin'])->post(route('cases.queries.store', $this->case), ['route' => 1, 'body' => 'Hi there'])->assertForbidden();
});

// D3: the vendor -------------------------------------------------------------------

function qlVendorQueries(User $vendor, ProcurementCase $case): array
{
    return test()->actingAs($vendor)->get(route('requests.show', $case))->assertOk()->viewData('page')['props']['queries'];
}

it('shows the vendor a Technocrat query once forwarded and takes a text reply', function () {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'), 'Please send the batch certificate.');
    qlForward($this->a, $this->case, $query);

    $queries = qlVendorQueries($this->a['vendor'], $this->case);
    expect($queries)->toHaveCount(1)
        ->and($queries[0]['title'])->toBe('Query From the Ministry of Health')
        ->and($queries[0]['messages'][0]['from_label'])->toBe('Ministry of Health')
        ->and($queries[0]['messages'][0]['body'])->toBe('Please send the batch certificate.')
        ->and($queries[0]['can_reply'])->toBeTrue();

    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$this->case, $query->id]), ['body' => 'Attached in Documents today.'])
        ->assertSessionHasNoErrors()->assertRedirect();

    $reply = QueryMessage::where('query_id', $query->id)->latest('created_at')->latest('id')->firstOrFail();
    expect($reply->author_role)->toBe('vendor_applicant')
        ->and($reply->recipient_role)->toBe('technocrat')
        ->and($reply->visibility)->toBe('external')
        // D4: the answer goes back via the CMO's Office too.
        ->and((bool) $reply->requires_forward)->toBeTrue()
        ->and(qlFresh($query)->status)->toBe(QueryStatus::AWAITING_FORWARD)
        ->and(qlVendorQueries($this->a['vendor'], $this->case)[0]['messages'][1]['from_label'])->toBe('You');

    qlForward($this->a, $this->case, $query);
    expect(qlFresh($query)->status)->toBe(QueryStatus::ANSWERED);
});

it('never shows the vendor an internal or held query', function () {
    qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'), 'Internal legal text');
    qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'), 'Internal technocrat text');

    expect(qlVendorQueries($this->a['vendor'], $this->case))->toBe([]);

    $page = $this->actingAs($this->a['vendor'])->get(route('requests.show', $this->case))->getContent();
    expect($page)->not->toContain('Internal legal text')->not->toContain('Internal technocrat text');
});

it('returns 404 to another organisation, and to a vendor on an internal query', function () {
    $direct = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'));
    $internal = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'));

    $this->actingAs($this->a['other_vendor'])->post(route('requests.queries.reply', [$this->case, $direct->id]), ['body' => 'Not mine'])->assertNotFound();
    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$this->case, $internal->id]), ['body' => 'Hello there'])->assertNotFound();
    // The staff routes are not for vendors.
    $this->actingAs($this->a['vendor'])->post(route('cases.queries.reply', [$this->case, $direct->id]), ['body' => 'Hello there'])->assertForbidden();
});

it('refuses a vendor reply once the case is closed', function () {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'));
    qlForward($this->a, $this->case, $query);
    DB::table('cases')->where('id', $this->case->id)->update(['status' => S::CLOSED->value]);

    expect(qlVendorQueries($this->a['vendor'], $this->case)[0]['can_reply'])->toBeFalse();
    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$this->case, $query->id]), ['body' => 'Too late'])->assertForbidden();
});

// D4: Next Step card, work queue and email --------------------------------------------

/** Who received $class, as a sorted list of user ids. */
function qlNotified(string $class): array
{
    $ids = [];
    foreach (Notification::getFacadeRoot()->sentNotifications() as $byId) {
        foreach ($byId as $id => $byClass) {
            if (isset($byClass[$class])) {
                $ids[] = (int) $id;
            }
        }
    }
    sort($ids);

    return $ids;
}

function qlIds(User ...$users): array
{
    $ids = array_map(fn (User $u) => (int) $u->id, $users);
    sort($ids);

    return $ids;
}

it('shows open queries on the Next Step card with the right action or who it waits on', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));
    $card = fn (User $u) => NextStep::for(ProcurementCase::withoutGlobalScopes()->findOrFail($this->case->id), $u)['queries'];

    $this->actingAs($this->a['cmo']);
    expect($card($this->a['cmo'])[0]['action'])->toBe('Forward Query to Technocrats');
    $this->actingAs($this->a['legal']);
    expect($card($this->a['legal'])[0]['action'])->toBeNull()
        ->and($card($this->a['legal'])[0]['waiting_on'])->toBe("Waiting on the CMO's Office to forward it");
    $this->actingAs($this->a['technocrat']);
    expect($card($this->a['technocrat']))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));

    $this->actingAs($this->a['technocrat']);
    expect($card($this->a['technocrat'])[0]['action'])->toBe('Answer Query');
    $this->actingAs($this->a['legal']);
    expect($card($this->a['legal'])[0]['waiting_on'])->toBe('Waiting on the Technocrats to answer');

    // An open query never blocks the case: the Legal decision is still offered.
    expect(collect(NextStep::for(ProcurementCase::withoutGlobalScopes()->findOrFail($this->case->id), $this->a['legal'])['actions'])->pluck('key')->all())
        ->toContain('legal_decision');
});

it('emails the CMO to forward a held message, the recipients once delivered, and the raiser the answer', function () {
    // Another CMO account: the one who forwards is never copied on their own action, this one is. The dev
    // database's own CMO accounts may also be copied, so the assertions name people instead of the whole set.
    $otherCmo = caseUser(Role::Cmo, ['name' => 'QL CMO Two']);
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));

    expect(qlNotified(ForwardRequired::class))->toContain($this->a['cmo']->id)
        ->and(qlNotified(QueryRaised::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));
    $raised = qlNotified(QueryRaised::class);
    expect($raised)->toContain($this->a['technocrat']->id)
        ->and($raised)->not->toContain($this->a['other_technocrat']->id) // cannot see the case
        ->and($raised)->not->toContain($this->a['legal']->id);

    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'Answer text']);
    expect(qlNotified(QueryAnswered::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));
    $answered = qlNotified(QueryAnswered::class);
    expect($answered)->toContain($this->a['legal']->id)
        ->and($answered)->toContain($otherCmo->id) // the CMO's Office copy
        ->and($answered)->not->toContain($this->a['cmo']->id) // the CMO who forwarded it is not copied
        ->and($answered)->not->toContain($this->a['technocrat']->id);
});

// D4 (2026-12-03): no direct route is left, so a Technocrat query to the vendor asks the CMO to
// forward it (no DirectQueryActivity), and the vendor hears only once it is forwarded.
it('asks the CMO to forward a Technocrat query to the vendor, then tells the vendor, with no message text', function () {
    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'), 'Secret-ish request wording');

    expect(qlNotified(ForwardRequired::class))->toContain($this->a['cmo']->id)
        ->and(qlNotified(VendorQueryReceived::class))->toBe([])
        ->and(qlNotified(DirectQueryActivity::class))->toBe([]);

    qlForward($this->a, $this->case, $query);

    expect(qlNotified(VendorQueryReceived::class))->toBe(qlIds($this->a['vendor']))
        ->and(qlNotified(DirectQueryActivity::class))->toBe([])
        ->and(qlNotified(QueryRaised::class))->toBe([]);

    $vendorNote = VendorQueryReceived::for($this->case);
    $cmoNote = new ForwardRequired($this->case->id, $this->case->reference_no);
    foreach ([[$vendorNote, $this->a['vendor']], [$cmoNote, $this->a['cmo']]] as [$note, $user]) {
        $mail = $note->toMail($user);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines, (string) $mail->actionText]);
        expect($text)->toContain($this->case->reference_no)->not->toContain('wording');
    }
    expect($vendorNote->toMail($this->a['vendor'])->introLines)->toBe(['You have a new query on '.$this->case->reference_no.'. Log in to respond.'])
        ->and($vendorNote->toMail($this->a['vendor'])->actionUrl)->toBe(route('requests.show', $this->case->id));
});

it("NOTIF-2: sends a vendor's Query Received to the submitter only, once per message, and nobody else's", function () {
    $colleague = vendorUser($this->a['vendor']->organisation);
    $inactive = vendorUser($this->a['vendor']->organisation, ['status' => User::STATUS_DISABLED]);

    $query = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'));
    qlForward($this->a, $this->case, $query);
    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $query->id]), ['body' => 'A follow-up for the vendor']);
    qlForward($this->a, $this->case, $query);

    $raised = [];
    foreach (Notification::getFacadeRoot()->sentNotifications() as $byId) {
        foreach ($byId as $id => $byClass) {
            $raised[(int) $id] = count($byClass[VendorQueryReceived::class] ?? []);
        }
    }
    $raised = array_filter($raised);
    expect($raised[$this->a['vendor']->id] ?? 0)->toBe(2)
        ->and($raised)->not->toHaveKey($colleague->id)
        ->and($raised)->not->toHaveKey($inactive->id)
        ->and($raised)->not->toHaveKey($this->a['other_vendor']->id);
});

it('puts Query to Forward in the CMO queue and Query to Answer in the recipient queue', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));
    $steps = function (User $u) {
        $this->actingAs($u);

        return collect(WorkQueue::for($u)['items'] ?? [])->where('case_id', $this->case->id)->pluck('step')->all();
    };

    expect($steps($this->a['cmo']))->toContain('query_forward')
        ->and($steps($this->a['technocrat']))->not->toContain('query_answer');

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));

    expect($steps($this->a['cmo']))->not->toContain('query_forward')
        ->and($steps($this->a['technocrat']))->toContain('query_answer');

    $this->actingAs($this->a['cmo']);
    $groups = collect(WorkQueue::for($this->a['cmo'])['groups'])->pluck('label', 'key');
    expect($groups['query_forward'])->toBe('Query to Forward');
});

// D5: route x actor x action ------------------------------------------------------------

const QL_ACTORS = ['cmo', 'technocrat', 'other_technocrat', 'cab', 'legal', 'ps', 'registry', 'vendor', 'other_vendor', 'system_admin', 'auditor'];

/** Actor keys for which $check is true, in QL_ACTORS order. */
function qlWho(array $a, callable $check): array
{
    return array_values(array_filter(QL_ACTORS, fn (string $k) => $check($a[$k])));
}

it('applies each route to every actor', function (string $from, string $to, string $raiser, ?array $held, array $delivered, array $repliers, array $closers) {
    $case = $this->case;
    $route = qlRoute($from, $to);
    $this->actingAs($this->a[$raiser]);
    $query = app(QueryService::class)->raise($case, $this->a[$raiser], (int) $route->id, 'Matrix question text');
    $fresh = fn () => CaseQuery::withoutGlobalScopes()->with('messages')->findOrFail($query->id);
    $sees = fn () => qlWho($this->a, fn (User $u) => QueryAccess::visibleQueries($u, $case)->pluck('id')->contains($query->id));

    // D4 (2026-12-03): every route is via the CMO, but where the CMO's desk is one end nothing is held.
    expect($route->via_cmo)->toBeTrue();
    if ($held !== null) {
        expect($sees())->toBe($held, 'held')
            ->and(qlWho($this->a, fn (User $u) => QueryAccess::forwardable($u, $case, $fresh()) !== null))->toBe(['cmo'], 'forwarders');
        $this->actingAs($this->a['cmo']);
        app(QueryService::class)->forward($case, $fresh(), $fresh()->messages->first(), $this->a['cmo']);
    } else {
        expect(qlWho($this->a, fn (User $u) => QueryAccess::forwardable($u, $case, $fresh()) !== null))->toBe([], 'nothing to forward where the CMO is one end');
    }

    expect($sees())->toBe($delivered, 'delivered')
        ->and(qlWho($this->a, fn (User $u) => QueryAccess::canReply($u, $case, $fresh())))->toBe($repliers, 'repliers')
        ->and(qlWho($this->a, fn (User $u) => QueryAccess::canClose($u, $case, $fresh())))->toBe($closers, 'closers');
})->with([
    'Technocrat to vendor, via CMO' => ['technocrat', 'vendor_applicant', 'technocrat', ['cmo', 'technocrat'],
        ['cmo', 'technocrat', 'vendor'], ['technocrat', 'vendor'], ['cmo', 'technocrat']],
    'Legal to Technocrats, via CMO' => ['legal_officer', 'technocrat', 'legal', ['cmo', 'legal'],
        ['cmo', 'technocrat', 'legal'], ['technocrat', 'legal'], ['cmo', 'technocrat', 'legal']],
    'PS to Technocrats, via CMO' => ['ps_office', 'technocrat', 'ps', ['cmo', 'ps'],
        ['cmo', 'technocrat', 'ps'], ['technocrat', 'ps'], ['cmo', 'technocrat', 'ps']],
    'PS to Legal, via CMO' => ['ps_office', 'legal_officer', 'ps', ['cmo', 'ps'],
        ['cmo', 'legal', 'ps'], ['legal', 'ps'], ['cmo', 'legal', 'ps']],
    'Technocrat to CMO' => ['technocrat', 'cmo', 'technocrat', null,
        ['cmo', 'technocrat'], ['cmo', 'technocrat'], ['cmo', 'technocrat']],
    'CMO to Legal' => ['cmo', 'legal_officer', 'cmo', null,
        ['cmo', 'legal'], ['cmo', 'legal'], ['cmo', 'legal']],
    'CMO to Technocrats' => ['cmo', 'technocrat', 'cmo', null,
        ['cmo', 'technocrat'], ['cmo', 'technocrat'], ['cmo', 'technocrat']],
    'CMO to vendor' => ['cmo', 'vendor_applicant', 'cmo', null,
        ['cmo', 'vendor'], ['cmo', 'vendor'], ['cmo']],
]);

it("refuses the forward to anyone but the CMO's desk", function (string $actor, int $status) {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));

    $this->actingAs($this->a[$actor])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]))->assertStatus($status);

    expect(qlHeld($query)->forwarded_at)->toBeNull();
})->with([
    'the raiser (403: may see, may not forward)' => ['legal', 403],
    'the held recipient (404: cannot see it yet)' => ['technocrat', 404],
    'PS (404)' => ['ps', 404],
    'a vendor (403 on the staff routes)' => ['vendor', 403],
]);

it('never puts an internal or held item, a staff name or a role in the vendor page', function () {
    $direct = qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'vendor_applicant'), 'External words for the vendor');
    qlForward($this->a, $this->case, $direct);
    qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'), 'Held legal words');
    qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'), 'Internal technocrat words');
    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.reply', [$this->case, $direct->id]), ['body' => 'Follow-up words for the vendor']);
    qlForward($this->a, $this->case, $direct);

    $response = $this->actingAs($this->a['vendor'])->get(route('requests.show', $this->case))->assertOk();
    $queries = json_encode($response->viewData('page')['props']['queries']);
    $page = $response->getContent();

    expect($queries)->toContain('External words for the vendor')->toContain('Follow-up words for the vendor');
    foreach (['Held legal words', 'Internal technocrat words', $this->a['technocrat']->name, $this->a['cmo']->name, $this->a['legal']->name] as $leak) {
        expect($page)->not->toContain($leak);
    }
    foreach (['technocrat', 'legal_officer', 'vendor_applicant', 'internal', 'via_cmo', 'Awaiting Forward', 'Technocrats'] as $internal) {
        expect($queries)->not->toContain($internal);
    }
});

it('keeps a held message from the recipient and the vendor until it is forwarded', function () {
    $query = qlRaise($this->a['ps'], $this->case, qlRoute('ps_office', 'legal_officer'), 'PS legal-related words');

    $this->actingAs($this->a['legal']);
    expect(QueryView::forStaff($this->case, $this->a['legal'])['queries'])->toBe([])
        ->and(json_encode(NextStep::for($this->case, $this->a['legal'])))->not->toContain('PS legal-related words');
    expect(qlVendorQueries($this->a['vendor'], $this->case))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$this->case, $query->id, qlHeld($query)->id]));

    $this->actingAs($this->a['legal']);
    expect(QueryView::forStaff($this->case, $this->a['legal'])['queries'][0]['messages'][0]['body'])->toBe('PS legal-related words');
    expect(qlVendorQueries($this->a['vendor'], $this->case))->toBe([]);
});

it('gives system_admin and the auditor no query content', function (string $actor) {
    qlRaise($this->a['technocrat'], $this->case, qlRoute('technocrat', 'cmo'));

    expect(QueryAccess::visibleQueries($this->a[$actor], $this->case))->toBeEmpty()
        ->and(QueryAccess::raisableRoutes($this->a[$actor], $this->case))->toBeEmpty();
    // Kyle, 2026-12-13: the Super Admin reads the case page (case.view_all), still without the queries.
    $response = $this->actingAs($this->a[$actor])->get(route('cases.show', $this->case));
    $actor === 'system_admin' ? $response->assertOk() : $response->assertNotFound();
})->with(['system_admin', 'auditor']);

it("cannot raise a query on a closed case, and staff never reach a draft's", function () {
    $closed = qlCase($this->a, S::CLOSED);
    expect(QueryAccess::raisableRoutes($this->a['cmo'], $closed))->toBeEmpty();

    $this->actingAs($this->a['technocrat'])->post(route('cases.queries.store', $closed), ['route' => qlRoute('technocrat', 'cmo')->id, 'body' => 'Too late'])
        ->assertForbidden();

    $draft = qlCase($this->a, S::DRAFT);
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.store', $draft), ['route' => qlRoute('cmo', 'legal_officer')->id, 'body' => 'Hello there'])
        ->assertNotFound();
});

// Kyle, 2026-12-08: the Raise Query pop-up's optional Subject.
it('saves the subject the raiser types, shows it to staff, and keeps it out of the audit log', function () {
    $this->actingAs($this->a['legal'])->post(route('cases.queries.store', $this->case), [
        'route' => qlRoute('legal_officer', 'technocrat')->id,
        'subject' => 'Missing stability data',
        'body' => 'Please confirm the stability data.',
    ])->assertSessionHasNoErrors();

    $query = CaseQuery::withoutGlobalScopes()->where('case_id', $this->case->id)->sole();
    $row = DB::table('audit_logs')->where('case_id', $this->case->id)->where('action', AuditAction::QueryRaised->value)->sole();

    expect($query->subject)->toBe('Missing stability data')
        ->and(QueryView::forStaff($this->case, $this->a['legal'])['queries'][0]['subject'])->toBe('Missing stability data')
        ->and((string) $row->metadata)->not->toContain('stability')
        ->and(json_decode((string) $row->metadata, true)['subject_length'])->toBe(22);
});

it('keeps the query type as the subject when none is typed, and shows no subject', function () {
    $query = qlRaise($this->a['legal'], $this->case, qlRoute('legal_officer', 'technocrat'));

    expect($query->subject)->toBe($query->type->label())
        ->and(QueryView::forStaff($this->case, $this->a['legal'])['queries'][0]['subject'])->toBeNull();
});

it('refuses a subject over 150 characters', function () {
    $this->actingAs($this->a['legal'])->post(route('cases.queries.store', $this->case), [
        'route' => qlRoute('legal_officer', 'technocrat')->id,
        'subject' => str_repeat('a', QueryService::SUBJECT_MAX + 1),
        'body' => 'Hello there',
    ])->assertSessionHasErrors('subject');
});
