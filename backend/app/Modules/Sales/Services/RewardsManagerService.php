<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RewardsManagerService
{
    private const ALLOWED_TYPES = [
        'FREE_VOUCHER',
        'WELCOME_CREDIT',
        'PROMO_CAMPAIGN',
        'SPONSORED_ALLOWANCE',
    ];

    public function __construct(
        private readonly VoucherGeneratorService $generator,
        private readonly FundedIssuanceService $funded,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $eligibilityRules
     */
    public function createCampaign(
        string $code,
        string $name,
        string $campaignType,
        int $promotionalBudgetId,
        int $packageVersionId,
        int $maxIssuances,
        Carbon $startsAtUtc,
        Carbon $endsAtUtc,
        int $actorUserId,
        array $eligibilityRules = [],
    ): int {
        if (! in_array($campaignType, self::ALLOWED_TYPES, true)) {
            throw new DomainException("Unsupported campaign type: {$campaignType}.");
        }
        if ($maxIssuances <= 0) {
            throw new DomainException('Campaign max_issuances must be positive.');
        }
        if ($endsAtUtc->lessThanOrEqualTo($startsAtUtc)) {
            throw new DomainException('Campaign ends_at_utc must be strictly after starts_at_utc.');
        }

        return DB::transaction(function () use (
            $code,
            $name,
            $campaignType,
            $promotionalBudgetId,
            $packageVersionId,
            $maxIssuances,
            $startsAtUtc,
            $endsAtUtc,
            $actorUserId,
            $eligibilityRules
        ): int {
            $budget = DB::table('promotional_budgets')->where('id', $promotionalBudgetId)->first();
            if (! $budget) {
                throw new DomainException("UNFUNDED_CAMPAIGN: Promotional budget #{$promotionalBudgetId} not found (A24).");
            }
            if ((string) $budget->status !== 'ACTIVE') {
                throw new DomainException("PROMO_BUDGET_INACTIVE: Promotional budget #{$promotionalBudgetId} is {$budget->status} (A24).");
            }
            $version = DB::table('package_versions')->where('id', $packageVersionId)->first();
            if (! $version) {
                throw new DomainException("Package version #{$packageVersionId} not found.");
            }
            $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
            if (in_array($packageModel, ['TIME_ONLY', 'DATA_UNLIMITED'], true) && ! (bool) config('wifi_roam.commercial_policy.allow_deferred_package_models', false)) {
                throw new DomainException(
                    "DEFERRED_PACKAGE_MODEL_CAMPAIGN_BLOCKED: Package model {$packageModel} is deferred and disabled by default under ADR-012."
                );
            }

            $now = now('UTC');
            $campaignId = DB::table('promotional_campaigns')->insertGetId([
                'code' => strtoupper(trim($code)),
                'name' => trim($name),
                'campaign_type' => $campaignType,
                'sponsor_type' => (string) $budget->sponsor_type,
                'sponsor_partner_id' => $budget->sponsor_partner_id !== null ? (int) $budget->sponsor_partner_id : null,
                'promotional_budget_id' => $promotionalBudgetId,
                'package_version_id' => $packageVersionId,
                'max_issuances' => $maxIssuances,
                'issued_count' => 0,
                'starts_at_utc' => $startsAtUtc->copy()->utc()->format('Y-m-d H:i:s.u'),
                'ends_at_utc' => $endsAtUtc->copy()->utc()->format('Y-m-d H:i:s.u'),
                'status' => 'ACTIVE',
                'eligibility_rules_json' => json_encode($eligibilityRules, JSON_THROW_ON_ERROR),
                'created_by_user_id' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'rewards.campaign.created',
                actorUserId: $actorUserId,
                partnerId: $budget->sponsor_partner_id !== null ? (int) $budget->sponsor_partner_id : null,
                targetType: 'promotional_campaign',
                targetId: (string) $campaignId,
                metadata: [
                    'code' => strtoupper(trim($code)),
                    'campaign_type' => $campaignType,
                    'promotional_budget_id' => $promotionalBudgetId,
                    'max_issuances' => $maxIssuances,
                ],
            );

            return $campaignId;
        });
    }

    public function updateCampaignStatus(int $campaignId, string $status, int $actorUserId): void
    {
        if (! in_array($status, ['ACTIVE', 'SUSPENDED', 'ENDED'], true)) {
            throw new DomainException("Invalid campaign status: {$status}.");
        }

        DB::table('promotional_campaigns')->where('id', $campaignId)->update([
            'status' => $status,
            'updated_at' => now('UTC'),
        ]);

        $this->audit->record(
            action: 'rewards.campaign.status_updated',
            actorUserId: $actorUserId,
            partnerId: null,
            targetType: 'promotional_campaign',
            targetId: (string) $campaignId,
            metadata: ['status' => $status],
        );
    }

    /**
     * @return array{issuance_id: int, voucher_id: int, username: string, journal_entry_id: int, funded_amount: string}
     */
    public function issueCampaignReward(
        int $campaignId,
        string $idempotencyKey,
        int $actorUserId,
        ?string $recipientRef = null,
        ?Carbon $asOfUtc = null,
    ): array {
        return DB::transaction(function () use ($campaignId, $idempotencyKey, $actorUserId, $recipientRef, $asOfUtc): array {
            $existing = DB::table('reward_issuances')->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                $v = DB::table('vouchers')->where('id', (int) $existing->voucher_id)->first();

                return [
                    'issuance_id' => (int) $existing->id,
                    'voucher_id' => (int) $existing->voucher_id,
                    'username' => (string) $v->username_display,
                    'journal_entry_id' => (int) $existing->journal_entry_id,
                    'funded_amount' => (string) $existing->funded_amount,
                ];
            }

            $campaign = DB::table('promotional_campaigns')->where('id', $campaignId)->lockForUpdate()->first();
            if (! $campaign) {
                throw new DomainException("Promotional campaign #{$campaignId} not found.");
            }
            if ((string) $campaign->status !== 'ACTIVE') {
                throw new DomainException("CAMPAIGN_NOT_ACTIVE: Campaign #{$campaignId} is {$campaign->status}.");
            }

            $now = ($asOfUtc ?? Carbon::now('UTC'))->copy()->utc();
            $startsAt = Carbon::parse((string) $campaign->starts_at_utc, 'UTC');
            $endsAt = Carbon::parse((string) $campaign->ends_at_utc, 'UTC');
            if ($now->lessThan($startsAt) || $now->greaterThan($endsAt)) {
                throw new DomainException("CAMPAIGN_OUTSIDE_WINDOW: Campaign #{$campaignId} is outside its active validity window.");
            }

            if ((int) $campaign->issued_count >= (int) $campaign->max_issuances) {
                throw new DomainException("CAMPAIGN_CAP_REACHED: Campaign #{$campaignId} has reached its maximum issuance cap.");
            }

            $budget = DB::table('promotional_budgets')->where('id', (int) $campaign->promotional_budget_id)->lockForUpdate()->first();
            if (! $budget || (string) $budget->status !== 'ACTIVE') {
                throw new DomainException("PROMO_BUDGET_BLOCKED: Linked promotional budget #{$campaign->promotional_budget_id} is unavailable or suspended (A24).");
            }

            $fundingType = (string) $campaign->sponsor_type === 'PARTNER' ? 'PROMO_PARTNER' : 'PROMO_PLATFORM';
            $batch = $this->generator->generateBatch(
                packageVersionId: (int) $campaign->package_version_id,
                quantity: 1,
                fundingType: 'COMMERCIAL_PREPAID',
                promotionalBudgetId: null,
                markAsSold: false,
            );
            $voucher = $batch['vouchers'][0];

            DB::table('voucher_batches')->where('id', (int) $batch['batch_id'])->update([
                'funding_type' => $fundingType,
                'promotional_budget_id' => (int) $campaign->promotional_budget_id,
                'updated_at' => $now,
            ]);
            DB::table('vouchers')->where('id', (int) $voucher['id'])->update([
                'funding_type' => $fundingType,
                'updated_at' => $now,
            ]);

            $grant = $this->funded->issueFundedPromotionalGrant(
                voucherId: (int) $voucher['id'],
                promotionalBudgetId: (int) $campaign->promotional_budget_id,
                idempotencyKey: 'reward:'.$idempotencyKey,
                actorUserId: $actorUserId,
            );

            $newIssuedCount = (int) $campaign->issued_count + 1;
            $newStatus = $newIssuedCount >= (int) $campaign->max_issuances ? 'EXHAUSTED' : 'ACTIVE';
            DB::table('promotional_campaigns')->where('id', $campaignId)->update([
                'issued_count' => $newIssuedCount,
                'status' => $newStatus,
                'updated_at' => $now,
            ]);

            $issuanceId = DB::table('reward_issuances')->insertGetId([
                'idempotency_key' => $idempotencyKey,
                'campaign_id' => $campaignId,
                'voucher_id' => (int) $voucher['id'],
                'promotional_budget_id' => (int) $campaign->promotional_budget_id,
                'recipient_ref' => $recipientRef,
                'funded_amount' => $grant['funded_amount'],
                'currency_code' => (string) $budget->currency_code,
                'journal_entry_id' => $grant['journal_entry_id'],
                'issued_by_user_id' => $actorUserId,
                'issued_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'rewards.voucher.issued',
                actorUserId: $actorUserId,
                partnerId: $campaign->sponsor_partner_id !== null ? (int) $campaign->sponsor_partner_id : null,
                targetType: 'reward_issuance',
                targetId: (string) $issuanceId,
                metadata: [
                    'campaign_id' => $campaignId,
                    'voucher_id' => (int) $voucher['id'],
                    'promotional_budget_id' => (int) $campaign->promotional_budget_id,
                    'funded_amount' => $grant['funded_amount'],
                    'journal_entry_id' => $grant['journal_entry_id'],
                ],
            );

            return [
                'issuance_id' => $issuanceId,
                'voucher_id' => (int) $voucher['id'],
                'username' => (string) $voucher['username'],
                'journal_entry_id' => (int) $grant['journal_entry_id'],
                'funded_amount' => (string) $grant['funded_amount'],
            ];
        });
    }
}
