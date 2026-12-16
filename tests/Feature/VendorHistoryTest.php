<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus as S;
use App\Enums\Role;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-16: the vendor's History page (sidebar): their organisation's actions, the user's
// own notifications and the applications completed. DatabaseTransactions only; helpers in tests/Support/CaseHelpers.php.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);

    $this->org = vendorOrg();
    $this->vendor = vendorUser($this->org, ['name' => 'Vera Vendor']);
    $this->colleague = vendorUser($this->org, ['name' => 'Colin Colleague']);
    $this->cmo = caseUser(Role::Cmo, ['name' => 'Hidden Cmo '.Str::upper(Str::random(5))]);
    $this->case = historyCase($this->org->id, $this->vendor);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function historyCase(string $orgId, User $by): ProcurementCase
{
    return ProcurementCase::withoutGlobalScopes()->findOrFail(makeCase([
        'org_id' => $orgId,
        'created_by' => $by->id,
        'status' => S::IN_REVIEW,
        'reference_no' => 'NR-VH-'.Str::upper(Str::random(8)),
        'submitted_at' => now()->subDays(2),
    ])->id);
}

function historyAudit(AuditAction $action, ProcurementCase $case, User $by, string $at, array $metadata = []): void
{
    test()->travelTo($at);
    Audit::record($action, ['type' => 'case', 'id' => $case->id], $case->id, $metadata, $by);
    test()->travelBack();
}

function historyNotification(User $to, ProcurementCase $case, string $at, string $title): void
{
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => $to->getMorphClass(), 'notifiable_id' => $to->id,
        'case_id' => $case->id, 'data' => json_encode(['title' => $title, 'kind' => 'info']), 'created_at' => $at, 'updated_at' => $at,
    ]);
}

function historyTransition(ProcurementCase $case, S $from, S $to, User $by, string $at): void
{
    DB::table('case_transitions')->insert([
        'case_id' => $case->id, 'from_status' => $from->value, 'to_status' => $to->value, 'actor_id' => $by->id, 'created_at' => $at,
    ]);
}

/** The page's rows, without their days. */
function historyRows(User $as, array $query = []): array
{
    $props = pageProps(test()->actingAs($as)->get(route('history.index', $query))->assertOk());

    return array_merge([], ...array_column($props['history']['days'], 'entries'));
}

it('lists actions, notifications and completed applications together, newest first', function () {
    historyAudit(AuditAction::CaseCreated, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->colleague, '2026-12-01 12:15:00', ['from' => S::DRAFT->value, 'to' => S::SUBMITTED->value]);
    historyNotification($this->vendor, $this->case, '2026-12-03 10:00:00', 'New Query on X');
    historyTransition($this->case, S::NON_OBJECTION_GRANTED, S::LETTER_ISSUED, $this->cmo, '2026-12-04 10:00:00');
    // The Ministry's own step: not shown.
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->cmo, '2026-12-02 09:00:00', ['from' => S::CMO_INTAKE->value, 'to' => S::IN_REVIEW->value]);

    $rows = historyRows($this->vendor);

    expect(array_column($rows, 'label'))->toBe(['Application Completed', 'New Query on X', 'Request Submitted', 'Draft Created'])
        ->and(array_column($rows, 'kind'))->toBe(['completed', 'notification', 'action', 'action'])
        ->and(array_column($rows, 'actor'))->toBe([null, null, 'Colin Colleague', 'Vera Vendor'])
        ->and($rows[0]['detail'])->toBe('Non-Objection Granted')
        ->and($rows[3]['time_label'])->toBe('8:00 am')
        ->and(array_unique(array_column($rows, 'reference')))->toBe([$this->case->reference_no])
        ->and(json_encode($rows))->not->toContain('Hidden Cmo');
});

it('filters with show and counts each kind', function () {
    historyAudit(AuditAction::CaseCreated, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyNotification($this->vendor, $this->case, '2026-12-03 10:00:00', 'New Query on X');

    expect(array_column(historyRows($this->vendor, ['show' => 'notification']), 'label'))->toBe(['New Query on X'])
        ->and(array_column(historyRows($this->vendor, ['show' => 'action']), 'label'))->toBe(['Draft Created'])
        ->and(historyRows($this->vendor, ['show' => 'completed']))->toBe([]);

    $chips = pageProps($this->actingAs($this->vendor)->get(route('history.index')))['chips'];
    expect(array_column($chips, 'count', 'key'))->toBe(['all' => 2, 'action' => 1, 'notification' => 1, 'completed' => 0]);

    $this->actingAs($this->vendor)->get(route('history.index', ['show' => 'nonsense']))->assertRedirect(route('history.index'));
});

it('shows one person\'s draft saves on a request once a day, the last one', function () {
    foreach (['2026-12-01 12:00:00', '2026-12-01 12:05:00', '2026-12-02 03:30:00', '2026-12-02 13:00:00'] as $at) {
        historyAudit(AuditAction::CaseDraftSaved, $this->case, $this->vendor, $at);
    }
    historyAudit(AuditAction::CaseDraftSaved, $this->case, $this->colleague, '2026-12-01 12:06:00');

    // 03:30 UTC on 2 December is still 1 December in Port of Spain.
    expect(array_map(fn (array $r) => $r['actor'].' '.$r['time_label'], historyRows($this->vendor)))
        ->toBe(['Vera Vendor 9:00 am', 'Vera Vendor 11:30 pm', 'Colin Colleague 8:06 am']);
});

it('labels the vendor\'s retract, re-submit and withdraw from the status pair', function () {
    foreach ([[S::IN_REVIEW, S::RETRACTED], [S::RETRACTED, S::SUBMITTED], [S::LETTER_ISSUED, S::WITHDRAWN]] as $i => [$from, $to]) {
        historyAudit(AuditAction::CaseTransitioned, $this->case, $this->vendor, "2026-12-01 12:0{$i}:00", ['from' => $from->value, 'to' => $to->value]);
    }

    expect(array_column(historyRows($this->vendor), 'label'))->toBe(['Request Withdrawn', 'Request Re-submitted', 'Request Retracted']);
});

it('never shows another organisation\'s rows or a colleague\'s notifications', function () {
    $otherOrg = vendorOrg();
    $other = vendorUser($otherOrg);
    $theirs = historyCase($otherOrg->id, $other);
    historyAudit(AuditAction::CaseCreated, $theirs, $other, '2026-12-01 12:00:00');
    historyNotification($other, $theirs, '2026-12-01 12:00:00', 'Theirs');
    historyTransition($theirs, S::NON_OBJECTION_GRANTED, S::LETTER_ISSUED, $this->cmo, '2026-12-01 12:00:00');
    historyNotification($this->colleague, $this->case, '2026-12-01 12:00:00', 'For Colin');

    expect(historyRows($this->vendor))->toBe([])
        ->and(historyRows($other))->toHaveCount(3);
});

it('pages the list', function () {
    foreach (range(1, 27) as $i) {
        historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, sprintf('2026-12-01 12:%02d:00', $i));
    }

    expect(historyRows($this->vendor))->toHaveCount(25)
        ->and(historyRows($this->vendor, ['page' => 2]))->toHaveCount(2);
});

it('is in the vendor\'s sidebar only, and refuses staff', function () {
    expect(pageProps($this->actingAs($this->vendor)->get(route('history.index'))->assertOk())['nav'])
        ->toMatchArray(['history' => true, 'section' => 'history']);

    expect(pageProps($this->actingAs($this->cmo)->get(route('dashboard'))->assertOk())['nav']['history'])->toBeFalse();
    $this->actingAs($this->cmo)->get(route('history.index'))->assertForbidden();
});
