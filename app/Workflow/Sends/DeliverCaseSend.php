<?php

namespace App\Workflow\Sends;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Kyle, 2026-12-10: delivers one waiting send. Safe to run twice, or early:
 * CaseSends::deliver sends only what is due, still waiting and virus-checked.
 */
class DeliverCaseSend implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> seconds before retries 2 and 3 */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $sendId) {}

    public function handle(CaseSends $sends): void
    {
        $sends->deliver($this->sendId);
    }

    public function failed(?Throwable $exception): void
    {
        app(CaseSends::class)->fail($this->sendId, 'error');
    }
}
