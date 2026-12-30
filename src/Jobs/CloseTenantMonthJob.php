<?php

namespace ESolution\LaravelAccounting\Jobs;

use ESolution\LaravelAccounting\Services\ClosingRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Closes one tenant of a closing run. Holds only the item id; ClosingRunService::process() claims the item, so a
 * duplicate or late delivery does nothing. Closing errors are recorded on the item (retry via retryFailed()),
 * never re-thrown, so the queue does not retry on its own.
 */
class CloseTenantMonthJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $itemId) {}

    public function handle(ClosingRunService $runs): void
    {
        $runs->process($this->itemId);
    }
}
