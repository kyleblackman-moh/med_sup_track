<?php

use App\Support\RouteName;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

// Speed stage 2: php artisan route:cache (part of optimize) stops when two
// routes share a name. Reads the route list only: no database.

uses(TestCase::class);

it('gives every named route its own name', function () {
    $repeated = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => filled($route->getName()))
        ->groupBy(fn ($route) => $route->getName())
        ->filter(fn ($routes) => $routes->count() > 1)
        ->map(fn ($routes) => $routes->map(fn ($route) => $route->uri())->all())
        ->all();

    expect($repeated)->toBe([]);
});

it('keeps both confirm password pages, each under its own name', function () {
    expect(route('password.confirm', absolute: false))->toBe('/user/confirm-password')
        ->and(route('password.confirm-page', absolute: false))->toBe('/confirm-password');
});

it('writes an unnamed route as unnamed, with routes cached or not', function () {
    $route = fn (?string $name) => (new RoutingRoute('GET', '/x', fn () => null))->name((string) $name);

    expect(RouteName::of(null))->toBe('unnamed')
        ->and(RouteName::of(new RoutingRoute('GET', '/x', fn () => null)))->toBe('unnamed')
        ->and(RouteName::of($route('generated::aBi5wfI3gf13tZAM')))->toBe('unnamed')
        ->and(RouteName::of($route('cases.show')))->toBe('cases.show');
});

it('does not read the live config, route or event cache in tests', function () {
    expect(app()->getCachedConfigPath())->toEndWith('testing-config.php')
        ->and(app()->getCachedRoutesPath())->toEndWith('testing-routes.php')
        ->and(app()->getCachedEventsPath())->toEndWith('testing-events.php');
});
