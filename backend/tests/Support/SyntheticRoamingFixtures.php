<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reusable synthetic non-production fixture builders for deterministic tests (Step 07.7).
 */
final class SyntheticRoamingFixtures
{
    public static function createPartner(string $suffix, string $currency = 'YER'): int
    {
        $now = Carbon::now('UTC');

        return DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => "Synthetic Partner {$suffix}",
            'display_name_ar' => "شبكة تجريبية {$suffix}",
            'display_name_en' => "Synthetic Net {$suffix}",
            'status' => 'ACTIVE',
            'default_currency' => $currency,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function createNetwork(int $partnerId, string $code, string $coexistenceMode = 'LOCAL_HOTSPOT_USERS'): int
    {
        $now = Carbon::now('UTC');

        return DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => $code,
            'name' => "Network {$code}",
            'coexistence_mode' => $coexistenceMode,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function createRouter(
        int $partnerId,
        int $networkId,
        string $nasIdentifier,
        string $vpnIp,
        string $generation = 'V7',
    ): int {
        $now = Carbon::now('UTC');

        return DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => $nasIdentifier,
            'nas_vpn_ip' => $vpnIp,
            'routeros_generation' => $generation,
            'vpn_transport_type' => $generation === 'V7' ? 'WIREGUARD' : 'IPSEC_IKEV2',
            'radius_secret_encrypted' => 'synthetic-test-secret',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function createPackageVariant(
        string $code,
        string $credentialMode = 'CODE_ONLY',
        ?int $dataLimitBytes = 2_000_000_000,
        ?int $timeLimitSeconds = 7200,
        int $validityDurationSeconds = 86400,
        string $listPrice = '250.0000',
        ?string $packageModel = null,
        bool $unlimitedSpeed = false,
        int $rateLimitUpKbps = 2048,
        int $rateLimitDownKbps = 6144,
    ): int {
        $now = Carbon::now('UTC');
        $resolvedModel = $packageModel ?? ($dataLimitBytes === null
            ? ($timeLimitSeconds !== null ? 'TIME_ONLY' : 'DATA_UNLIMITED')
            : ($timeLimitSeconds !== null && $timeLimitSeconds > 0 ? 'COMBINED' : 'DATA_ONLY'));

        $pkgId = DB::table('packages')->insertGetId([
            'code' => $code,
            'name_ar' => "باقة تجريبية {$code}",
            'name_en' => "Synthetic Package {$code}",
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'package_model' => $resolvedModel,
            'data_limit_bytes' => $dataLimitBytes,
            'time_limit_seconds' => $timeLimitSeconds,
            'validity_duration_seconds' => $validityDurationSeconds,
            'rate_limit_up_kbps' => $unlimitedSpeed ? 0 : $rateLimitUpKbps,
            'rate_limit_down_kbps' => $unlimitedSpeed ? 0 : $rateLimitDownKbps,
            'unlimited_speed' => $unlimitedSpeed,
            'credential_mode' => $credentialMode,
            'list_price' => $listPrice,
            'currency_code' => 'YER',
            'is_open_plan' => $resolvedModel === 'DATA_UNLIMITED',
            'commercial_activation_approved' => ! in_array($resolvedModel, ['TIME_ONLY', 'DATA_UNLIMITED'], true),
            'effective_from_utc' => $now->copy()->subDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function createPromoBudget(
        string $name,
        string $totalAmount = '1000.0000',
        string $sponsorType = 'PLATFORM',
        ?int $sponsorPartnerId = null,
    ): int {
        $now = Carbon::now('UTC');

        return DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => $sponsorType,
            'sponsor_partner_id' => $sponsorPartnerId,
            'name' => $name,
            'total_budget_amount' => $totalAmount,
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Reusable multi-network partner topology (1 partner, 2 networks, 2 routers: V7 WireGuard + V6 IKEv2).
     * Aligns with Step 07.7 / v3.0 Ch. 34-39, 45-46 synthetic multi-network fixture requirements.
     *
     * @return array{partner_id: int, primary_network_id: int, secondary_network_id: int, v7_router_id: int, v6_router_id: int}
     */
    public static function createMultiNetworkPartnerTopology(string $suffix, string $currency = 'YER'): array
    {
        $partnerId = self::createPartner($suffix, $currency);
        $primaryNetworkId = self::createNetwork($partnerId, "NET-{$suffix}-A");
        $secondaryNetworkId = self::createNetwork($partnerId, "NET-{$suffix}-B");
        $v7RouterId = self::createRouter($partnerId, $primaryNetworkId, "NAS-{$suffix}-V7", '10.10.10.11', 'V7');
        $v6RouterId = self::createRouter($partnerId, $secondaryNetworkId, "NAS-{$suffix}-V6", '10.10.10.12', 'V6');

        return [
            'partner_id' => $partnerId,
            'primary_network_id' => $primaryNetworkId,
            'secondary_network_id' => $secondaryNetworkId,
            'v7_router_id' => $v7RouterId,
            'v6_router_id' => $v6RouterId,
        ];
    }
}
