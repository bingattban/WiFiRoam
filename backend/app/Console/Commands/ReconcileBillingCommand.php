<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Services\BillingReconciliationService;
use Illuminate\Console\Command;

final class ReconcileBillingCommand extends Command
{
    protected $signature = 'wifi-roam:reconcile-billing {--limit=200 : Maximum unposted usage records to reconcile}';

    protected $description = 'Durably reconcile unposted accepted_usage_records into balanced ledger entitlements (Phase 17.6)';

    public function handle(BillingReconciliationService $reconciliation): int
    {
        $result = $reconciliation->reconcileUnpostedUsage((int) $this->option('limit'));
        $this->info("Billing reconciliation complete: posted={$result['posted_count']}, blocked={$result['blocked_count']}.");

        return self::SUCCESS;
    }
}
