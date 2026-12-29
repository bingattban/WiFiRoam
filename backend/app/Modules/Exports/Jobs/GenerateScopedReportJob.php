<?php

declare(strict_types=1);

namespace App\Modules\Exports\Jobs;

use App\Modules\Exports\Services\BackgroundReportSchedulerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 22.9: Queued background report generator isolated on the dedicated 'reports' queue
 * so heavy reporting never competes with online RADIUS or voucher authorization resources.
 */
final class GenerateScopedReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        public readonly int $exportJobId,
    ) {
        $this->onQueue('reports');
    }

    public function handle(BackgroundReportSchedulerService $scheduler): void
    {
        $scheduler->executeQueuedJob($this->exportJobId);
    }
}
