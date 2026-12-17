<?php

use App\Support\SystemHealth;
use Inertia\Testing\AssertableInertia as Assert;

// Kyle, 2026-12-17: the redesigned sign-in page. Its pills say only what is known.

beforeEach(fn () => SystemHealth::forget());
afterEach(fn () => SystemHealth::forget());

it('says services are operational when the checks pass', function () {
    config(['documents.scanner' => 'fake']);

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')->where('operational', true)->has('photo'));
});

it('does not claim services are operational when the upload scanner is down, nor says what is wrong', function () {
    config(['documents.scanner' => 'clamd', 'documents.clamd.host' => '127.0.0.1', 'documents.clamd.port' => 1]);

    $this->get(route('login'))->assertOk()->assertDontSee('clam', false)->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')->where('operational', false));
});

it('shows the connection pill only over https and claims no TLS version', function () {
    $shell = file_get_contents(resource_path('js/layouts/auth/sign-in-shell.tsx'));

    expect($shell)->toContain("window.location.protocol === 'https:'")->not->toContain('TLS');
});
