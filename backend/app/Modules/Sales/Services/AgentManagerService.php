<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\ChartOfAccountsService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Wi-Fi Roam Agent Manager (Phase 18.1).
 * Manages agent registration, status transitions, scoped sales rights, versioned agent commission rules,
 * and commercial configuration while strictly separating agent accounts from network partner roles.
 */
final class AgentManagerService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Register a sales agent account with scoped commercial configuration.
     *
     * @param  list<int>|null  $allowedPackageIds
     * @param  array<string, mixed>  $commercialConfig
     */
    public function registerAgent(
        int $userId,
        string $displayName,
        ?int $partnerId = null,
        ?string $creditLimit = null,
        string $currencyCode = 'YER',
        ?array $allowedPackageIds = null,
        array $commercialConfig = [],
        ?int $actorUserId = null,
    ): int {
        $name = trim($displayName);
        if ($name === '') {
            throw new DomainException('Agent display name is required.');
        }
        $currency = strtoupper(trim($currencyCode));
        if (! in_array($currency, ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported agent currency: {$currency}.");
        }
        if ($creditLimit !== null && (! is_numeric($creditLimit) || bccomp($creditLimit, '0', 4) < 0)) {
            throw new DomainException('Agent credit limit must be non-negative.');
        }

        return DB::transaction(function () use (
            $userId,
            $name,
            $partnerId,
            $creditLimit,
            $currency,
            $allowedPackageIds,
            $commercialConfig,
            $actorUserId
        ): int {
            $user = DB::table('users')->where('id', $userId)->first();
            if (! $user) {
                throw new DomainException('Agent user account not found.');
            }
            if ((string) $user->status !== 'ACTIVE') {
                throw new DomainException("Cannot register suspended or inactive user #{$userId} as an active sales agent.");
            }

            if ($partnerId !== null && ! DB::table('partners')->where('id', $partnerId)->exists()) {
                throw new DomainException("Referenced partner #{$partnerId} not found.");
            }

            // Ensure the user holds the dedicated sales_agent role without granting network partner management rights.
            $salesAgentRoleId = DB::table('roles')->where('slug', 'sales_agent')->value('id');
            if ($salesAgentRoleId !== null) {
                DB::table('role_user')->insertOrIgnore([
                    'user_id' => $userId,
                    'role_id' => (int) $salesAgentRoleId,
                ]);
            }

            $normalizedPackages = $allowedPackageIds !== null
                ? array_values(array_unique(array_map(static fn (int $id): int => $id, $allowedPackageIds)))
                : null;

            $now = now('UTC');
            $agentCode = 'AGT-'.strtoupper(Str::random(8));
            $agentId = DB::table('agents')->insertGetId([
                'agent_code' => $agentCode,
                'user_id' => $userId,
                'partner_id' => $partnerId,
                'display_name' => $name,
                'status' => 'ACTIVE',
                'credit_limit' => $creditLimit !== null ? bcadd($creditLimit, '0', 4) : null,
                'currency_code' => $currency,
                'allowed_package_ids_json' => $normalizedPackages !== null ? json_encode($normalizedPackages, JSON_THROW_ON_ERROR) : null,
                'commercial_config_json' => json_encode($commercialConfig, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'agent.registered',
                actorUserId: $actorUserId,
                partnerId: $partnerId,
                targetType: 'agent',
                targetId: (string) $agentId,
                metadata: [
                    'agent_code' => $agentCode,
                    'user_id' => $userId,
                    'currency_code' => $currency,
                    'allowed_package_ids' => $normalizedPackages,
                ],
            );

            return $agentId;
        });
    }

    /**
     * Suspend or reactivate an agent. Suspended agents are strictly blocked from selling.
     */
    public function updateAgentStatus(int $agentId, string $status, ?string $reason, int $actorUserId): void
    {
        if (! in_array($status, ['ACTIVE', 'SUSPENDED'], true)) {
            throw new DomainException("Invalid agent status: {$status}.");
        }
        if ($status === 'SUSPENDED' && trim((string) $reason) === '') {
            throw new DomainException('A suspension reason is required when suspending an agent.');
        }

        DB::transaction(function () use ($agentId, $status, $reason, $actorUserId): void {
            $agent = DB::table('agents')->where('id', $agentId)->lockForUpdate()->first();
            if (! $agent) {
                throw new DomainException("Agent #{$agentId} not found.");
            }

            DB::table('agents')->where('id', $agentId)->update([
                'status' => $status,
                'suspended_reason' => $status === 'SUSPENDED' ? trim((string) $reason) : null,
                'updated_at' => now('UTC'),
            ]);

            $this->audit->record(
                action: $status === 'SUSPENDED' ? 'agent.suspended' : 'agent.reactivated',
                actorUserId: $actorUserId,
                partnerId: $agent->partner_id !== null ? (int) $agent->partner_id : null,
                targetType: 'agent',
                targetId: (string) $agentId,
                reasonCode: $status === 'SUSPENDED' ? 'AGENT_SUSPENDED' : 'AGENT_REACTIVATED',
                metadata: ['reason' => $reason],
            );
        });
    }

    /**
     * Update an agent's allowed package scope and commercial configuration.
     *
     * @param  list<int>|null  $allowedPackageIds
     * @param  array<string, mixed>  $commercialConfig
     */
    public function updateAgentScope(
        int $agentId,
        ?array $allowedPackageIds,
        ?string $creditLimit,
        array $commercialConfig,
        int $actorUserId,
    ): void {
        if ($creditLimit !== null && (! is_numeric($creditLimit) || bccomp($creditLimit, '0', 4) < 0)) {
            throw new DomainException('Agent credit limit must be non-negative.');
        }

        DB::transaction(function () use ($agentId, $allowedPackageIds, $creditLimit, $commercialConfig, $actorUserId): void {
            $agent = DB::table('agents')->where('id', $agentId)->lockForUpdate()->first();
            if (! $agent) {
                throw new DomainException("Agent #{$agentId} not found.");
            }

            $normalizedPackages = $allowedPackageIds !== null
                ? array_values(array_unique(array_map(static fn (int $id): int => $id, $allowedPackageIds)))
                : null;

            DB::table('agents')->where('id', $agentId)->update([
                'allowed_package_ids_json' => $normalizedPackages !== null ? json_encode($normalizedPackages, JSON_THROW_ON_ERROR) : null,
                'credit_limit' => $creditLimit !== null ? bcadd($creditLimit, '0', 4) : null,
                'commercial_config_json' => json_encode($commercialConfig, JSON_THROW_ON_ERROR),
                'updated_at' => now('UTC'),
            ]);

            $this->audit->record(
                action: 'agent.scope_updated',
                actorUserId: $actorUserId,
                partnerId: $agent->partner_id !== null ? (int) $agent->partner_id : null,
                targetType: 'agent',
                targetId: (string) $agentId,
                metadata: [
                    'allowed_package_ids' => $normalizedPackages,
                    'credit_limit' => $creditLimit,
                ],
            );
        });
    }

    /**
     * Publish a new versioned AGENT_COMMISSION rule (agent-level or agent+package-specific per ADR-010),
     * closing only the prior active rule in the exact same scope without mutating historical agreements.
     */
    public function publishAgentCommissionRule(
        int $agentId,
        string $ratePercent,
        string $fixedAmount,
        string $currencyCode,
        Carbon $effectiveFromUtc,
        int $actorUserId,
        ?int $packageId = null,
        string $commissionBasis = 'EXTERNAL_SALE',
        string $liableParty = 'PLATFORM',
    ): int {
        $currency = strtoupper(trim($currencyCode));
        if (! in_array($currency, ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported commission currency: {$currency}.");
        }
        if (! is_numeric($ratePercent) || bccomp($ratePercent, '0', 4) < 0 || bccomp($ratePercent, '100', 4) > 0) {
            throw new DomainException('Agent commission rate_percent must be between 0 and 100.');
        }
        if (! is_numeric($fixedAmount) || bccomp($fixedAmount, '0', 4) < 0) {
            throw new DomainException('Agent commission fixed_amount must be non-negative.');
        }

        $basis = strtoupper(trim($commissionBasis));
        if (! in_array($basis, ['EXTERNAL_SALE', 'CONFIRMED_USAGE'], true)) {
            throw new DomainException("Invalid commission_basis: {$basis}.");
        }
        $liable = strtoupper(trim($liableParty));
        if (! in_array($liable, ['PLATFORM', 'PARTNER', 'SHARED'], true)) {
            throw new DomainException("Invalid liable_party: {$liable}.");
        }

        return DB::transaction(function () use ($agentId, $ratePercent, $fixedAmount, $currency, $effectiveFromUtc, $actorUserId, $packageId, $basis, $liable): int {
            $agent = DB::table('agents')->where('id', $agentId)->first();
            if (! $agent) {
                throw new DomainException("Agent #{$agentId} not found.");
            }
            if ($packageId !== null && ! DB::table('packages')->where('id', $packageId)->exists()) {
                throw new DomainException("Package #{$packageId} not found.");
            }

            $eff = $effectiveFromUtc->copy()->utc()->format('Y-m-d H:i:s.u');
            $now = now('UTC');

            $closeQuery = DB::table('commission_rule_versions')
                ->where('scope_type', 'AGENT_COMMISSION')
                ->where('agent_id', $agentId)
                ->where('currency_code', $currency)
                ->whereNull('effective_to_utc')
                ->where('effective_from_utc', '<', $eff);

            if ($packageId !== null) {
                $closeQuery->where('package_id', $packageId);
            } else {
                $closeQuery->whereNull('package_id');
            }

            $closeQuery->update([
                'effective_to_utc' => $eff,
                'updated_at' => $now,
            ]);

            $ruleId = DB::table('commission_rule_versions')->insertGetId([
                'scope_type' => 'AGENT_COMMISSION',
                'commission_basis' => $basis,
                'liable_party' => $liable,
                'agent_id' => $agentId,
                'package_id' => $packageId,
                'rate_percent' => bcadd($ratePercent, '0', 4),
                'fixed_amount' => bcadd($fixedAmount, '0', 4),
                'currency_code' => $currency,
                'effective_from_utc' => $eff,
                'effective_to_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'agent.commission_rule_published',
                actorUserId: $actorUserId,
                partnerId: $agent->partner_id !== null ? (int) $agent->partner_id : null,
                targetType: 'commission_rule_version',
                targetId: (string) $ruleId,
                metadata: [
                    'agent_id' => $agentId,
                    'package_id' => $packageId,
                    'commission_basis' => $basis,
                    'liable_party' => $liable,
                    'rate_percent' => bcadd($ratePercent, '0', 4),
                    'fixed_amount' => bcadd($fixedAmount, '0', 4),
                    'currency_code' => $currency,
                    'effective_from_utc' => $eff,
                ],
            );

            return $ruleId;
        });
    }

    /**
     * Enforce agent active status, user active status, and package sales scope.
     */
    public function assertCanSellPackage(int $agentId, int $packageId): object
    {
        $agent = DB::table('agents')->where('id', $agentId)->first();
        if (! $agent) {
            throw new DomainException('Active agent not found.');
        }
        if ((string) $agent->status !== 'ACTIVE') {
            throw new DomainException("AGENT_SUSPENDED: Agent #{$agentId} is {$agent->status} and cannot sell vouchers.");
        }

        $user = DB::table('users')->where('id', (int) $agent->user_id)->first();
        if (! $user || (string) $user->status !== 'ACTIVE') {
            throw new DomainException("AGENT_USER_INACTIVE: Linked user for agent #{$agentId} is not ACTIVE.");
        }

        if ($agent->allowed_package_ids_json !== null) {
            /** @var list<int> $allowed */
            $allowed = json_decode((string) $agent->allowed_package_ids_json, true) ?? [];
            if (! in_array($packageId, $allowed, true)) {
                throw new DomainException("AGENT_OUT_OF_SCOPE: Agent #{$agentId} is not authorized to sell package #{$packageId}.");
            }
        }

        return $agent;
    }
}
