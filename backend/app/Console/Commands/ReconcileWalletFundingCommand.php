<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Services\FundingReconciliationService;
use Illuminate\Console\Command;

final class ReconcileWalletFundingCommand extends Command
{
    protected $signature = 'wifi-roam:reconcile-wallet-funding {--json : Output full reconciliation report as JSON}';

    protected $description = 'Inspect historical wallet funding records for potential duplicates and evidence reuse without modifying any balances.';

    public function handle(FundingReconciliationService $reconciliation): int
    {
        $report = $reconciliation->generateReconciliationReport();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        /** @var array<string, mixed> $summary */
        $summary = $report['summary'];
        $this->info('Wi-Fi Roam Wallet Funding Historical Reconciliation Report (Read-Only)');
        $this->line('Generated UTC: '.$report['generated_at_utc']);
        $this->line('Balances Modified: NO (read-only audit)');
        $this->line('Approved Requests Inspected: '.$summary['approved_recharge_requests_inspected']);
        $this->line('Duplicate Funding Identity Groups: '.$summary['duplicate_funding_identity_groups']);
        $this->line('Duplicate Attachment Hash Groups: '.$summary['duplicate_attachment_hash_groups']);
        $this->line('Unregistered Historical Approved: '.$summary['unregistered_historical_approved_count']);
        $this->line('Open Duplicate Flags: '.$summary['open_duplicate_flags_count']);
        $this->line('Estimated Duplicate Excess (YER): '.$summary['estimated_duplicate_excess_amount_yer']);

        return self::SUCCESS;
    }
}
