<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Chart of Accounts & Entity-Linked Financial Account Provisioning (Phase 16.1).
 * Enforces approved currency policy, account classifications, and entity ownership invariants.
 */
final class ChartOfAccountsService
{
    /** @var array<int, string> */
    public const VALID_ACCOUNT_TYPES = ['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE'];

    /** @var array<int, string> */
    public const VALID_OWNER_TYPES = ['PLATFORM', 'PARTNER', 'AGENT'];

    /** @var array<int, string> */
    public const APPROVED_CURRENCIES = ['YER', 'SAR', 'USD'];

    // Canonical Platform Account Codes
    public const CODE_CASH_VOUCHER_SALES = '1010-CASH-VOUCHER-SALES';

    public const CODE_UNCONSUMED_PREPAID_OBLIGATIONS = '2010-UNCONSUMED-PREPAID-OBLIGATIONS';

    public const CODE_UNCONSUMED_PROMO_OBLIGATIONS = '2020-UNCONSUMED-PROMO-OBLIGATIONS';

    public const CODE_REFUNDS_PAYABLE = '2030-REFUNDS-PAYABLE';

    public const CODE_PLATFORM_REVENUE = '4010-PLATFORM-REVENUE';

    public const CODE_AGENT_COMMISSION_EXPENSE = '5010-AGENT-COMMISSION-EXPENSE';

    public const CODE_PROMO_COSTS_EXPENSE = '5020-PROMO-COSTS-EXPENSE';

    public function __construct(private readonly DoubleEntryLedgerService $ledger) {}

    /**
     * Provision or retrieve an account with strict validation of type, owner entity, and currency.
     */
    public function ensureAccount(
        string $code,
        string $name,
        string $accountType,
        string $ownerType = 'PLATFORM',
        ?int $ownerId = null,
        string $currencyCode = 'YER',
    ): int {
        $normalizedCurrency = strtoupper(trim($currencyCode));
        if (! in_array($normalizedCurrency, self::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported currency under approved policy: {$normalizedCurrency}.");
        }

        if (! in_array($accountType, self::VALID_ACCOUNT_TYPES, true)) {
            throw new DomainException("Invalid account classification: {$accountType}.");
        }

        if (! in_array($ownerType, self::VALID_OWNER_TYPES, true)) {
            throw new DomainException("Invalid account owner type: {$ownerType}.");
        }

        if ($ownerType === 'PLATFORM' && $ownerId !== null) {
            throw new DomainException('Platform-owned accounts must not specify an external owner_id.');
        }

        if ($ownerType === 'PARTNER') {
            if ($ownerId === null || $ownerId <= 0) {
                throw new DomainException('Partner-owned accounts require a valid partner owner_id.');
            }
            if (! DB::table('partners')->where('id', $ownerId)->exists()) {
                throw new DomainException("Partner entity not found for financial account: {$ownerId}.");
            }
        }

        if ($ownerType === 'AGENT' && ($ownerId === null || $ownerId <= 0)) {
            throw new DomainException('Agent-owned accounts require a valid agent owner_id.');
        }

        return $this->ledger->ensureAccount(
            code: $code,
            name: $name,
            accountType: $accountType,
            ownerType: $ownerType,
            ownerId: $ownerId,
            currencyCode: $normalizedCurrency,
        );
    }

    /**
     * Provision all standard platform accounts for the given approved currency.
     *
     * @return array<string, int>
     */
    public function bootstrapPlatformChart(string $currencyCode = 'YER'): array
    {
        $currency = strtoupper(trim($currencyCode));
        $suffix = $currency === 'YER' ? '' : "-{$currency}";

        return [
            'cash_voucher_sales' => $this->ensureAccount(
                self::CODE_CASH_VOUCHER_SALES.$suffix,
                "Cash Received from Voucher Sales ({$currency})",
                'ASSET',
                'PLATFORM',
                null,
                $currency,
            ),
            'unconsumed_prepaid_obligations' => $this->ensureAccount(
                self::CODE_UNCONSUMED_PREPAID_OBLIGATIONS.$suffix,
                "Unconsumed Prepaid Voucher Obligations ({$currency})",
                'LIABILITY',
                'PLATFORM',
                null,
                $currency,
            ),
            'unconsumed_promo_obligations' => $this->ensureAccount(
                self::CODE_UNCONSUMED_PROMO_OBLIGATIONS.$suffix,
                "Unconsumed Promotional Voucher Obligations ({$currency})",
                'LIABILITY',
                'PLATFORM',
                null,
                $currency,
            ),
            'refunds_payable' => $this->ensureAccount(
                self::CODE_REFUNDS_PAYABLE.$suffix,
                "Voucher Refunds Payable ({$currency})",
                'LIABILITY',
                'PLATFORM',
                null,
                $currency,
            ),
            'platform_revenue' => $this->ensureAccount(
                self::CODE_PLATFORM_REVENUE.$suffix,
                "Platform Roaming Revenue ({$currency})",
                'REVENUE',
                'PLATFORM',
                null,
                $currency,
            ),
            'agent_commission_expense' => $this->ensureAccount(
                self::CODE_AGENT_COMMISSION_EXPENSE.$suffix,
                "Agent Commission Expense ({$currency})",
                'EXPENSE',
                'PLATFORM',
                null,
                $currency,
            ),
            'promo_costs_expense' => $this->ensureAccount(
                self::CODE_PROMO_COSTS_EXPENSE.$suffix,
                "Promotional Funding Costs ({$currency})",
                'EXPENSE',
                'PLATFORM',
                null,
                $currency,
            ),
        ];
    }

    public function ensurePartnerPayableAccount(int $partnerId, string $currencyCode = 'YER'): int
    {
        $currency = strtoupper(trim($currencyCode));

        return $this->ensureAccount(
            code: "2100-PARTNER-PAYABLE-{$partnerId}-{$currency}",
            name: "Partner #{$partnerId} Payable ({$currency})",
            accountType: 'LIABILITY',
            ownerType: 'PARTNER',
            ownerId: $partnerId,
            currencyCode: $currency,
        );
    }

    public function ensureAgentPayableAccount(int $agentId, string $currencyCode = 'YER'): int
    {
        $currency = strtoupper(trim($currencyCode));

        return $this->ensureAccount(
            code: "2200-AGENT-PAYABLE-{$agentId}-{$currency}",
            name: "Agent #{$agentId} Commission Payable ({$currency})",
            accountType: 'LIABILITY',
            ownerType: 'AGENT',
            ownerId: $agentId,
            currencyCode: $currency,
        );
    }

    public function ensureAgentReceivableAccount(int $agentId, string $currencyCode = 'YER'): int
    {
        $currency = strtoupper(trim($currencyCode));

        return $this->ensureAccount(
            code: "1200-AGENT-RECEIVABLE-{$agentId}-{$currency}",
            name: "Agent #{$agentId} Sales Receivable ({$currency})",
            accountType: 'ASSET',
            ownerType: 'AGENT',
            ownerId: $agentId,
            currencyCode: $currency,
        );
    }
}
