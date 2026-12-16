<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus as S;
use App\Enums\Role;
use App\Http\Resources\Requests\VendorHistory;
use App\Models\ProcurementCase;
use App\Support\Audit;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-16: the vendor's History tab, a view on the audit log limited to the
// vendor's own organisation. DatabaseTransactions only; helpers in tests/Support/CaseHelpers.php.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);

    $this->org = vendorOrg();
    $this->vendor = vendorUser($this->org, ['name' => 'Vera Vendor']);
    $this->colleague = vendorUser($this->org, ['name' => 'Colin Colleague']);
    $this->cmo = caseUser(Role::Cmo, ['name' => 'Hidden Cmo '.Str::upper(Str::random(5))]);

    $this->case = ProcurementCase::withoutGlobalScopes()->findOrFail(makeCase([
        'org_id' => $this->org->id,
        'created_by' => $this->vendor->id,
        'status' => S::IN_REVIEW,
        'reference_no' => 'NR-VH-'.Str::upper(Str::random(8)),
        'submitted_at' => now()->subDays(2),
    ])->id);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('lists what the vendor\'s own organisation did, newest first, without the Ministry\'s actions', function () {
    $this->travelTo('2026-12-01 12:00:00');
    Audit::record(AuditAction::CaseCreated, ['type' => 'case', 'id' => $this->case->id], $this->case->id, ['procurement_type' => 'X'], $this->vendor);
    $this->travelTo('2026-12-01 12:05:00');
    Audit::record(AuditAction::CaseDraftSaved, ['type' => 'case', 'id' => $this->case->id], $this->case->id, ['sections' => []], $this->vendor);
    $this->travelTo('2026-12-01 12:10:00');
    Audit::record(AuditAction::CaseDraftSaved, ['type' => 'case', 'id' => $this->case->id], $this->case->id, ['sections' => []], $this->vendor);
    $this->travelTo('2026-12-01 12:15:00');
    Audit::record(AuditAction::CaseTransitioned, ['type' => 'case', 'id' => $this->case->id], $this->case->id,
        ['from' => S::DRAFT->value, 'to' => S::SUBMITTED->value, 'has_reason' => false, 'reason_length' => 0, 'rule' => 'T1'], $this->colleague);
    // The Ministry's own steps: not shown.
    $this->travelTo('2026-12-02 09:00:00');
    Audit::record(AuditAction::CaseTransitioned, ['type' => 'case', 'id' => $this->case->id], $this->case->id,
        ['from' => S::CMO_INTAKE->value, 'to' => S::IN_REVIEW->value, 'has_reason' => false, 'reason_length' => 0, 'rule' => 'T3'], $this->cmo);
    Audit::record(AuditAction::CaseHardcopyReceived, ['type' => 'case', 'id' => $this->case->id], $this->case->id, [], $this->cmo);
    // A query reply by the vendor.
    $this->travelTo('2026-12-03 10:00:00');
    Audit::record(AuditAction::QueryMessagePosted, ['type' => 'query', 'id' => 'q1'], $this->case->id, ['side' => 'vendor', 'body_length' => 42], $this->vendor);
    $this->travelBack();

    $history = VendorHistory::for($this->case, $this->vendor);

    expect(array_column($history, 'label'))->toBe(['Replied To A Query', 'Request Submitted', 'Draft Saved', 'Draft Created'])
        ->and(array_column($history, 'actor'))->toBe(['Vera Vendor', 'Colin Colleague', 'Vera Vendor', 'Vera Vendor'])
        // Two saves in a row by one person: one row, with the count and the later time.
        ->and($history[2]['count'])->toBe(2)
        ->and($history[2]['at_label'])->toBe('1 Dec 2026, 8:10 am')
        ->and(json_encode($history))->not->toContain('Hidden Cmo')
        ->not->toContain('body_length')
        ->and(array_keys($history[0]))->toBe(['id', 'label', 'detail', 'actor', 'count', 'at', 'at_label']);
});

it('labels the vendor\'s retract, re-submit and withdraw from the status pair', function () {
    foreach ([[S::IN_REVIEW, S::RETRACTED], [S::RETRACTED, S::SUBMITTED], [S::LETTER_ISSUED, S::WITHDRAWN]] as $i => [$from, $to]) {
        $this->travelTo(now()->addMinutes($i + 1));
        Audit::record(AuditAction::CaseTransitioned, ['type' => 'case', 'id' => $this->case->id], $this->case->id,
            ['from' => $from->value, 'to' => $to->value, 'has_reason' => true, 'reason_length' => 12, 'rule' => 'X'], $this->vendor);
    }
    $this->travelBack();

    expect(array_column(VendorHistory::for($this->case, $this->vendor), 'label'))
        ->toBe(['Request Withdrawn', 'Request Re-submitted', 'Request Retracted']);
});

it('gives nothing to staff or to another organisation\'s vendor', function () {
    Audit::record(AuditAction::CaseCreated, ['type' => 'case', 'id' => $this->case->id], $this->case->id, [], $this->vendor);

    expect(VendorHistory::for($this->case, $this->cmo))->toBe([])
        ->and(VendorHistory::for($this->case, vendorUser(vendorOrg())))->toBe([])
        ->and(VendorHistory::for($this->case, $this->vendor))->toHaveCount(1);
});

it('sends the History tab\'s rows on the request page', function () {
    Audit::record(AuditAction::CaseCreated, ['type' => 'case', 'id' => $this->case->id], $this->case->id, [], $this->vendor);

    $this->actingAs($this->vendor)->get(route('requests.show', $this->case->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('requests/show')
            ->has('history', 1)
            ->where('history.0.label', 'Draft Created')
            ->where('history.0.actor', 'Vera Vendor'));
});
