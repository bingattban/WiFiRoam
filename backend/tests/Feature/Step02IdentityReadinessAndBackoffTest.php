<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\IdentityReadiness;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class Step02IdentityReadinessAndBackoffTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_r004_staged_flags_default_off_and_rollout_checklist_reports_prerequisites(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertFalse((bool) config('wifi_roam.require_username_transition'));
        $this->assertFalse((bool) config('wifi_roam.require_identity_readiness'));

        User::factory()->create(['username' => null, 'email' => 'legacy.check@wifi-roam.test']);

        $before = IdentityReadiness::rolloutChecklist();
        $this->assertFalse($before['username_transition_enabled']);
        $this->assertFalse($before['identity_readiness_enabled']);
        $this->assertFalse($before['smtp_encrypted_configured']);
        $this->assertNull($before['published_legal_version_id']);
        $this->assertSame(1, $before['legacy_users_without_username_count']);
        $this->assertFalse($before['ready_for_production_activation']);

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.wifi-roam.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@wifi-roam.test',
        ]);
        $publisher = User::factory()->create(['username' => 'admin.publisher']);
        $legalId = $this->publishLegalVersion((int) $publisher->id, 'v1.0');

        $after = IdentityReadiness::rolloutChecklist();
        $this->assertTrue($after['smtp_encrypted_configured']);
        $this->assertSame($legalId, $after['published_legal_version_id']);
        $this->assertTrue($after['ready_for_production_activation']);
    }

    public function test_r004_fail_closed_gate_blocks_customer_without_published_terms_without_breaking_admin_and_preserves_legacy_wallet(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'wifi_roam.require_username_transition' => true,
            'wifi_roam.require_identity_readiness' => true,
            'wifi_roam.enforce_privileged_mfa' => true,
        ]);

        // Super admin with verified email & MFA is NOT blocked when no legal terms exist yet
        $totp = app(TotpMfaService::class);
        $adminSecret = $totp->generateSecret();
        $admin = User::factory()->create([
            'username' => 'root.admin',
            'email' => 'root.admin@wifi-roam.test',
            'email_verified_at' => now('UTC'),
            'password' => Hash::make('AdminStrong#2026'),
            'status' => 'ACTIVE',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($adminSecret),
        ]);
        $this->assignRole($admin, 'super_admin');

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'username' => 'root.admin',
            'password' => 'AdminStrong#2026',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertOk();
        $this->assertFalse($adminLogin->json('data.user.identity_readiness.terms_required'));
        $this->withToken((string) $adminLogin->json('data.token'))
            ->getJson('/api/v1/admin/roles')
            ->assertOk();

        // Legacy customer (no username, verified email, existing wallet balance)
        $legacyCustomer = User::factory()->create([
            'username' => null,
            'email' => 'legacy.cust@wifi-roam.test',
            'email_verified_at' => now('UTC'),
            'password' => Hash::make('CustomerPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $this->assignRole($legacyCustomer, 'customer_account');
        DB::table('customer_wallets')->insert([
            'user_id' => $legacyCustomer->id,
            'currency_code' => 'YER',
            'balance' => '2500.0000',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Legacy email login requires username setup
        $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy.cust@wifi-roam.test',
            'password' => 'CustomerPass#2026',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'USERNAME_SETUP_REQUIRED');

        // Completing username transition preserves user_id, role, and wallet balance
        $transition = $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy.cust@wifi-roam.test',
            'password' => 'CustomerPass#2026',
            'new_username' => 'legacy.migrated',
        ])->assertOk();
        $this->assertSame($legacyCustomer->id, (int) $transition->json('data.user.id'));
        $this->assertSame('legacy.migrated', $transition->json('data.user.username'));
        $this->assertDatabaseHas('customer_wallets', [
            'user_id' => $legacyCustomer->id,
            'balance' => '2500.0000',
        ]);

        // Email login is now permanently disabled for the migrated account
        $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy.cust@wifi-roam.test',
            'password' => 'CustomerPass#2026',
        ])->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        // Customer is fail-closed blocked while no legal terms are published
        $customerToken = (string) $transition->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)
            ->getJson('/api/v1/customer/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'IDENTITY_READINESS_REQUIRED');

        // New registration without username is rejected when transition gate is enabled
        $v1 = $this->publishLegalVersion((int) $admin->id, 'v1');
        $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'No Username User',
            'email' => 'nousername@wifi-roam.test',
            'phone' => '770112233',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
            'terms_version_id' => $v1,
            'accepted_terms' => true,
        ])->assertUnprocessable();

        // Once customer accepts v1, wallet is accessible; publishing v2 re-gates immediately
        $this->withToken($customerToken)
            ->postJson('/api/v1/auth/legal/accept', ['terms_version_id' => $v1, 'accepted_terms' => true])
            ->assertOk();
        $this->withToken($customerToken)
            ->getJson('/api/v1/customer/wallet')
            ->assertOk();

        $this->publishLegalVersion((int) $admin->id, 'v2');
        $this->withToken($customerToken)
            ->getJson('/api/v1/customer/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'IDENTITY_READINESS_REQUIRED');
    }

    public function test_r005_progressive_bounded_backoff_cgnat_safety_anti_enumeration_and_counter_reset(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'UTC'));

        $totp = app(TotpMfaService::class);
        $mfaSecret = $totp->generateSecret();

        $victim = User::factory()->create([
            'username' => 'victim.user',
            'email' => 'victim.user@wifi-roam.test',
            'password' => Hash::make('VictimStrong#2026'),
            'status' => 'ACTIVE',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($mfaSecret),
        ]);
        $this->assignRole($victim, 'customer_account');

        $neighbor = User::factory()->create([
            'username' => 'neighbor.user',
            'email' => 'neighbor.user@wifi-roam.test',
            'password' => Hash::make('NeighborStrong#2026'),
            'status' => 'ACTIVE',
        ]);
        $this->assignRole($neighbor, 'customer_account');

        $suspended = User::factory()->create([
            'username' => 'suspended.user',
            'email' => 'suspended.user@wifi-roam.test',
            'password' => Hash::make('SuspendedStrong#2026'),
            'status' => 'SUSPENDED',
        ]);
        $this->assignRole($suspended, 'customer_account');

        $cgnatIp = '100.64.1.10';

        // 1. Anti-enumeration: nonexistent, wrong password on MFA user, wrong password on suspended user all return identical 401
        foreach (['ghost.account', 'victim.user', 'suspended.user'] as $id) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
                ->postJson('/api/v1/auth/login', [
                    'username' => $id,
                    'password' => 'WrongSecret#999',
                ])
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        }

        // 2. Single-IP progressive bounded backoff (threshold = 5 -> 5s, 6 -> 10s)
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
                ->postJson('/api/v1/auth/login', [
                    'username' => 'victim.user',
                    'password' => 'WrongSecret#999',
                ])->assertUnauthorized();
        }

        // 6th attempt immediately blocked with 429 + Retry-After: 5
        $throttled = $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'WrongSecret#999',
            ]);
        $throttled->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After', '5');

        // 3. CGNAT safety: neighbor behind the EXACT same CGNAT IP logs in cleanly with 200 OK
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'neighbor.user',
                'password' => 'NeighborStrong#2026',
            ])->assertOk();

        // Advance 6 seconds -> next failure arms 10s progressive backoff
        Carbon::setTestNow(Carbon::now('UTC')->addSeconds(6));
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'WrongSecret#999',
            ])->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'WrongSecret#999',
            ])->assertStatus(429)->assertHeader('Retry-After', '10');

        // 4. Advance past 10s -> authorized login with valid password + TOTP succeeds and clears pair/identifier counters
        Carbon::setTestNow(Carbon::now('UTC')->addSeconds(11));
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'VictimStrong#2026',
                'totp_code' => $totp->computeCode($mfaSecret),
            ])->assertOk();

        // After reset, a single wrong attempt does NOT immediately re-trigger 429
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'WrongSecret#999',
            ])->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => $cgnatIp])
            ->postJson('/api/v1/auth/login', [
                'username' => 'victim.user',
                'password' => 'WrongSecret#999',
            ])->assertUnauthorized();

        // 5. Distributed multi-IP credential stuffing hits identifier aggregate threshold (10) without permanent DoS lockout
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/v1/auth/login', [
                    'username' => 'distributed.target',
                    'password' => 'WrongSecret#999',
                ])->assertUnauthorized();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/v1/auth/login', [
                'username' => 'distributed.target',
                'password' => 'WrongSecret#999',
            ])->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');

        // 6. Audit logs contain zero plaintext passwords and zero raw identifier PII
        $failedLogs = DB::table('audit_logs')
            ->whereIn('action', ['auth.login_failed', 'auth.login_throttled'])
            ->pluck('metadata_redacted_json')
            ->implode("\n");
        $this->assertStringNotContainsString('WrongSecret#999', $failedLogs);
        $this->assertStringNotContainsString('victim.user', $failedLogs);
        $this->assertStringNotContainsString('distributed.target', $failedLogs);
        $this->assertStringContainsString('identifier_hash', $failedLogs);
    }

    private function assignRole(User $user, string $roleSlug): void
    {
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);
    }

    private function publishLegalVersion(int $publisherId, string $version): int
    {
        return (int) DB::table('public_legal_versions')->insertGetId([
            'version' => $version,
            'terms_ar' => 'شروط الاستخدام '.$version,
            'terms_en' => 'Terms of use '.$version,
            'privacy_ar' => 'سياسة الخصوصية '.$version,
            'privacy_en' => 'Privacy policy '.$version,
            'created_by' => $publisherId,
            'published_by' => $publisherId,
            'published_at' => now('UTC'),
            'approval_reference' => 'STEP02-TEST-'.$version,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }
}
