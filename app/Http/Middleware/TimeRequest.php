<?php

namespace App\Http\Middleware;

use App\Support\SlowRequests;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Speed stage 3: times every request; SlowRequests decides what is slow and records it once the response has gone. */
class TimeRequest
{
    public function __construct(private readonly SlowRequests $slow) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->slow->start();
        $response = $next($request);
        $this->slow->stop($request);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->slow->record($request);
    }
}
