<?php

use App\Enums\Role;
use App\Http\Middleware\ConfirmRecentPassword;
use App\Models\User;
use App\Models\UserInvitation;
use App\Notifications\AccountActivation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// ADMIN-1 Step 2, IT-ADMIN: create a user. No plaintext password is shown or emailed;
// the account waits for activation and the person gets a single-use activation link.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    confirmAdminPassword();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function newUserEmail(): string
{
    return 'admin1-'.Str::lower(Str::ulid()).'@example.test';
}

it('creates a pending staff user in the MOH with an activation link', function () {
    $admin = caseUser(Role::SystemAdmin);
    $email = newUserEmail();

    $response = $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => '  New Technocrat  ',
        'email' => Str::upper($email),
        'role' => 'technocrat',
        'organisation' => '',
    ]);

    $user = User::where('email', $email)->firstOrFail();
    $response->assertRedirect(route('admin.users.show', $user));

    expect($user->name)->toBe('New Technocrat')
        ->and($user->org_id)->toBe(mohOrg()->id)
        ->and($user->user_type)->toBe('staff')
        ->and($user->status)->toBe(User::STATUS_INVITED)
        ->and($user->password_change_required)->toBeFalse()
        ->and((int) $user->invited_by)->toBe($admin->id)
        ->and($user->getRoleNames()->all())->toBe(['technocrat'])
        ->and($user->password)->not->toBeEmpty();

    Notification::assertSentTo($user, AccountActivation::class, function (AccountActivation $n) use ($user) {
        // A signed activation link for this user's one open invitation, valid 48 hours.
        $invitation = UserInvitation::where('user_id', $user->id)->sole();
        parse_str((string) parse_url($n->url, PHP_URL_QUERY), $query);

        return str_contains($n->toMail($user)->actionUrl, '/activate/'.$invitation->id)
            && isset($query['signature'], $query['expires'], $query['token'])
            && $invitation->token_hash === UserInvitation::hashToken($query['token'])
            && $invitation->isOpen()
            && abs($invitation->expires_at->diffInHours(now()->addHours(48))) < 1;
    });
});

// Kyle, 2026-12-03: ICT (the ICT Super Admin, users.grant_admin) may create another ICT Super Admin.
it('lets the ICT Super Admin create another ICT Super Admin', function () {
    $email = newUserEmail();
    $admin = caseUser(Role::SystemAdmin);

    $options = pageProps($this->actingAs($admin)->get(route('admin.users.create'))->assertOk())['options'];
    expect(collect($options['roles'])->pluck('value'))->toContain('system_admin');

    $this->actingAs($admin)
        ->post(route('admin.users.store'), ['name' => 'New ICT Officer', 'email' => $email, 'role' => 'system_admin'])
        ->assertSessionDoesntHaveErrors();

    expect(User::where('email', $email)->firstOrFail()->getRoleNames()->all())->toBe(['system_admin']);
});

it('never lets an account without users.grant_admin give the ICT Super Admin role', function () {
    $email = newUserEmail();
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($cmo)
        ->post(route('admin.users.store'), ['name' => 'Would Be Admin', 'email' => $email, 'role' => 'system_admin'])
        ->assertSessionHasErrors('role');

    $options = pageProps($this->actingAs($cmo)->get(route('admin.users.create'))->assertOk())['options'];

    expect(User::where('email', $email)->exists())->toBeFalse()
        ->and(collect($options['roles'])->pluck('value'))->not->toContain('system_admin');
});

it('lets the CMO invite vendor users but not create staff', function () {
    $cmo = caseUser(Role::Cmo);
    $vendorEmail = newUserEmail();
    $staffEmail = newUserEmail();

    $options = pageProps($this->actingAs($cmo)->get(route('admin.users.create'))->assertOk())['options'];
    expect(collect($options['roles'])->pluck('value')->all())->toBe(['vendor_applicant']);

    $this->post(route('admin.users.store'), [
        'name' => 'Invited Vendor', 'email' => $vendorEmail, 'role' => 'vendor_applicant', 'organisation' => vendorOrg()->id,
    ])->assertRedirect(route('admin.users.create'));

    $this->post(route('admin.users.store'), ['name' => 'Not Allowed', 'email' => $staffEmail, 'role' => 'technocrat'])
        ->assertSessionHasErrors('role');

    $vendor = User::where('email', $vendorEmail)->sole();
    expect($vendor->status)->toBe(User::STATUS_INVITED)
        ->and($vendor->isVendor())->toBeTrue()
        ->and(User::where('email', $staffEmail)->exists())->toBeFalse();
    Notification::assertSentTo($vendor, AccountActivation::class);

    // The rest of the console does not exist for the CMO.
    $this->get(route('admin.users.index'))->assertNotFound();
    $this->get(route('admin.users.show', $vendor))->assertNotFound();
});

