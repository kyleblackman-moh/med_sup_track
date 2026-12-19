<?php

namespace App\Support;

use Illuminate\Routing\Route;

/**
 * The route name written to the audit log. php artisan route:cache gives every
 * route without a name one like "generated::aB3…", new on each update: those
 * are still "unnamed" here, so the log reads the same cached or not.
 */
final class RouteName
{
    public static function of(?Route $route): string
    {
        $name = $route?->getName();

        return $name === null || str_starts_with($name, 'generated::') ? 'unnamed' : $name;
    }
}
