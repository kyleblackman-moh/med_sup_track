<?php

use App\Enums\Role;
use App\Support\SystemHealth;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Kyle, 2026-12-17: the redesigned sign-in page. Its pills say only what is known.

beforeEach(fn () => SystemHealth::forget());
afterEach(fn () => SystemHealth::forget());

it('says services are operational when the checks pass', function () {
    config(['documents.scanner' => 'fake']);

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')->where('operational', true)->has('brand.photo'));
});

it('does not claim services are operational when the upload scanner is down, nor says what is wrong', function () {
    config(['documents.scanner' => 'clamd', 'documents.clamd.host' => '127.0.0.1', 'documents.clamd.port' => 1]);

    $this->get(route('login'))->assertOk()->assertDontSee('clam', false)->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')->where('operational', false));
});

it('has one login form for everyone, with no account type switcher', function () {
    // Kyle, 2026-12-19.
    expect(file_get_contents(resource_path('js/pages/auth/login.tsx')))
        ->toContain('label="Login"')->not->toContain('radio')->not->toContain('Ministry Staff')->not->toContain('Authorised Vendor');
});

it('shows the connection pill only over https and claims no TLS version', function () {
    $shell = file_get_contents(resource_path('js/layouts/auth/sign-in-shell.tsx'));

    expect($shell)->toContain("window.location.protocol === 'https:'")->not->toContain('TLS');
});

it('gives the other account pages the same status, and signed-in pages none', function () {
    config(['documents.scanner' => 'fake']);

    $this->get(route('password.request'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/forgot-password')->where('operational', true)->has('brand.photo'));

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(caseUser(Role::Cmo))->get(route('profile.edit'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('operational', null));
});
