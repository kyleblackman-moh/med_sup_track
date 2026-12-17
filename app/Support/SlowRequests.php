<?php

namespace App\Support;

use App\Enums\AuditAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Speed stage 3 (Kyle, 2026-12-16): one app.slow audit row when the server
 * took longer than admin.slow.page_ms to answer, or one database query took
 * longer than admin.slow.query_ms. It keeps the route name, the method and
 * numbers: total time, time in the database, how many queries and the slowest
 * one. Never the URL, the SQL, its values or anything typed. database_ms
 * beside ms says whether the database or the application was slow.
 *
 * Capped: at most one row per route every admin.slow.every_seconds, so a slow
 * day cannot fill the insert-only log. The count on IT Health is therefore
 * records, not visits. 0 switches a limit off.
 */
final class SlowRequests
{
    private int $queries = 0;

    private float $databaseMs = 0;

    private float $slowestMs = 0;

    private ?float $totalMs = null;

    public function query(QueryExecuted $query): void
    {
        $this->queries++;
        $this->databaseMs += (float) $query->time;
        $this->slowestMs = max($this->slowestMs, (float) $query->time);
    }

    public function start(): void
    {
        $this->queries = 0;
        $this->databaseMs = $this->slowestMs = 0;
        $this->totalMs = null;
    }

    /** The answer is ready. Sending it (a large download) is not the server being slow. */
    public function stop(Request $request): void
    {
        $startedAt = (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $this->totalMs = max(0, (microtime(true) - $startedAt) * 1000);
    }

    /** After the response has gone. */
    public function record(Request $request): void
    {
        try {
            if ($this->totalMs === null || $request->route() === null || ! $this->isSlow()) {
                return;
            }

            $metadata = [
                'route' => RouteName::of($request->route()),
                'method' => $request->method(),
                'ms' => (int) round($this->totalMs),
                'database_ms' => (int) round($this->databaseMs),
                'queries' => $this->queries,
                'slowest_query_ms' => (int) round($this->slowestMs),
            ];

            RateLimiter::attempt(
                'app-slow-log|'.$metadata['method'].'|'.$metadata['route'],
                1,
                fn () => Audit::recordBestEffort(AuditAction::AppSlow, null, $metadata),
                max(1, (int) config('admin.slow.every_seconds', 300)),
            );
        } catch (Throwable) {
            // Timing a page must never break it.
        }
    }

    private function isSlow(): bool
    {
        $page = (float) config('admin.slow.page_ms', 0);
        $query = (float) config('admin.slow.query_ms', 0);

        return ($page > 0 && $this->totalMs >= $page) || ($query > 0 && $this->slowestMs >= $query);
    }
}
