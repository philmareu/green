<?php

namespace App\Jobs;

use App\Enums\PlaidLogTrigger;
use App\Models\PlaidItem;
use App\Services\Plaid\SyncPlaidItem;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued by `plaid:sync`, which the scheduler runs hourly.
 */
class SyncPlaidItemJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    /**
     * Seconds a queued sync keeps its bank from being queued again. A sync
     * that never runs (no worker, or a lost job) blocks only until the next
     * hourly run, rather than the cache store's default of a day or forever.
     */
    public int $uniqueFor = 3600;

    public function __construct(public PlaidItem $item) {}

    public function uniqueId(): string
    {
        return (string) $this->item->getKey();
    }

    public function handle(SyncPlaidItem $sync): void
    {
        // Plaid errors are recorded on the item rather than failing the job.
        $sync->handle($this->item, PlaidLogTrigger::Scheduled);
    }
}
