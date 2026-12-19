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

function historyNotification(User $to, ProcurementCase $case, string $at, string $title, string $event = 'test'): void
{
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => $to->getMorphClass(), 'notifiable_id' => $to->id,
        'case_id' => $case->id, 'data' => json_encode(['title' => $title, 'kind' => 'info', 'event' => $event]), 'created_at' => $at, 'updated_at' => $at,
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
    historyAudit(AuditAction::DocumentUploadReceived, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->colleague, '2026-12-01 12:15:00', ['from' => S::DRAFT->value, 'to' => S::SUBMITTED->value]);
    historyNotification($this->vendor, $this->case, '2026-12-03 10:00:00', 'New Query on X');
    historyTransition($this->case, S::NON_OBJECTION_GRANTED, S::LETTER_ISSUED, $this->cmo, '2026-12-04 10:00:00');
    // The Ministry's own step: not shown.
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->cmo, '2026-12-02 09:00:00', ['from' => S::CMO_INTAKE->value, 'to' => S::IN_REVIEW->value]);

    $rows = historyRows($this->vendor);

    expect(array_column($rows, 'label'))->toBe(['Application Completed', 'New Query on X', 'Application Submitted', 'Document Uploaded'])
        ->and(array_column($rows, 'kind'))->toBe(['completed', 'notification', 'action', 'action'])
        ->and(array_column($rows, 'actor'))->toBe([null, null, 'Colin Colleague', 'Vera Vendor'])
        ->and($rows[0]['detail'])->toBe('Non-Objection Granted')
        ->and($rows[3]['time_label'])->toBe('8:00 am')
        ->and(array_unique(array_column($rows, 'number')))->toBe([$this->case->reference_no])
        ->and(json_encode($rows))->not->toContain('Hidden Cmo');
});

it('filters with show and counts each kind', function () {
    historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyNotification($this->vendor, $this->case, '2026-12-03 10:00:00', 'New Query on X');

    expect(array_column(historyRows($this->vendor, ['show' => 'notification']), 'label'))->toBe(['New Query on X'])
        ->and(array_column(historyRows($this->vendor, ['show' => 'action']), 'label'))->toBe(['Application Form Printed'])
        ->and(historyRows($this->vendor, ['show' => 'completed']))->toBe([]);

    $chips = pageProps($this->actingAs($this->vendor)->get(route('history.index')))['chips'];
    expect(array_column($chips, 'count', 'key'))->toBe(['all' => 2, 'action' => 1, 'notification' => 1, 'completed' => 0]);

    $this->actingAs($this->vendor)->get(route('history.index', ['show' => 'nonsense']))->assertRedirect(route('history.index'));
});

// Kyle, 2026-12-16: no collapsed rows, and no draft bookkeeping.
it('shows every event on its own row, and never a draft being started, saved or changed', function () {
    foreach ([AuditAction::CaseCreated, AuditAction::CaseDraftSaved, AuditAction::DraftTypeChanged] as $action) {
        historyAudit($action, $this->case, $this->vendor, '2026-12-01 12:00:00');
    }
    foreach (['12:00:00', '12:00:20', '12:00:40'] as $time) {
        historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, "2026-12-01 {$time}");
    }

    $props = pageProps($this->actingAs($this->vendor)->get(route('history.index'))->assertOk());

    expect(array_column($props['history']['days'][0]['entries'], 'label'))->toBe(array_fill(0, 3, 'Application Form Printed'))
        ->and($props['history']['total'])->toBe(3)
        ->and($props['chips'][0]['count'])->toBe(3)
        ->and($props['applications'][0]['count'])->toBe(3);
});