it('requires an organisation to invite a vendor user', function () {
    $email = newUserEmail();

    $this->actingAs(caseUser(Role::Cmo))
        ->post(route('admin.users.store'), ['name' => 'No Org', 'email' => $email, 'role' => 'vendor_applicant'])
        ->assertSessionHasErrors('organisation');

    expect(User::where('email', $email)->exists())->toBeFalse();
});

it('answers 404 on the create form to anyone who may create no account', function (Role $role) {
    $this->actingAs(caseUser($role))->get(route('admin.users.create'))->assertNotFound();
    $this->post(route('admin.users.store'), ['name' => 'X', 'email' => newUserEmail(), 'role' => 'technocrat'])->assertNotFound();
})->with([Role::Technocrat, Role::LegalOfficer, Role::PsOffice, Role::Auditor, Role::CmoRegistry]);

it('asks for the password again before creating a user', function () {
    $email = newUserEmail();
    $this->withSession([ConfirmRecentPassword::SESSION_KEY => now()->subMinutes(16)->getTimestamp()]);

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Unconfirmed', 'email' => $email, 'role' => 'cmo'])
        ->assertRedirect(route('password.confirm'));

    expect(User::where('email', $email)->exists())->toBeFalse();
});

it('creates a vendor user in a vendor organisation', function () {
    $org = vendorOrg();
    $email = newUserEmail();

    $this->actingAs(caseUser(Role::SystemAdmin))->post(route('admin.users.store'), [
        'name' => 'New Vendor', 'email' => $email, 'role' => 'vendor_applicant', 'organisation' => $org->id,
    ])->assertRedirect();

    $user = User::where('email', $email)->firstOrFail();
    expect($user->org_id)->toBe($org->id)
        ->and($user->user_type)->toBe('vendor')
        ->and($user->isVendor())->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['vendor_applicant']);
});

it('never shows or emails a password', function () {
    $email = newUserEmail();

    $response = $this->actingAs(caseUser(Role::SystemAdmin))->post(route('admin.users.store'), [
        'name' => 'No Password', 'email' => $email, 'role' => 'cmo',
    ]);

    $user = User::where('email', $email)->firstOrFail();
    $flash = collect(['success', 'info', 'error'])->map(fn ($k) => session($k))->filter()->implode(' ');
    $page = json_encode(pageProps($this->get($response->headers->get('Location'))->assertOk()));

    expect(Str::lower($flash))->not->toContain('password:')
        ->and($page)->not->toContain('"password"');

    Notification::assertSentTo($user, AccountActivation::class, function (AccountActivation $n) use ($user) {
        $text = implode(' ', [...$n->toMail($user)->introLines, ...$n->toMail($user)->outroLines]);

        return ! preg_match('/password\s*:/i', $text);
    });
});

it('tells the admin when mail goes to the log instead of an inbox', function () {
    config(['mail.default' => 'log']);

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Logged Mail', 'email' => newUserEmail(), 'role' => 'cmo'])
        ->assertSessionHas('info', fn ($m) => str_contains($m, 'written to the application log'));
});

it('says the email went out when mail is delivered', function () {
    config(['mail.default' => 'smtp']);

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Mailed', 'email' => newUserEmail(), 'role' => 'cmo'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'link to activate the account has been sent'));
});

it('keeps the account and reports it when the email cannot be sent', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('smtp down'));
    $email = newUserEmail();

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Mail Fails', 'email' => $email, 'role' => 'cmo'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'could not be sent') && ! str_contains($m, 'smtp down'));

    expect(User::where('email', $email)->exists())->toBeTrue();
});

