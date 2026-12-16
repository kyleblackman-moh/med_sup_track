<?php

namespace App\Support;

use App\Enums\AuditAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Kyle, 2026-12-16: one app.error audit row when a page or action ends in an
 * unexpected error (what Laravel reports: never a 403, 404 or a form error).
 * The exception's class, the route name and the method only: never its message,
 * the URL or anything typed, which can hold personal data. The full error is in
 * the application log, found by the same request id.
 *
 * Best-effort, and capped a minute for the same error on the same route, so one
 * broken page cannot flood the log. Background jobs are job.failed
 * (OperationsEventAuditor).
 */
final class ApplicationFailures
{
    public static function record(Throwable $e): void
    {
        try {
            $route = app()->bound('request') ? request()->route() : null;
            // No route: a console command or a queued job. No database: nowhere to write it.
            if ($route === null || self::databaseUnreachable($e)) {
                return;
            }

            $exception = get_debug_type($e);
            $name = $route->getName() ?? 'unnamed';
            $key = 'app-error-log|'.hash('sha256', $exception.'|'.$name);

            if (RateLimiter::tooManyAttempts($key, max(1, (int) config('admin.audit.error_log_per_minute', 10)))) {
                return;
            }
            RateLimiter::hit($key, 60);

            Audit::recordBestEffort(AuditAction::AppError, null, [
                'exception' => $exception,
                'route' => $name,
                'method' => request()->method(),
            ]);
        } catch (Throwable) {
            // Reporting an error must never cause another one.
        }
    }

    /** SQLSTATE 08xxx (connection) or HYTxx (time-out). */
    private static function databaseUnreachable(Throwable $e): bool
    {
        return $e instanceof QueryException && preg_match('/^(08|HYT)/', (string) $e->getCode()) === 1;
    }
}
