<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Core\ValueObjects\MoneyAmount;
use DomainException;

/**
 * Approved Financial Event Posting Templates (Phase 16.4 / A26, A30).
 * Strictly distinguishes voucher sale (deferred liability) from verified usage consumption
 * (partner payable + platform revenue), and models agent commissions, promotional funding, and refunds.
 */
final class FinancialPostingTemplateService
{
    public function __construct(
        private readonly ChartOfAccountsService $chart,
        private readonly DoubleEntryLedgerService $ledger,
    ) {}

    /**
     * Voucher Sale Event: Cash/Agent Receivable (Debit) -> Unconsumed Prepaid Obligations (Credit).
     * Never recognizes platform revenue at sale time (A26).
     */
    public function postVoucherSale(
        string $idempotencyKey,
        string $saleReferenceId,
        MoneyAmount $saleAmount,
        ?int $agentId = null,
        ?int $actorUserId = null,
        ?string $effectiveDate = null,
    ): int {
        $this->assertPositive($saleAmount, 'Voucher sale amount');
        $accounts = $this->chart->bootstrapPlatformChart($saleAmount->currency);

        $debitAccountId = $agentId !== null
            ? $this->chart->ensureAgentReceivableAccount($agentId, $saleAmount->currency)
            : $accounts['cash_voucher_sales'];

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'VOUCHER_SALE',
            referenceType: 'voucher_sale',
            referenceId: $saleReferenceId,
            description: "Voucher sale #{$saleReferenceId} recorded as unconsumed prepaid obligation",
            lines: [
                ['account_id' => $debitAccountId, 'debit' => $saleAmount->amount],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => $saleAmount->amount],
            ],
            currencyCode: $saleAmount->currency,
            createdByUserId: $actorUserId,
            effectiveDate: $effectiveDate,
            auditMetadata: ['category' => 'VOUCHER_SALE', 'agent_id' => $agentId, 'revenue_recognized' => false],
        );
    }

    /**
     * Verified Usage Consumption Event: Unconsumed Obligations (Debit) -> Partner Payable + Platform Revenue (Credit).
     * Consumption timing is strictly separated from sale timing (A26, A30).
     */
    public function postUsageConsumption(
        string $idempotencyKey,
        string $usageReferenceId,
        int $hostingPartnerId,
        MoneyAmount $partnerShare,
        MoneyAmount $platformShare,
        bool $isPromotional = false,
        ?int $actorUserId = null,
        ?string $effectiveDate = null,
    ): int {
        $total = $partnerShare->add($platformShare);
        $this->assertPositive($total, 'Usage consumption total');

        $accounts = $this->chart->bootstrapPlatformChart($total->currency);
        $partnerPayableId = $this->chart->ensurePartnerPayableAccount($hostingPartnerId, $total->currency);
        $obligationAccountId = $isPromotional
            ? $accounts['unconsumed_promo_obligations']
            : $accounts['unconsumed_prepaid_obligations'];

        $lines = [
            ['account_id' => $obligationAccountId, 'debit' => $total->amount],
        ];

        if (bccomp($partnerShare->amount, '0.0000', 4) > 0) {
            $lines[] = ['account_id' => $partnerPayableId, 'credit' => $partnerShare->amount];
        }
        if (bccomp($platformShare->amount, '0.0000', 4) > 0) {
            $lines[] = ['account_id' => $accounts['platform_revenue'], 'credit' => $platformShare->amount];
        }

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'USAGE_CONSUMPTION',
            referenceType: 'usage_consumption',
            referenceId: $usageReferenceId,
            description: "Verified usage consumption #{$usageReferenceId} hosted by partner #{$hostingPartnerId}",
            lines: $lines,
            currencyCode: $total->currency,
            createdByUserId: $actorUserId,
            effectiveDate: $effectiveDate,
            auditMetadata: [
                'category' => 'USAGE_CONSUMPTION',
                'hosting_partner_id' => $hostingPartnerId,
                'is_promotional' => $isPromotional,
            ],
        );
    }

    /**
     * Agent Commission Event: Agent Commission Expense (Debit) -> Agent Payable (Credit).
     */
    public function postAgentCommission(
        string $idempotencyKey,
        string $commissionReferenceId,
        int $agentId,
        MoneyAmount $commissionAmount,
        ?int $actorUserId = null,
        ?string $effectiveDate = null,
    ): int {
        $this->assertPositive($commissionAmount, 'Agent commission amount');
        $accounts = $this->chart->bootstrapPlatformChart($commissionAmount->currency);
        $agentPayableId = $this->chart->ensureAgentPayableAccount($agentId, $commissionAmount->currency);

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'AGENT_COMMISSION',
            referenceType: 'agent_commission',
            referenceId: $commissionReferenceId,
            description: "Agent #{$agentId} commission #{$commissionReferenceId}",
            lines: [
                ['account_id' => $accounts['agent_commission_expense'], 'debit' => $commissionAmount->amount],
                ['account_id' => $agentPayableId, 'credit' => $commissionAmount->amount],
            ],
            currencyCode: $commissionAmount->currency,
            createdByUserId: $actorUserId,
            effectiveDate: $effectiveDate,
            auditMetadata: ['category' => 'AGENT_COMMISSION', 'agent_id' => $agentId],
        );
    }

    /**
     * Promotional Funding Allocation: Promotional Costs Expense (Debit) -> Unconsumed Promo Obligations (Credit).
     */
    public function postPromotionalFunding(
        string $idempotencyKey,
        string $promoReferenceId,
        MoneyAmount $fundingAmount,
        ?int $actorUserId = null,
        ?string $effectiveDate = null,
    ): int {
        $this->assertPositive($fundingAmount, 'Promotional funding amount');
        $accounts = $this->chart->bootstrapPlatformChart($fundingAmount->currency);

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'PROMO_FUNDING',
            referenceType: 'promo_funding',
            referenceId: $promoReferenceId,
            description: "Promotional voucher funding allocation #{$promoReferenceId}",
            lines: [
                ['account_id' => $accounts['promo_costs_expense'], 'debit' => $fundingAmount->amount],
                ['account_id' => $accounts['unconsumed_promo_obligations'], 'credit' => $fundingAmount->amount],
            ],
            currencyCode: $fundingAmount->currency,
            createdByUserId: $actorUserId,
            effectiveDate: $effectiveDate,
            auditMetadata: ['category' => 'PROMO_FUNDING'],
        );
    }

    /**
     * Policy-Gated Voucher Refund Event (ADR-011 / OD-20261220):
     * Fails closed by default because ordinary customer refunds for unused or partly used cards are disabled.
     * Use DoubleEntryLedgerService::reverseEntry() / JournalCorrectionService for linked corrections of erroneous records.
     */
    public function postVoucherRefund(
        string $idempotencyKey,
        string $refundReferenceId,
        MoneyAmount $refundAmount,
        ?int $actorUserId = null,
        ?string $effectiveDate = null,
    ): int {
        if (! (bool) config('wifi_roam.commercial_policy.allow_customer_refunds', false)) {
            throw new DomainException(
                'CUSTOMER_REFUND_DISABLED_BY_POLICY: ADR-011 prohibits ordinary customer refunds for unused or partly used vouchers. Use linked journal corrections/reversals for erroneous financial records.'
            );
        }

        $this->assertPositive($refundAmount, 'Voucher refund amount');
        $accounts = $this->chart->bootstrapPlatformChart($refundAmount->currency);

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'VOUCHER_REFUND',
            referenceType: 'voucher_refund',
            referenceId: $refundReferenceId,
            description: "Unconsumed voucher refund #{$refundReferenceId}",
            lines: [
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'debit' => $refundAmount->amount],
                ['account_id' => $accounts['refunds_payable'], 'credit' => $refundAmount->amount],
            ],
            currencyCode: $refundAmount->currency,
            createdByUserId: $actorUserId,
            effectiveDate: $effectiveDate,
            auditMetadata: ['category' => 'VOUCHER_REFUND'],
        );
    }

    private function assertPositive(MoneyAmount $amount, string $label): void
    {
        if (bccomp($amount->amount, '0.0000', 4) <= 0) {
            throw new DomainException("{$label} must be strictly positive.");
        }
    }
}