it('validates the role and organisation pairing on the server', function (Closure $payload, string $errorKey) {
    $email = newUserEmail();

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Pairing', 'email' => $email, ...$payload()])
        ->assertSessionHasErrors($errorKey);

    expect(User::where('email', $email)->exists())->toBeFalse();
})->with([
    'vendor role without an organisation' => [fn () => ['role' => 'vendor_applicant'], 'organisation'],
    'vendor role with the MOH' => [fn () => ['role' => 'vendor_applicant', 'organisation' => mohOrg()->id], 'organisation'],
    'vendor role with an unknown organisation' => [fn () => ['role' => 'vendor_applicant', 'organisation' => '01ZZZZZZZZZZZZZZZZZZZZZZZZ'], 'organisation'],
    'vendor role with an inactive vendor organisation' => [fn () => ['role' => 'vendor_applicant', 'organisation' => tap(vendorOrg(), fn ($o) => $o->forceFill(['active' => false])->save())->id], 'organisation'],
    'staff role with a vendor organisation' => [fn () => ['role' => 'cmo', 'organisation' => vendorOrg()->id], 'organisation'],
    'staff role with the MOH sent explicitly' => [fn () => ['role' => 'cmo', 'organisation' => mohOrg()->id], 'organisation'],
    'unknown role' => [fn () => ['role' => 'superuser'], 'role'],
    'no role' => [fn () => [], 'role'],
]);

it('never creates a vendor user without a vendor organisation, whatever the payload', function (array $extra) {
    $email = newUserEmail();

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Sneaky', 'email' => $email, 'role' => 'vendor_applicant', ...$extra]);

    expect(User::where('email', $email)->exists())->toBeFalse();
})->with([
    'no organisation' => [[]],
    'org_id instead' => [['org_id' => 'ignored']],
    'user_type forced' => [['user_type' => 'vendor']],
]);

it('rejects a duplicate email, whatever its case', function () {
    $existing = caseUser(Role::Cmo);

    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => 'Dup', 'email' => Str::upper($existing->email), 'role' => 'cmo'])
        ->assertSessionHasErrors(['email' => 'A user with this email already exists.']);
});

it('requires a name and a valid email', function () {
    $this->actingAs(caseUser(Role::SystemAdmin))
        ->post(route('admin.users.store'), ['name' => '   ', 'email' => 'not-an-email', 'role' => 'cmo'])
        ->assertSessionHasErrors(['name', 'email']);
});

it('audits user.created with ids and fixed codes only', function () {
    $admin = caseUser(Role::SystemAdmin);
    $org = vendorOrg();
    $email = newUserEmail();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => 'Audited Person', 'email' => $email, 'role' => 'vendor_applicant', 'organisation' => $org->id,
    ]);
    $user = User::where('email', $email)->firstOrFail();

    $row = DB::table('audit_logs')->where('action', 'user.created')->where('subject_id', (string) $user->id)->first();

    expect($row)->not->toBeNull()
        ->and((int) $row->actor_user_id)->toBe($admin->id)
        ->and(json_decode($row->metadata, true))->toBe([
            'user_id' => $user->id,
            'role' => 'vendor_applicant',
            'organisation_id' => $org->id,
            'created_via' => 'admin',
        ])
        ->and($row->metadata)->not->toContain('Audited Person')
        ->and($row->metadata)->not->toContain($email);
});

it('sends the create form the roles with the vendor flag and only active vendor organisations', function () {
    $active = vendorOrg();
    $inactive = tap(vendorOrg(), fn ($o) => $o->forceFill(['active' => false])->save());

    $options = pageProps($this->actingAs(caseUser(Role::SystemAdmin))->get(route('admin.users.create'))->assertOk())['options'];
    $orgIds = collect($options['organisations'])->pluck('value');

    expect($orgIds)->toContain($active->id)
        ->and($orgIds)->not->toContain($inactive->id)
        ->and($orgIds)->not->toContain(mohOrg()->id)
        ->and(collect($options['roles'])->where('vendor', true)->pluck('value')->all())->toBe(['vendor_applicant']);
});

// Kyle, 2026-12-13: the New User rail reads the invite expiry from config and previews each role's access.
it('sends the invite expiry from config and each role\'s permission labels to New User', function () {
    config(['admin.activation.expire_hours' => 36]);

    $this->actingAs(caseUser(Role::SystemAdmin))->get(route('admin.users.create'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('onboarding.link_hours', 36)
            ->where('can_list', true)
            ->has('options.roles.0.access'));
});

// Kyle, 2026-12-14: New User says how each role signs in (app or emailed code).
it('tells New User which roles sign in with an authenticator app', function () {
    $props = pageProps($this->actingAs(caseUser(Role::SystemAdmin))->get(route('admin.users.create'))->assertOk());
    $roles = collect($props['options']['roles'])->keyBy('value');

    expect($roles['system_admin']['authenticator'])->toBeTrue()
        ->and($roles['cmo']['authenticator'])->toBeFalse();
});
