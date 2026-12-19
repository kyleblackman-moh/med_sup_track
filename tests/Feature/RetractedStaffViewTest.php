<?php

use App\Enums\CaseStatus as S;
use App\Enums\ReviewDesk;
use App\Enums\Role;
use App\Http\Resources\Cases\StaffCaseDetail;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Queries\QueryAccess;
use App\Submissions\RetractCase;
use App\Workflow\TrackCalculator;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-04: staff can view a RETRACTED case but cannot act on it. DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    Mail::fake();
    Notification::fake();

    $this->org = vendorOrg();
    $this->vendor = vendorUser($this->org);
    $this->tech = caseUser(Role::Technocrat);
    $this->cab = caseUser(Role::CabOfficer);
    $this->cmo = caseUser(Role::Cmo);

    $case = makeCase([
        'org_id' => $this->org->id,
        'created_by' => $this->vendor->id,
        'status' => S::IN_REVIEW,
        'reference_no' => 'RSV-123',
        'submitted_at' => now()->subDays(3),
    ]);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => 'Paracetamol', 'din' => '02'])->save();
    foreach ([[Role::Technocrat, $this->tech, ReviewDesk::Technical], [Role::CabOfficer, $this->cab, ReviewDesk::Funding]] as [$role, $user, $desk]) {
        DB::table('case_assignments')->where('id', assign($case, $role, $user)->id)->update(['purpose' => $desk->value]);
    }
    // An earlier-round review outcome, so History has something to keep.
    DB::table('case_transitions')->insert(['case_id' => $case->id, 'from_status' => 'SUBMITTED', 'to_status' => 'IN_REVIEW', 'actor_id' => $this->cmo->id, 'acting_for_id' => null, 'reason' => null, 'created_at' => now()->subDays(2)]);

    app(RetractCase::class)->handle(ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $this->vendor, 'Wrong strength');
    $this->case = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
});

it('lets the cancelled reviewer open the case but not record a review', function () {
    expect($this->case->status)->toBe(S::RETRACTED);

    $this->actingAs($this->tech)->get(route('cases.show', $this->case))->assertOk();

    expect(TrackCalculator::canRecordReview($this->case, $this->tech, ReviewDesk::Technical))->toBeFalse()
        ->and(TrackCalculator::canRecordReview($this->case, $this->cab, ReviewDesk::Funding))->toBeFalse();

    $this->actingAs($this->tech)->post(route('cases.technical', $this->case), ['outcome' => 'favourable'])->assertForbidden();
    $this->actingAs($this->cab)->post(route('cases.funding', $this->case), ['outcome' => 'confirmed'])->assertStatus(403);
    expect(DB::table('case_track_events')->where('case_id', $this->case->id)->count())->toBe(0);
});

it('refuses the CMO every staff action on a retracted case', function () {
    foreach (['cases.forward', 'cases.prepare', 'cases.legal.send', 'cases.legal.decide', 'cases.ps.decide', 'cases.route.onward', 'cases.letter.issue', 'cases.close'] as $name) {
        $status = $this->actingAs($this->cmo)->post(route($name, $this->case), [])->getStatusCode();
        expect($status)->toBeIn([302, 403, 422], $name);
        expect(ProcurementCase::withoutGlobalScopes()->find($this->case->id)->status)->toBe(S::RETRACTED, $name);
    }
});

it('does not let anyone raise a query on a retracted case', function () {
    $route = DB::table('query_routes')->where('from_role', 'technocrat')->first();
    $routeId = $route?->id ?? 1;

    expect(QueryAccess::raisableRoutes($this->tech, $this->case)->isEmpty())->toBeTrue()
        ->and(QueryAccess::raisableRoutes($this->cmo, $this->case)->isEmpty())->toBeTrue();

    $this->actingAs($this->tech)->post(route('cases.queries.store', $this->case), ['route' => $routeId, 'body' => 'Please confirm the clause.'])->assertForbidden();
    expect(DB::table('queries')->where('case_id', $this->case->id)->count())->toBe(0);
});

it('keeps a retracted case off every To Do', function () {
    foreach ([$this->tech, $this->cab, $this->cmo, caseUser(Role::CmoRegistry)] as $user) {
        $queue = pageProps($this->actingAs($user)->get(route('dashboard'))->assertOk())['workQueue'];
        expect(collect($queue['items'] ?? [])->where('case_id', $this->case->id)->all())->toBe([]);
    }
});

it('shows the CMO the retracted case in All Cases as Retracted', function () {
    $props = pageProps($this->actingAs($this->cmo)->get(route('cases.index', ['org' => $this->org->id]))->assertOk());
    $row = collect($props['cases']['data'])->firstWhere('id', $this->case->id);

    expect($row)->not->toBeNull()
        ->and($row['status'])->toBe('RETRACTED')
        ->and($row['status_label'])->toBe('Retracted');
});

it('keeps the earlier round in History with a divider at the retraction row', function () {
    $timeline = pageProps($this->actingAs($this->cmo)->get(route('cases.show', $this->case))->assertOk())['timeline'];

    expect(collect($timeline)->pluck('to_label')->all())->toContain(S::IN_REVIEW->label(), 'Retracted');
    $retracted = collect($timeline)->firstWhere('to_label', 'Retracted');
    expect($retracted['divider'])->toBe(StaffCaseDetail::RETRACTED_DIVIDER)
        ->and(collect($timeline)->whereNotNull('divider'))->toHaveCount(1);
});
