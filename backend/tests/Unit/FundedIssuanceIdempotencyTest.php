<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Finance\Services\FundedIssuanceService;
use DomainException;
use PHPUnit\Framework\TestCase;

final class FundedIssuanceIdempotencyTest extends TestCase
{
    public function test_short_key_preserves_canonical_prefix_and_long_key_hashes_within_128_chars(): void
    {
        $short = FundedIssuanceService::buildPromotionalGrantJournalKey('promo-grant-1');
        $this->assertSame('je:promo_grant:promo-grant-1', $short);

        $longInput = str_repeat('a', 128);
        $long = FundedIssuanceService::buildPromotionalGrantJournalKey($longInput);
        $this->assertLessThanOrEqual(128, strlen($long));
        $this->assertSame('je:promo_grant_v2:'.hash('sha256', $longInput), $long);
    }

    public function test_empty_or_overlong_idempotency_key_is_rejected(): void
    {
        try {
            FundedIssuanceService::buildPromotionalGrantJournalKey('   ');
            $this->fail('Expected DomainException for empty key.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('INVALID_IDEMPOTENCY_KEY', $e->getMessage());
        }

        try {
            FundedIssuanceService::buildPromotionalGrantJournalKey(str_repeat('x', 129));
            $this->fail('Expected DomainException for overlong key.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('INVALID_IDEMPOTENCY_KEY', $e->getMessage());
        }
    }

    public function test_exact_replay_passes_and_mismatched_voucher_or_budget_fails_closed(): void
    {
        $existingEntry = (object) [
            'id' => 42,
            'event_type' => 'PROMO_FUNDING_ISSUE',
            'reference_type' => 'voucher_promo_grant',
            'reference_id' => '101',
            'audit_metadata_json' => json_encode([
                'funding_type' => 'PROMO_PLATFORM',
                'promotional_budget_id' => 7,
            ], JSON_THROW_ON_ERROR),
        ];

        FundedIssuanceService::assertPromotionalGrantReplayMatches($existingEntry, 101, 7);
        $this->addToAssertionCount(1);

        foreach ([[102, 7], [101, 8]] as [$voucherId, $budgetId]) {
            try {
                FundedIssuanceService::assertPromotionalGrantReplayMatches($existingEntry, $voucherId, $budgetId);
                $this->fail("Expected conflict for voucher={$voucherId}, budget={$budgetId}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('PROMO_GRANT_IDEMPOTENCY_CONFLICT', $e->getMessage());
            }
        }

        $corruptEntry = clone $existingEntry;
        $corruptEntry->audit_metadata_json = null;
        try {
            FundedIssuanceService::assertPromotionalGrantReplayMatches($corruptEntry, 101, 7);
            $this->fail('Expected conflict when audit_metadata_json is missing.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PROMO_GRANT_IDEMPOTENCY_CONFLICT', $e->getMessage());
        }
    }
}
