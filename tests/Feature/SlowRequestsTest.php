<?php

use App\Enums\Role;
use App\Support\SystemHealth;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Speed stage 3: app.slow (App\Support\SlowRequests). DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->auditStart = (int) DB::table('audit_logs')->max('id');
    $this->name = 'test.slow.'.Str::lower(Str::random(8));
    Route::middleware('web')->get('/'.$this->name, function () {
        DB::select('select 1 as typed_secret');
        usleep(30_000);

        return 'ok';
    })->name($this->name);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function slowRows(int $after): array
{
    return DB::table('audit_logs')->where('id', '>', $after)->where('action', 'app.slow')->orderBy('id')->get()->all();
}

it('records a slow page with its route name and times only, once per route in the window', function () {
    config(['admin.slow.page_ms' => 20]);
    $user = caseUser(Role::Cmo);

    $this->actingAs($user)->get('/'.$this->name.'?q=typed')->assertOk();
    $this->get('/'.$this->name)->assertOk();

    $rows = slowRows($this->auditStart);
    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->actor_user_id)->toBe($user->id);
    $metadata = json_decode($rows[0]->metadata, true);
    expect(array_keys($metadata))->toBe(['route', 'method', 'ms', 'database_ms', 'queries', 'slowest_query_ms'])
        ->and($metadata['route'])->toBe($this->name)
        ->and($metadata['method'])->toBe('GET')
        ->and($metadata['ms'])->toBeGreaterThanOrEqual(30)
        ->and($metadata['queries'])->toBeGreaterThanOrEqual(1)
        ->and($rows[0]->metadata)->not->toContain('typed');
});

it('records nothing for a quick page, or with both limits off', function (int $limit) {
    config(['admin.slow.page_ms' => $limit, 'admin.slow.query_ms' => $limit]);

    $this->actingAs(caseUser(Role::Cmo))->get('/'.$this->name)->assertOk();

    expect(slowRows($this->auditStart))->toBe([]);
})->with(['quick' => 60_000, 'off' => 0]);

it('records a page with one slow database query, even when the page itself is under its limit', function () {
    config(['admin.slow.page_ms' => 60_000, 'admin.slow.query_ms' => 0.0001]);

    $this->actingAs(caseUser(Role::Cmo))->get('/'.$this->name)->assertOk();

    expect(slowRows($this->auditStart))->toHaveCount(1);
});

it('counts slow pages on IT Health and keeps them out of the audit log until chosen', function () {
    config(['documents.scanner' => 'eicar_dev', 'admin.slow.page_ms' => 20]);
    $before = SystemHealth::compute()['operations']['slow_pages'];
    $this->actingAs(caseUser(Role::Cmo))->get('/'.$this->name)->assertOk();
    config(['admin.slow.page_ms' => 0]);

    expect(SystemHealth::compute()['operations']['slow_pages'])->toBe($before + 1);

    $admin = caseUser(Role::SystemAdmin);
    $actions = fn (array $filter) => collect(pageProps($this->actingAs($admin)->get(route('admin.audit.index', $filter))->assertOk())['rows'])->pluck('action');
    expect($actions([]))->not->toContain('app.slow')
        ->and($actions(['action' => 'app.slow']))->toContain('app.slow');
});