it('filters by date in Port of Spain days, in the list, the counts and the links', function () {
    // 03:30 UTC on the 3rd is 11:30 pm on the 2nd.
    foreach (['2026-12-01 12:00:00', '2026-12-03 03:30:00', '2026-12-03 12:00:00'] as $at) {
        historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, $at);
    }
    $days = fn (array $query) => array_column(pageProps($this->actingAs($this->vendor)->get(route('history.index', $query))->assertOk())['history']['days'], 'key');

    expect($days(['from' => '2026-12-02']))->toBe(['2026-12-03', '2026-12-02'])
        ->and($days(['to' => '2026-12-02']))->toBe(['2026-12-02', '2026-12-01'])
        ->and($days(['from' => '2026-12-02', 'to' => '2026-12-02']))->toBe(['2026-12-02']);

    $props = pageProps($this->get(route('history.index', ['from' => '2026-12-02', 'to' => '2026-12-02'])));
    expect($props['filters'])->toMatchArray(['from' => '2026-12-02', 'to' => '2026-12-02'])
        ->and($props['chips'][0]['count'])->toBe(1)
        ->and($props['allApplications']['count'])->toBe(1)
        ->and($props['chips'][1]['href'])->toContain('from=2026-12-02')->toContain('to=2026-12-02');
});

it('reports a bad date', function (array $query) {
    $this->actingAs($this->vendor)->get(route('history.index', $query))->assertRedirect(route('history.index'))->assertSessionHasErrors();
})->with([
    'not a date' => [['from' => '02/12/2026']],
    'end before start' => [['from' => '2026-12-03', 'to' => '2026-12-01']],
]);

it('filters by activity: submitted, queries, replies, documents, drafts, withdrawn and printed', function (string $topic, array $labels) {
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->vendor, '2026-12-01 12:00:00', ['from' => S::DRAFT->value, 'to' => S::SUBMITTED->value]);
    historyAudit(AuditAction::CaseTransitioned, $this->case, $this->vendor, '2026-12-01 12:01:00', ['from' => S::IN_REVIEW->value, 'to' => S::RETRACTED->value]);
    historyAudit(AuditAction::QueryMessagePosted, $this->case, $this->vendor, '2026-12-01 12:02:00');
    historyAudit(AuditAction::DocumentUploadReceived, $this->case, $this->vendor, '2026-12-01 12:03:00');
    historyAudit(AuditAction::DraftDeleted, $this->case, $this->vendor, '2026-12-01 12:04:00');
    historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, '2026-12-01 12:05:00');
    historyNotification($this->vendor, $this->case, '2026-12-01 12:06:00', 'New Query on X', 'vendor_query_received');
    historyNotification($this->vendor, $this->case, '2026-12-01 12:07:00', 'Response Sent on X', 'vendor_response_sent');

    expect(array_column(historyRows($this->vendor, ['show' => $topic]), 'label'))->toBe($labels);

    $topics = pageProps($this->actingAs($this->vendor)->get(route('history.index')))['topics'];
    expect(array_column($topics, 'count', 'key')[$topic])->toBe(1);
})->with([
    ['submitted', ['Application Submitted']],
    ['queries', ['New Query on X']],
    ['replies', ['Replied To A Query']],
    ['documents', ['Document Uploaded']],
    ['drafts', ['Draft Deleted']],
    ['withdrawn', ['Application Retracted']],
    ['printed', ['Application Form Printed']],
]);

it('numbers the organisation\'s drafts by year in the order they were created', function () {
    $drafts = collect(range(1, 3))->map(function (int $i) {
        $draft = ProcurementCase::withoutGlobalScopes()->findOrFail(makeCase(['org_id' => $this->org->id, 'created_by' => $this->vendor->id, 'status' => S::DRAFT, 'reference_no' => null])->id);
        // 03:30 UTC on 1 January 2027 is still 2026 in Port of Spain.
        historyAudit(AuditAction::CaseCreated, $draft, $this->vendor, ['2026-12-01 12:00:00', '2027-01-01 03:30:00', '2027-01-01 12:00:00'][$i - 1]);
        historyAudit(AuditAction::DocumentUploadReceived, $draft, $this->vendor, ['2026-12-01 12:00:00', '2027-01-01 03:30:00', '2027-01-01 12:00:00'][$i - 1]);

        return $draft;
    });

    $rows = historyRows($this->vendor);
    expect(array_column($rows, 'number'))->toBe(['DRF-2027-001', 'DRF-2026-002', 'DRF-2026-001'])
        ->and($rows[0]['url_label'])->toBe('Open Draft');
    expect(array_column(historyRows($this->vendor, ['q' => 'drf-2026-002']), 'number'))->toBe(['DRF-2026-002']);
    expect(array_column(historyRows($this->vendor, ['app' => $drafts[0]->id]), 'number'))->toBe(['DRF-2026-001']);
});

