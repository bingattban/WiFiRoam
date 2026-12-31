<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\RadiusGateway\Services\MikrotikAttributeMapper;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class RadiusGatewayAndMikrotikMappingTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'test_radius_gateway_p15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    /**
     * Steps 15.2 & 15.3: Three guest credential modes work without signup; invalid, unknown NAS,
     * unfunded, expired, and competing vouchers are rejected; 10 GB + time + speed map cleanly for v6 and v7.
     */
    public function test_three_guest_modes_access_accept_reject_and_10gb_mikrotik_v6_v7_attribute_mapping(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('R15-1');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-R15-1');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-r15-v7', '10.99.25.1', 'V7');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-r15-v6', '10.99.25.2', 'V6');

        $generator = app(VoucherGeneratorService::class);

        // 1. CODE_ONLY (10 GB decimal) on RouterOS V7
        $vCodeOnly = SyntheticRoamingFixtures::createPackageVariant('PKG-R15-CO', 'CODE_ONLY', 10_000_000_000, 7200, 86400);
        $coVoucher = $generator->generateBatch($vCodeOnly, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v7',
                'username' => $coVoucher['username'],
                'password' => '',
                'acct_session_id' => 'r15-co-1',
            ])
            ->assertOk()
            ->assertJsonPath('control:Auth-Type', 'Accept')
            ->assertJsonPath('reply:Mikrotik-Total-Limit-Gigawords', 2)
            ->assertJsonPath('reply:Mikrotik-Total-Limit', 1_410_065_408)
            ->assertJsonPath('reply:Session-Timeout', 7200)
            ->assertJsonStructure(['reply:Mikrotik-Rate-Limit', 'reply:Class']);

        // Competing session for same voucher on V6 router MUST reject
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v6',
                'username' => $coVoucher['username'],
                'password' => '',
                'acct_session_id' => 'r15-co-compete',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'GLOBAL_SINGLE_SESSION_CONFLICT');

        // 2. EQUAL_CREDENTIALS on RouterOS V6
        $vEqual = SyntheticRoamingFixtures::createPackageVariant('PKG-R15-EQ', 'EQUAL_CREDENTIALS', 10_000_000_000, 3600, 86400);
        $eqVoucher = $generator->generateBatch($vEqual, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v6',
                'username' => $eqVoucher['username'],
                'password' => $eqVoucher['username'],
                'acct_session_id' => 'r15-eq-1',
            ])
            ->assertOk()
            ->assertJsonPath('control:Auth-Type', 'Accept')
            ->assertJsonPath('reply:Mikrotik-Total-Limit-Gigawords', 2)
            ->assertJsonPath('reply:Mikrotik-Total-Limit', 1_410_065_408)
            ->assertJsonPath('reply:Session-Timeout', 3600);

        // 3. DISTINCT_CREDENTIALS: wrong password rejects, valid password accepts
        $vDist = SyntheticRoamingFixtures::createPackageVariant('PKG-R15-DS', 'DISTINCT_CREDENTIALS', 500_000_000, 1800, 86400);
        $dsVoucher = $generator->generateBatch($vDist, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v7',
                'username' => $dsVoucher['username'],
                'password' => 'WRONG-PASS',
                'acct_session_id' => 'r15-ds-bad',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'INVALID_CREDENTIALS');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v7',
                'username' => $dsVoucher['username'],
                'password' => $dsVoucher['password'],
                'acct_session_id' => 'r15-ds-ok',
            ])
            ->assertOk()
            ->assertJsonPath('control:Auth-Type', 'Accept')
            ->assertJsonPath('reply:Mikrotik-Total-Limit', 500_000_000)
            ->assertJsonPath('reply:Mikrotik-Total-Limit-Gigawords', 0);

        // 4. Unknown NAS, unsold/unfunded voucher, and expired voucher are rejected
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-unknown-999',
                'username' => $dsVoucher['username'],
                'password' => $dsVoucher['password'],
                'acct_session_id' => 'r15-unk',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'UNKNOWN_OR_INACTIVE_NAS');

        $unsoldVoucher = $generator->generateBatch($vEqual, 1, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'][0];
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v7',
                'username' => $unsoldVoucher['username'],
                'password' => $unsoldVoucher['username'],
                'acct_session_id' => 'r15-unsold',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'VOUCHER_NOT_ELIGIBLE_GENERATED');

        $expiredVoucher = $generator->generateBatch($vEqual, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        DB::table('vouchers')->where('id', $expiredVoucher['id'])->update([
            'expires_at_utc' => now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
        ]);
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-v7',
                'username' => $expiredVoucher['username'],
                'password' => $expiredVoucher['username'],
                'acct_session_id' => 'r15-exp',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'VOUCHER_EXPIRED');

        // 5. MikrotikAttributeMapper capability state & unsupported generation guard
        $mapper = app(MikrotikAttributeMapper::class);
        $cap = $mapper->capabilityState('V7');
        $this->assertTrue($cap['supports_64bit_gigawords']);
        $this->assertFalse($cap['physical_hardware_verified']);

        try {
            $mapper->mapGrant('V5', 1_000_000, 600, 1024, 2048, 'cls');
            $this->fail('Expected DomainException for unsupported RouterOS V5.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Unsupported RouterOS generation', $e->getMessage());
        }
    }

    public function test_strict_pap_wire_contract_accepts_valid_pap_and_rejects_unsupported_authentication(): void
    {
        config()->set('wifi_roam.radius.require_pap_only', true);
        $partner = SyntheticRoamingFixtures::createPartner('PAP');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'PAP-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'pap-nas', '10.250.9.11');
        $version = SyntheticRoamingFixtures::createPackageVariant('PAP-PKG', 'EQUAL_CREDENTIALS');
        $voucher = app(VoucherGeneratorService::class)->generateBatch($version, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        $payload = [
            'nas_id' => 'pap-nas',
            'nas_src_ip' => '10.250.9.11',
            'username' => $voucher['username'],
            'password' => $voucher['username'],
            'acct_session_id' => 'pap-001',
        ];
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken);
        foreach ([[], ['auth_method' => 'CHAP'], ['auth_method' => 'MSCHAP'], ['auth_method' => 'EAP'],
            ['auth_method' => 'PAP', 'mschap_present' => true], ['auth_method' => ['PAP']]] as $invalid) {
            $this->postJson('/api/internal/radius/authorize', array_merge($payload, $invalid))
                ->assertUnauthorized()->assertJsonPath('Reply-Message', 'UNSUPPORTED_AUTH_METHOD_PAP_ONLY');
        }
        $this->postJson('/api/internal/radius/authorize', $payload + ['auth_method' => 'PAP'])
            ->assertOk()->assertJsonPath('control:Auth-Type', 'Accept');
    }

    /**
     * File 007 (Steps 15.1, 15.6, 15.8): Strict nas_src_ip validation prevents omitting or spoofing
     * VPN tunnel source IP on both authorize and accounting endpoints.
     */
    public function test_strict_nas_source_ip_enforcement_and_spoofing_rejection_on_authorize_and_accounting(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('R15-SRC');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-R15-SRC');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-r15-strict', '10.250.9.10', 'V7');

        $generator = app(VoucherGeneratorService::class);
        $variant = SyntheticRoamingFixtures::createPackageVariant('PKG-R15-SRC', 'EQUAL_CREDENTIALS', 1_000_000_000, 3600, 86400);
        $voucher = $generator->generateBatch($variant, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        config()->set('wifi_roam.radius.require_nas_source_ip', true);

        // Missing nas_src_ip fails closed on authorize and accounting
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-strict',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'r15-src-missing',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'NAS_SOURCE_IP_REQUIRED');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-r15-strict',
                'acct_session_id' => 'r15-src-missing',
                'status_type' => 'Start',
            ])
            ->assertStatus(422)
            ->assertJsonPath('anomaly_flag', 'NAS_SOURCE_IP_REQUIRED');

        // Malformed nas_src_ip fails closed
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-strict',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'r15-src-bad',
                'nas_src_ip' => 'not-an-ip',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'INVALID_NAS_SOURCE_IP');

        // Spoofed VPN source IP rejected with NAS_IDENTITY_MISMATCH
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-strict',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'r15-src-spoof',
                'nas_src_ip' => '10.250.9.99',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'NAS_IDENTITY_MISMATCH');

        // Matching authenticated VPN source IP succeeds
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r15-strict',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'r15-src-ok',
                'nas_src_ip' => '10.250.9.10',
            ])
            ->assertOk()
            ->assertJsonPath('control:Auth-Type', 'Accept');
    }

    public function test_interim_interval_cannot_be_overridden_by_configuration(): void
    {
        config()->set('wifi_roam.radius.interim_update_seconds', 60);
        $mapper = app(MikrotikAttributeMapper::class);
        foreach (['V6', 'V7'] as $generation) {
            $attributes = $mapper->mapGrant($generation, 1_000_000, 3600, 1024, 2048, 'class-test');
            $this->assertSame(300, $attributes['Acct-Interim-Interval']);
            $this->assertSame(300, $mapper->capabilityState($generation)['interim_update_seconds']);
        }
    }
}
