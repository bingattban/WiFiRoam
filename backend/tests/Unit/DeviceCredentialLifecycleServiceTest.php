<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Routers\Services\DeviceCredentialLifecycleService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class DeviceCredentialLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    private function seedRouterTopology(string $partnerStatus = 'ACTIVE', string $networkStatus = 'ACTIVE'): array
    {
        $now = now('UTC');
        $partnerId = SyntheticRoamingFixtures::createPartner('CRED-1');
        DB::table('partners')->where('id', $partnerId)->update(['status' => $partnerStatus]);

        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => 'NET-CRED-1',
            'name' => 'Credential Test Network',
            'status' => $networkStatus,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $routerId = DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-CRED-1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'nas_vpn_ip' => '10.250.1.10',
            'radius_secret_encrypted' => Crypt::encryptString('initial-secret-1234567890'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('vpn_tunnels')->insert([
            'router_id' => $routerId,
            'tunnel_subnet_ip' => '10.250.1.10',
            'status' => 'PROVISIONED',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$partnerId, $networkId, $routerId];
    }

    public function test_rotate_queries_networks_table_via_network_id_and_rotates_secret(): void
    {
        [, , $routerId] = $this->seedRouterTopology();
        $service = $this->app->make(DeviceCredentialLifecycleService::class);
        $actor = User::factory()->create();

        $before = (string) DB::table('routers')->where('id', $routerId)->value('radius_secret_encrypted');
        $result = $service->rotate($routerId, (int) $actor->id, 'SUPER_ADMIN', null, 'SCHEDULED_ROTATION');

        $after = (string) DB::table('routers')->where('id', $routerId)->value('radius_secret_encrypted');
        $this->assertSame($routerId, $result['router_id']);
        $this->assertSame('PENDING_RECONCILIATION', $result['reconciliation_state']);
        $this->assertFalse($result['runtime_verified']);
        $this->assertNotSame($before, $after);
        $this->assertTrue((bool) DB::table('vpn_tunnels')->where('router_id', $routerId)->value('credential_reconciliation_pending'));
        $this->assertNull(DB::table('vpn_tunnels')->where('router_id', $routerId)->value('peer_generation_sha256'));
    }

    public function test_rotate_throws_domain_exception_instead_of_type_error_when_parent_network_missing(): void
    {
        [, $networkId, $routerId] = $this->seedRouterTopology();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('networks')->where('id', $networkId)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $service = $this->app->make(DeviceCredentialLifecycleService::class);
        $actor = User::factory()->create();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Router parent partner or network record not found.');
        $service->rotate($routerId, (int) $actor->id, 'SUPER_ADMIN', null, 'SCHEDULED_ROTATION');
    }

    public function test_revoke_succeeds_even_when_parent_network_is_inactive_or_archived(): void
    {
        [, , $routerId] = $this->seedRouterTopology('ACTIVE', 'SUSPENDED');
        $service = $this->app->make(DeviceCredentialLifecycleService::class);
        $actor = User::factory()->create();

        $result = $service->revoke($routerId, (int) $actor->id, 'SUPER_ADMIN', 'DEVICE_COMPROMISED');

        $this->assertSame('REVOKED', $result['status']);
        $this->assertSame('REVOKED', $result['vpn_status']);
        $this->assertSame('REVOKED_PENDING_RUNTIME', $result['reconciliation_state']);
        $this->assertSame('REVOKED', DB::table('routers')->where('id', $routerId)->value('status'));
    }
}
