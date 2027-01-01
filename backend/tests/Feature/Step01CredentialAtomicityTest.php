<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\AccountCredentialMutationService;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class Step01CredentialAtomicityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_r001_password_change_atomically_revokes_sessions_tokens_reset_and_reviews_while_preserving_mfa(): void
    {
        $totp = app(TotpMfaService::class);
        $secret = $totp->generateSecret();
        $encryptedSecret = $totp->encryptSecret($secret);

        $user = $this->createUserWithRole('finance_admin', 'r001-atomic@wifi-roam.test', [
            'password' => Hash::make('OldFinancePass#2026'),
            'email_verified_at' => now('UTC'),
            'remember_token' => 'old-remember-token',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $encryptedSecret,
        ]);

        $otherToken = $user->createToken('other-device', ['finance_admin'])->plainTextToken;
        $currentToken = $user->createToken('current-device', ['finance_admin'])->plainTextToken;

        DB::table('sessions')->insert([
            'id' => 'r001-db-session',
            'user_id' => $user->id,
            'payload' => base64_encode('session-data'),
            'last_activity' => now()->timestamp,
        ]);

        $plainRecoveryToken = str_repeat('c', 64);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => app(AccountCredentialMutationService::class)->recoveryHash($user, $plainRecoveryToken),
            'created_at' => now('UTC'),
        ]);

        $reviewId = (string) Str::uuid();
        DB::table('account_recovery_reviews')->insert([
            'id' => $reviewId,
            'user_id' => $user->id,
            'claim_digest' => hash('sha256', str_repeat('d', 64)),
            'identity_digest' => str_repeat('e', 64),
            'status' => 'APPROVED',
            'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$currentToken)
            ->postJson('/api/v1/auth/password', [
                'current_password' => 'OldFinancePass#2026',
                'new_password' => 'NewFinancePass#2027',
            ])
            ->assertOk()
            ->assertJsonPath('data.password_changed', true)
            ->assertJsonPath('data.other_sessions_revoked', true);

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('NewFinancePass#2027', (string) $fresh->password));
        $this->assertNull($fresh->remember_token);
        $this->assertTrue((bool) $fresh->mfa_enabled);
        $this->assertSame($encryptedSecret, $fresh->mfa_secret_encrypted);
        $this->assertSame(1, $fresh->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'r001-db-session']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertSame('REVOKED', DB::table('account_recovery_reviews')->where('id', $reviewId)->value('status'));

        // Old recovery token issued before password change must be rejected.
        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => $user->email,
            'token' => $plainRecoveryToken,
            'new_password' => 'HijackPass#2028',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_TOKEN');

        // Other device token must no longer authenticate.
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();

        // Current device token remains valid.
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$currentToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_r001_rollback_preserves_account_and_password_without_partial_state(): void
    {
        $user = $this->createUserWithRole('customer_account', 'r001-rollback@wifi-roam.test', [
            'password' => Hash::make('StablePass#2026'),
        ]);
        $user->forceFill(['remember_token' => 'keep-remember'])->save();
        $token = $user->createToken('active-session', ['customer_account']);

        try {
            DB::transaction(function () use ($user, $token): void {
                app(AccountCredentialMutationService::class)->applyPasswordMutation(
                    target: $user,
                    newPassword: 'RolledBackPass#2027',
                    preserveTokenId: (int) $token->accessToken->getKey(),
                );
                throw new RuntimeException('Simulated post-mutation failure');
            });
            $this->fail('Expected transaction rollback exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated post-mutation failure', $e->getMessage());
        }

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('StablePass#2026', (string) $fresh->password));
        $this->assertSame('keep-remember', $fresh->remember_token);
        $this->assertSame(1, $fresh->tokens()->count());
    }

    public function test_r002_malformed_or_missing_mfa_secret_fails_closed_even_when_flags_disabled(): void
    {
        config([
            'wifi_roam.require_username_transition' => false,
            'wifi_roam.enforce_privileged_mfa' => false,
        ]);

        $missingSecretUser = $this->createUserWithRole('super_admin', 'r002-missing@wifi-roam.test', [
            'password' => Hash::make('AdminPass#2026'),
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => null,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $missingSecretUser->email,
            'password' => 'AdminPass#2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_CONFIGURATION_INVALID');

        $corruptSecretUser = $this->createUserWithRole('super_admin', 'r002-corrupt@wifi-roam.test', [
            'password' => Hash::make('AdminPass#2026'),
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => 'not-valid-ciphertext',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $corruptSecretUser->email,
            'password' => 'AdminPass#2026',
            'totp_code' => '123456',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_CONFIGURATION_INVALID');
    }

    public function test_r002_mfa_enrollment_challenge_binding_expiry_and_restricted_token_revocation(): void
    {
        config(['wifi_roam.enforce_privileged_mfa' => true]);

        $admin = $this->createUserWithRole('super_admin', 'r002-enroll@wifi-roam.test', [
            'password' => Hash::make('SuperAdminPass#2026'),
            'mfa_enabled' => false,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'SuperAdminPass#2026',
        ])->assertOk();

        $restrictedToken = (string) $login->json('data.token');

        // Restricted token cannot access protected admin APIs.
        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->getJson('/api/v1/admin/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');

        // Enroll MFA using restricted token.
        $enroll = $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/v1/auth/mfa/enroll')
            ->assertOk();

        $secret = (string) $enroll->json('data.provisioning_secret');
        $challengeId = (string) $enroll->json('data.challenge_id');
        $this->assertNotEmpty($secret);
        $this->assertNotEmpty($challengeId);

        // Audit metadata must never store the raw provisioning secret.
        $enrollAudit = (string) DB::table('audit_logs')
            ->where('action', 'auth.mfa_enrolled')
            ->value('metadata_redacted_json');
        $this->assertStringNotContainsString($secret, $enrollAudit);

        // Mismatched challenge_id is rejected.
        $totp = app(TotpMfaService::class);
        $validCode = $totp->computeCode($secret);

        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => $validCode,
                'challenge_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MFA_CHALLENGE_MISMATCH');

        // Expired challenge is rejected.
        $this->travel(16)->minutes();
        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => $totp->computeCode($secret),
                'challenge_id' => $challengeId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MFA_CHALLENGE_EXPIRED');
        $this->travelBack();

        // Valid confirmation enables MFA and revokes the restricted token.
        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => $totp->computeCode($secret),
                'challenge_id' => $challengeId,
            ])
            ->assertOk()
            ->assertJsonPath('data.mfa_enabled', true)
            ->assertJsonPath('data.relogin_required', true);

        $this->assertTrue((bool) $admin->fresh()->mfa_enabled);
        $this->assertSame(0, $admin->fresh()->tokens()->count());

        // Subsequent login without TOTP is rejected; with TOTP succeeds.
        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'SuperAdminPass#2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_REQUIRED');

        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'SuperAdminPass#2026',
            'totp_code' => $totp->computeCode($secret),
        ])->assertOk()->assertJsonPath('data.user.mfa_enabled', true);
    }

    public function test_full_tokens_before_mfa_policy_activation_cannot_use_normal_admin_apis(): void
    {
        config(['wifi_roam.enforce_privileged_mfa' => false, 'wifi_roam.require_username_transition' => false]);
        $admin = $this->createUserWithRole('super_admin', 'legacy-full-token@wifi-roam.test', [
            'mfa_enabled' => false,
        ]);
        $legacyToken = $admin->createToken('legacy-admin', ['super_admin'])->plainTextToken;

        $this->withToken($legacyToken)->getJson('/api/v1/admin/users')->assertOk();
        auth()->forgetGuards();
        config(['wifi_roam.enforce_privileged_mfa' => true]);
        $this->withToken($legacyToken)->getJson('/api/v1/admin/users')
            ->assertForbidden()->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        $this->assertSame(0, $admin->tokens()->count());
        auth()->forgetGuards();
        $this->withToken($legacyToken)->getJson('/api/v1/admin/users')->assertUnauthorized();

        $totp = app(TotpMfaService::class);
        $admin->forceFill([
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret()),
        ])->save();
        $verifiedToken = $admin->createToken('verified-admin', ['super_admin'])->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($verifiedToken)->getJson('/api/v1/admin/users')->assertOk();
    }

    public function test_membership_only_owner_requires_mfa_and_legacy_token_cannot_bypass_enrollment(): void
    {
        config(['wifi_roam.enforce_privileged_mfa' => true]);
        $owner = User::factory()->create(['status' => 'ACTIVE', 'mfa_enabled' => false]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $owner->id,
            'partner_id' => 101,
            'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->assertTrue($owner->requiresMfa());
        $token = $owner->createToken('legacy-owner', ['basic'])->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/partners/101/summary')
            ->assertForbidden()->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        $this->assertSame(0, $owner->tokens()->count());
    }

    public function test_r003_prometheus_metrics_enforces_scrape_separation_mfa_readiness_and_roles(): void
    {
        config([
            'wifi_roam.metrics_scrape_token' => 'dedicated-scrape-secret-r003',
            'wifi_roam.enforce_privileged_mfa' => true,
            'wifi_roam.require_identity_readiness' => false,
        ]);

        // 1. Restricted ['mfa:enroll'] token must be blocked with zero operational data.
        $pendingAdmin = $this->createUserWithRole('super_admin', 'r003-pending@wifi-roam.test', [
            'password' => Hash::make('AdminPass#2026'),
            'mfa_enabled' => false,
        ]);
        $restrictedToken = $pendingAdmin->createToken('mfa-enroll', ['mfa:enroll'])->plainTextToken;

        $restrictedResp = $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        $this->assertStringNotContainsString('wifi_roam_database_up', (string) $restrictedResp->getContent());

        // 2. Legacy privileged token (full role ability, but MFA not yet enabled while enforced) must be blocked.
        auth()->forgetGuards();
        $legacyPendingToken = $pendingAdmin->createToken('legacy-admin', ['super_admin'])->plainTextToken;
        $legacyResp = $this->withHeader('Authorization', 'Bearer '.$legacyPendingToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        $this->assertStringNotContainsString('wifi_roam_database_up', (string) $legacyResp->getContent());

        // 3. Customer and partner tokens must be rejected with 403 and zero operational data.
        $customer = $this->createUserWithRole('customer_account', 'r003-cust@wifi-roam.test');
        $customerToken = $customer->createToken('cust', ['customer_account'])->plainTextToken;
        auth()->forgetGuards();
        $custResp = $this->withHeader('Authorization', 'Bearer '.$customerToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_MONITORING_ACCESS');
        $this->assertStringNotContainsString('wifi_roam_database_up', (string) $custResp->getContent());

        $partner = $this->createUserWithRole('partner_owner', 'r003-partner@wifi-roam.test');
        $partnerToken = $partner->createToken('partner', ['partner_owner'])->plainTextToken;
        auth()->forgetGuards();
        $partnerResp = $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_MONITORING_ACCESS');
        $this->assertStringNotContainsString('wifi_roam_database_up', (string) $partnerResp->getContent());

        // 4. Identity readiness gate applies to human admin tokens when enforced.
        config(['wifi_roam.require_identity_readiness' => true]);
        $totp = app(TotpMfaService::class);
        $mfaAdmin = $this->createUserWithRole('network_ops', 'r003-ops@wifi-roam.test', [
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret()),
            'email_verified_at' => null,
        ]);
        $opsToken = $mfaAdmin->createToken('ops', ['network_ops'])->plainTextToken;
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$opsToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'IDENTITY_READINESS_REQUIRED');

        // 5. Wrong X-Metrics-Scrape-Token is rejected even if a valid human bearer is also attached.
        auth()->forgetGuards();
        $this->withHeaders([
            'X-Metrics-Scrape-Token' => 'wrong-scrape-token',
            'Authorization' => 'Bearer '.$opsToken,
        ])
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_METRICS_SCRAPE');

        // 6. Dedicated scrape token succeeds via both X-Metrics-Scrape-Token and Bearer (prometheus.yml contract).
        auth()->forgetGuards();
        $this->withHeader('X-Metrics-Scrape-Token', 'dedicated-scrape-secret-r003')
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertOk()
            ->assertSee('wifi_roam_database_up 1', false);

        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer dedicated-scrape-secret-r003')
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertOk()
            ->assertSee('wifi_roam_database_up 1', false);

        // 6b. Verified, MFA-enabled, identity-ready network_ops human bearer succeeds.
        $mfaAdmin->forceFill(['email_verified_at' => now('UTC')])->save();
        config(['wifi_roam.require_identity_readiness' => false]);
        auth()->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$opsToken)
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertOk()
            ->assertSee('wifi_roam_database_up 1', false);

        // 7. Public readiness probe remains unaffected.
        $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok');
    }

    public function test_mfa_confirm_enforces_progressive_lockout_after_repeated_invalid_codes(): void
    {
        Cache::flush();
        $user = $this->createUserWithRole('super_admin', 'mfa-lockout@wifi-roam.test');
        $enroll = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/mfa/enroll')
            ->assertOk();
        $challengeId = (string) $enroll->json('data.challenge_id');
        $validCode = app(TotpMfaService::class)->computeCode((string) $enroll->json('data.provisioning_secret'));
        $invalidCode = $validCode === '000000' ? '999999' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/auth/mfa/confirm', [
                    'totp_code' => $invalidCode,
                    'challenge_id' => $challengeId,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'INVALID_MFA_CODE');
        }

        $throttled = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => $invalidCode,
                'challenge_id' => $challengeId,
            ]);

        $throttled->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createUserWithRole(string $roleSlug, string $email, array $overrides = []): User
    {
        $user = User::query()->create(array_merge([
            'name' => 'User '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ], $overrides));

        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
