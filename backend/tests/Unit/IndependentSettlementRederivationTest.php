<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use PHPUnit\Framework\TestCase;

/**
 * Independent manually-expected fictional fixture tests for Step 018:
 * Two-network single-partner multi-period settlement derivation, adjustments,
 * holds, overpayment detection, and bounded keyset chunk clamping.
 */
final class IndependentSettlementRederivationTest extends TestCase
{
    public function test_two_networks_single_partner_exact_independent_statement_derivation(): void
    {
        // Fictional fixture: Partner P1 operates Network 101 and Network 102 in Period M1.
        // Hand-computed net partner entitlements: Net 101 = 630.0000, Net 102 = 360.0000 -> gross = 990.0000.
        // Unlinked approved correction = +10.0000, active payout hold = 50.0000 -> net payable = 950.0000.
        // Partial payment = 600.0000 -> outstanding = 350.0000, overpaid = 0.0000, state = PARTIAL.
        $res = IndependentFinancialReconciliationService::deriveExpectedStatementTotals(
            confirmedNetByNetwork: [102 => '360.0000', 101 => '630.0000'],
            unlinkedAdjustmentDeltas: ['10.0000'],
            activeHoldAmounts: ['50.0000'],
            paidAmount: '600.0000',
        );

        $this->assertSame('990.0000', $res['gross_entitlement_amount']);
        $this->assertSame('10.0000', $res['adjustments_amount']);
        $this->assertSame('50.0000', $res['holds_amount']);
        $this->assertSame('950.0000', $res['net_payable_amount']);
        $this->assertSame('600.0000', $res['paid_amount']);
        $this->assertSame('350.0000', $res['outstanding_balance']);
        $this->assertSame('0.0000', $res['overpaid_amount']);
        $this->assertSame('PARTIAL', $res['derived_payment_state']);
        $this->assertSame([101 => '630.0000', 102 => '360.0000'], $res['by_network']);
    }

    public function test_overpayment_negative_clamp_and_exact_paid_states(): void
    {
        // Overpayment: net payable 500.0000, paid 525.0000 -> overpaid 25.0000, outstanding 0.0000
        $over = IndependentFinancialReconciliationService::deriveExpectedStatementTotals(
            confirmedNetByNetwork: [101 => '500.0000'],
            unlinkedAdjustmentDeltas: [],
            activeHoldAmounts: [],
            paidAmount: '525.0000',
        );
        $this->assertSame('OVERPAID', $over['derived_payment_state']);
        $this->assertSame('25.0000', $over['overpaid_amount']);
        $this->assertSame('0.0000', $over['outstanding_balance']);

        // Exact full payment
        $paid = IndependentFinancialReconciliationService::deriveExpectedStatementTotals(
            confirmedNetByNetwork: [101 => '500.0000'],
            unlinkedAdjustmentDeltas: [],
            activeHoldAmounts: [],
            paidAmount: '500.0000',
        );
        $this->assertSame('PAID', $paid['derived_payment_state']);
        $this->assertSame('0.0000', $paid['outstanding_balance']);

        // Holds exceeding gross clamp net payable at 0.0000 (never negative)
        $clamped = IndependentFinancialReconciliationService::deriveExpectedStatementTotals(
            confirmedNetByNetwork: [101 => '100.0000'],
            unlinkedAdjustmentDeltas: ['-20.0000'],
            activeHoldAmounts: ['150.0000'],
            paidAmount: '0.0000',
        );
        $this->assertSame('0.0000', $clamped['net_payable_amount']);
        $this->assertSame('UNPAID', $clamped['derived_payment_state']);
    }

    public function test_chunk_size_is_strictly_memory_bounded(): void
    {
        $this->assertSame(50, IndependentFinancialReconciliationService::clampChunkSize(1));
        $this->assertSame(500, IndependentFinancialReconciliationService::clampChunkSize(500));
        $this->assertSame(2000, IndependentFinancialReconciliationService::clampChunkSize(100000));
    }
}
