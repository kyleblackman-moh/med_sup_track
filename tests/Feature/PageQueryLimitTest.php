<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus as S;
use App\Enums\DocumentPurpose;
use App\Enums\Role;
use App\Models\CaseQuery;
use App\Models\CaseRequisition;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Speed stage 3 (Kyle, 2026-12-16): the busiest pages ask the database a small,
// steady number of times. Each page is opened with a little data and again with
// much more: the count may not grow, and it stays under the page's limit. If a
// page fails here, load the rows' data together (with(), one query for the
// list) before raising its limit. DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed([RolesAndPermissionsSeeder::class, ProcurementTypeSeeder::class, QueryRouteSeeder::class]);
    Storage::fake((string) config('documents.disk', 'documents'));
    $this->people = qvActors();
    $this->case = limitCase($this->people);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** One submitted application, in review, as the lists and To Do show it. */
function limitCase(array $people, S $status = S::IN_REVIEW): ProcurementCase
{
    $case = qvCase($people, $status);
    (new CaseRequisition)->forceFill(['case_id' => $case->id, 'item_description' => 'Limit item '.Str::random(5)])->save();
    caseHistory($case, $status);

    return $case;
}

/** One open query on $case, from the Technocrat to the vendor, with an answer and a file. */
function limitQuery(array $people, ProcurementCase $case): void
{
    $query = new CaseQuery;
    $query->forceFill([
        'case_id' => $case->id, 'type' => 'TECHNICAL', 'subject' => 'Limit query', 'status' => 'OPEN', 'via_cmo' => false,
        'raised_by_user_id' => $people['tech']->id, 'raised_by_role' => Role::Technocrat->value, 'raised_to_role' => Role::VendorApplicant->value,
    ])->save();
    foreach ([['tech', Role::Technocrat, Role::VendorApplicant], ['vendor', Role::VendorApplicant, Role::Technocrat], ['tech', Role::Technocrat, Role::VendorApplicant]] as [$who, $from, $to]) {
        $message = new QueryMessage;
        $message->forceFill([
            'query_id' => $query->id, 'author_id' => $people[$who]->id, 'author_role' => $from->value, 'recipient_role' => $to->value,
            'body' => 'Limit message', 'visibility' => 'external', 'requires_forward' => false,
        ])->save();
        makeDocument($case, DocumentPurpose::query_attachment->value, ['query_message_id' => $message->id, 'uploaded_by' => $people[$who]->id]);
    }
}

/** Much more of everything: other applications, and more on the one the case pages open. */
function limitMore(array $people, ProcurementCase $case, int $times): void
{
    foreach (range(1, $times) as $i) {
        $other = limitCase($people, [S::IN_REVIEW, S::CMO_INTAKE, S::RETURNED_TO_CMO, S::LETTER_ISSUED][$i % 4]);
        limitQuery($people, $other);
        limitQuery($people, $case);
        makeDocument($case, DocumentPurpose::other_supporting->value, ['version' => $i]);
        foreach ([$case, $other] as $on) {
            Audit::record(AuditAction::DocumentUploadReceived, ['type' => 'case', 'id' => $on->id], $on->id, [], $people['vendor']);
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => $people['vendor']->getMorphClass(), 'notifiable_id' => $people['vendor']->id,
                'case_id' => $on->id, 'data' => json_encode(['title' => 'Limit', 'kind' => 'info', 'event' => 'test']), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}

function limitCount(User $user, string $url): int
{
    test()->actingAs($user)->get($url)->assertOk(); // what is remembered between pages
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->actingAs($user)->get($url)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('keeps the number of database queries small and steady', function (string $who, string $route, bool $ofCase, int $limit) {
    $user = $this->people[$who];
    $url = route($route, $ofCase ? [$this->case] : []);
    limitMore($this->people, $this->case, 4);
    $few = limitCount($user, $url);
    limitMore($this->people, $this->case, 16);
    $many = limitCount($user, $url);

    expect($many)->toBeLessThanOrEqual($few, "{$route} asks more as the data grows")
        ->and($many)->toBeLessThanOrEqual($limit);
})->with([
    'To Do, CMO' => ['cmo', 'dashboard', false, 20],
    'To Do, Technocrat' => ['tech', 'dashboard', false, 25],
    'Queries, CMO' => ['cmo', 'queries.index', false, 20],
    'Queries, vendor' => ['vendor', 'queries.index', false, 30],
    'Application Requests' => ['cmo', 'cases.index', false, 25],
    'Analytics' => ['cmo', 'analytics', false, 20],
    'Case page, CMO' => ['cmo', 'cases.show', true, 80],
    'Case page, Technocrat' => ['tech', 'cases.show', true, 55],
    'Requests' => ['vendor', 'requests.index', false, 25],
    'Request page' => ['vendor', 'requests.show', true, 40],
    'History' => ['vendor', 'history.index', false, 25],
]);
