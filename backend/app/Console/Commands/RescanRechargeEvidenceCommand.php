<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Services\RechargeEvidenceService;
use DomainException;
use Illuminate\Console\Command;

final class RescanRechargeEvidenceCommand extends Command
{
    protected $signature = 'wifi-roam:rescan-recharge-evidence {uuid : Existing evidence UUID} {--change-reference= : Approved operations change reference}';

    protected $description = 'Re-scan one legacy attachment against its immutable checksum; never credits wallets or edits approval history.';

    public function handle(RechargeEvidenceService $evidence): int
    {
        try {
            $changed = $evidence->rescanLegacyEvidence((string) $this->argument('uuid'), (string) $this->option('change-reference'));
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($changed ? 'Clean rescan receipt recorded.' : 'Existing clean evidence proof retained.');

        return self::SUCCESS;
    }
}