it('narrows to one application and lists the applications on the right', function () {
    $second = historyCase($this->org->id, $this->vendor);
    historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyAudit(AuditAction::CasePrinted, $second, $this->vendor, '2026-12-02 12:00:00');

    $props = pageProps($this->actingAs($this->vendor)->get(route('history.index', ['app' => $second->id]))->assertOk());
    expect($props['history']['total'])->toBe(1)
        ->and(array_column($props['applications'], 'number'))->toBe([$second->reference_no, $this->case->reference_no])
        ->and(array_column($props['applications'], 'active'))->toBe([true, false])
        ->and($props['allApplications']['count'])->toBe(2);

    // Another organisation's application, or none at all, is not found.
    $otherOrg = vendorOrg();
    $theirs = historyCase($otherOrg->id, vendorUser($otherOrg));
    $this->actingAs($this->vendor)->get(route('history.index', ['app' => $theirs->id]))->assertNotFound();
    $this->actingAs($this->vendor)->get(route('history.index', ['app' => (string) Str::ulid()]))->assertNotFound();
});

it('lists named applications before unnamed drafts', function () {
    $draft = ProcurementCase::withoutGlobalScopes()->findOrFail(makeCase(['org_id' => $this->org->id, 'created_by' => $this->vendor->id, 'status' => S::DRAFT, 'reference_no' => null])->id);
    historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyAudit(AuditAction::CaseCreated, $draft, $this->vendor, '2026-12-02 12:00:00');
    historyAudit(AuditAction::DocumentUploadReceived, $draft, $this->vendor, '2026-12-02 12:00:00');

    $apps = pageProps($this->actingAs($this->vendor)->get(route('history.index'))->assertOk())['applications'];
    expect(array_column($apps, 'named'))->toBe([true, false])
        ->and(array_column($apps, 'number'))->toBe([$this->case->reference_no, 'DRF-2026-001'])
        ->and($apps[0]['status_tone'])->toBe(S::IN_REVIEW->vendorTone());
});

it('lights the tab an event type belongs to', function (string $show, string $tab) {
    $props = pageProps($this->actingAs($this->vendor)->get(route('history.index', ['show' => $show]))->assertOk());
    expect(collect($props['chips'])->firstWhere('active', true)['key'])->toBe($tab);
})->with([['all', 'all'], ['documents', 'action'], ['queries', 'notification'], ['completed', 'completed']]);

it('searches every word, with wildcards taken literally', function () {
    historyAudit(AuditAction::CasePrinted, $this->case, $this->vendor, '2026-12-01 12:00:00');
    historyAudit(AuditAction::CasePrinted, $this->case, $this->colleague, '2026-12-01 13:00:00');

    expect(array_column(historyRows($this->vendor, ['q' => 'printed colin']), 'actor'))->toBe(['Colin Colleague'])
        ->and(historyRows($this->vendor, ['q' => $this->case->reference_no]))->toHaveCount(2)
        ->and(historyRows($this->vendor, ['q' => '%']))->toBe([]);
});

it('labels the vendor\'s retract, re-submit and withdraw from the status pair', function () {
    foreach ([[S::IN_REVIEW, S::RETRACTED], [S::RETRACTED, S::SUBMITTED], [S::LETTER_ISSUED, S::WITHDRAWN]] as $i => [$from, $to]) {
        historyAudit(AuditAction::CaseTransitioned, $this->case, $this->vendor, "2026-12-01 12:0{$i}:00", ['from' => $from->value, 'to' => $to->value]);
    }

    expect(array_column(historyRows($this->vendor), 'label'))->toBe(['Application Withdrawn', 'Application Re-submitted', 'Application Retracted']);
});

it('never shows another organisation\'s rows or a colleague\'s notifications', function () {
    $otherOrg = vendorOrg();
    $other = vendorUser($otherOrg);
    $theirs = historyCase($otherOrg->id, $other);
    historyAudit(AuditAction::CasePrinted, $theirs, $other, '2026-12-01 12:00:00');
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
