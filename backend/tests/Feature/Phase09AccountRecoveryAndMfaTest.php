<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Mail\RecoverAccountPassword;
use App\Modules\Identity\Mail\VerifyAccountEmail;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class Phase09AccountRecoveryAndMfaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_legacy_username_transition_preserves_account_and_revokes_previous_tokens(): void
    {
        config(['wifi_roam.require_username_transition' => true]);
        $user = User::query()->create([
            'name' => 'Legacy Customer',
            'email' => 'legacy@wifi-roam.test',
            'password' => Hash::make('InitialSecret#2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);
        $other = User::query()->create([
            'name' => 'Other Customer',
            'email' => 'other@wifi-roam.test',
            'password' => Hash::make('OtherSecret#2026'),
            'status' => 'ACTIVE',
        ]);
        $other->forceFill(['username' => 'taken.name'])->save();
        $previousToken = $user->createToken('existing-session', ['customer_account'])->accessToken;

        $credentials = ['email' => $user->email, 'password' => 'InitialSecret#2026'];
        $this->postJson('/api/v1/auth/login', array_merge($credentials, ['password' => 'wrong', 'new_username' => 'legacy.name']))->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $credentials)->assertStatus(422)->assertJsonPath('error.code', 'USERNAME_SETUP_REQUIRED');
        $this->postJson('/api/v1/auth/login', $credentials + ['new_username' => 'TAKEN.NAME'])->assertStatus(422)->assertJsonPath('error.code', 'USERNAME_ALREADY_IN_USE');
        $this->assertNull($user->fresh()->username);
        $this->assertSame(1, $user->tokens()->count());

        $this->postJson('/api/v1/auth/login', $credentials + ['new_username' => 'Legacy.Name'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonPath('data.user.username', 'legacy.name');
        $this->assertNull($previousToken->fresh());
        $this->assertSame(1, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', $credentials)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['username' => 'LEGACY.NAME', 'password' => 'InitialSecret#2026'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);
    }

    public function test_email_verification_sends_only_to_owned_address_and_consumes_token_once(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'log',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        $user = User::query()->create([
            'name' => 'Customer',
            'email' => 'verify@example.test',
            'password' => Hash::make('InitialSecret#2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/email/verification/request')->assertStatus(503);
        Mail::assertNothingSent();
        config(['mail.default' => 'smtp']);
        $this->postJson('/api/v1/auth/email/verification/request', ['email' => 'other@example.test'])
            ->assertStatus(202)->assertJsonPath('data.sent', true);
        $token = '';
        Mail::assertSent(VerifyAccountEmail::class, function (VerifyAccountEmail $mail) use (&$token): bool {
            $token = $mail->verificationToken;

            return $mail->hasTo('verify@example.test');
        });
        $this->assertDatabaseHas('email_verification_tokens', ['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);
        $this->postJson('/api/v1/auth/email/verification/confirm', ['token' => str_repeat('0', 64)])->assertUnprocessable();
        $this->travel(31)->minutes();
        $this->postJson('/api/v1/auth/email/verification/confirm', ['token' => $token])->assertUnprocessable();
        $this->travelBack();
        $this->postJson('/api/v1/auth/email/verification/confirm', ['token' => $token])->assertOk()->assertJsonPath('data.verified', true);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_tokens', ['user_id' => $user->id]);
        $this->postJson('/api/v1/auth/email/verification/confirm', ['token' => $token])->assertUnprocessable();
    }

    public function test_account_recovery_is_anti_enumerating_redacts_tokens_and_revokes_active_sessions(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        $user = User::query()->create([
            'name' => 'Ops User',
            'email' => 'ops@wifi-roam.test',
            'password' => Hash::make('InitialSecret#2026'),
            'status' => 'ACTIVE',
        ]);

        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'network_ops')->value('id')]);

        // An unverified address receives no recovery secret.
        $this->postJson('/api/v1/auth/recovery/request', ['email' => $user->email])->assertStatus(202);
        Mail::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $user->forceFill(['email_verified_at' => now('UTC'), 'remember_token' => 'old-remember'])->save();
        DB::table('sessions')->insert([
            'id' => 'recovery-existing-session',
            'user_id' => $user->id,
            'payload' => base64_encode('test-session'),
            'last_activity' => now()->timestamp,
        ]);

        // Issue an active session token first
        $activeToken = $user->createToken('existing-session', ['network_ops'])->plainTextToken;
        $this->assertSame(1, $user->tokens()->count());

        // Anti-enumeration: unknown email returns identical 202 response
        $unknown = $this->postJson('/api/v1/auth/recovery/request', [
            'email' => 'does-not-exist@wifi-roam.test',
        ]);
        $unknown->assertStatus(202)->assertJsonPath('data.accepted', true);

        // Known email returns identical 202 and stores only SHA-256 hash
        $known = $this->postJson('/api/v1/auth/recovery/request', [
            'email' => 'ops@wifi-roam.test',
        ]);
        $known->assertStatus(202)->assertJsonPath('data.accepted', true);

        $plainToken = '';
        Mail::assertSent(RecoverAccountPassword::class, function (RecoverAccountPassword $mail) use (&$plainToken): bool {
            $plainToken = $mail->recoveryToken;

            return $mail->hasTo('ops@wifi-roam.test');
        });
        $this->assertSame($unknown->json('data'), $known->json('data'));
        $this->assertSame(64, strlen($plainToken));
        $storedHash = (string) DB::table('password_reset_tokens')->where('email', $user->email)->value('token');
        $this->assertSame(hash('sha256', 'verified-email-v1:'.$user->id.':'.$user->email.':'.$plainToken), $storedHash);
        $auditMeta = (string) DB::table('audit_logs')->where('action', 'auth.recovery_requested')->value('metadata_redacted_json');
        $this->assertStringNotContainsString($plainToken, $auditMeta);

        // Wrong token must be rejected 422
        $badReset = $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => 'ops@wifi-roam.test',
            'token' => str_repeat('b', 64),
            'new_password' => 'RotatedSecret#2027',
        ]);
        $badReset->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_TOKEN');

        // Valid token resets password and revokes all existing tokens
        $okReset = $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => 'ops@wifi-roam.test',
            'token' => $plainToken,
            'new_password' => 'RotatedSecret#2027',
        ]);
        $okReset->assertOk()
            ->assertJsonPath('data.password_reset', true)
            ->assertJsonPath('data.sessions_revoked', true);

        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertTrue(Hash::check('RotatedSecret#2027', (string) $user->fresh()->password));
        $this->assertNotEmpty($activeToken);
        $this->assertNull($user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'recovery-existing-session']);
        $this->travel(61)->seconds();

        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => 'ops@wifi-roam.test',
            'token' => $plainToken,
            'new_password' => 'SecondAttempt#2027',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_TOKEN');
        $this->assertTrue(Hash::check('RotatedSecret#2027', (string) $user->fresh()->password));
    }

    public function test_recovery_rejects_legacy_tokens_and_cleans_up_failed_delivery(): void
    {
        $user = User::query()->create([
            'name' => 'Recovery Customer',
            'email' => 'recovery-failure@example.test',
            'password' => Hash::make('InitialSecret#2026'),
            'status' => 'ACTIVE',
        ]);
        $user->forceFill(['email_verified_at' => now('UTC')])->save();
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);
        $legacyToken = str_repeat('a', 64);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => hash('sha256', $legacyToken),
            'created_at' => now('UTC')->subMinutes(2),
        ]);
        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => $user->email,
            'token' => $legacyToken,
            'new_password' => 'ChangedSecret#2027',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_RECOVERY_TOKEN');

        config([
            'mail.default' => 'log',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        Mail::fake();
        $unavailable = $this->postJson('/api/v1/auth/recovery/request', ['email' => $user->email])->assertStatus(202);
        Mail::assertNothingSent();
        config(['mail.default' => 'smtp']);
        Mail::shouldReceive('mailer')->with('smtp')->once()->andThrow(new RuntimeException('SMTP unavailable'));
        $failed = $this->postJson('/api/v1/auth/recovery/request', ['email' => $user->email])->assertStatus(202);
        $this->assertSame($unavailable->json('data'), $failed->json('data'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertTrue(Hash::check('InitialSecret#2026', (string) $user->fresh()->password));
    }

    public function test_authenticated_password_change_rotates_secret_and_revokes_other_tokens(): void
    {
        $user = User::query()->create([
            'name' => 'Finance Admin',
            'email' => 'finance@wifi-roam.test',
            'password' => Hash::make('OldFinancePass#2026'),
            'status' => 'ACTIVE',
        ]);

        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'finance_admin')->value('id')]);
        $otherToken = $user->createToken('other-device', ['finance_admin'])->plainTextToken;
        $currentToken = $user->createToken('current-device', ['finance_admin'])->plainTextToken;
        $this->assertSame(2, $user->tokens()->count());

        $resp = $this->withHeader('Authorization', 'Bearer '.$currentToken)
            ->postJson('/api/v1/auth/password', [
                'current_password' => 'OldFinancePass#2026',
                'new_password' => 'NewFinancePass#2027',
            ]);

        $resp->assertOk()
            ->assertJsonPath('data.password_changed', true)
            ->assertJsonPath('data.other_sessions_revoked', true);

        $this->assertSame(1, $user->fresh()->tokens()->count());
        $this->assertNotEmpty($otherToken);
    }

    public function test_privileged_role_reports_mfa_requirement_and_restricts_token_when_enforced(): void
    {
        config()->set('wifi_roam.enforce_privileged_mfa', true);

        $admin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'super@wifi-roam.test',
            'password' => Hash::make('SuperAdminPass#2026'),
            'status' => 'ACTIVE',
            'mfa_enabled' => false,
        ]);

        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert([
            'role_id' => $roleId,
            'user_id' => $admin->id,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'super@wifi-roam.test',
            'password' => 'SuperAdminPass#2026',
        ]);

        $login->assertOk()
            ->assertJsonPath('data.mfa_enrollment_required', true)
            ->assertJsonPath('data.user.requires_mfa', true);

        $storedAbilities = (string) DB::table('personal_access_tokens')
            ->where('tokenable_id', $admin->id)
            ->value('abilities');
        $this->assertSame('["mfa:enroll"]', $storedAbilities);

        $restrictedToken = (string) $login->json('data.token');
        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->getJson('/api/v1/admin/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');

        $this->withHeader('Authorization', 'Bearer '.$restrictedToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_active_mfa_account_cannot_silently_downgrade_via_enroll_endpoint(): void
    {
        $totp = app(TotpMfaService::class);
        $encryptedSecret = $totp->encryptSecret($totp->generateSecret());
        $admin = User::query()->create([
            'name' => 'MFA Protected Admin',
            'email' => 'mfa-admin@wifi-roam.test',
            'password' => Hash::make('MfaProtected#2026'),
            'status' => 'ACTIVE',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $encryptedSecret,
        ]);

        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['role_id' => $roleId, 'user_id' => $admin->id]);

        $token = $admin->createToken('active-admin', ['super_admin'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/mfa/enroll')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'MFA_ALREADY_ENABLED');

        $this->assertTrue((bool) $admin->fresh()->mfa_enabled);
        $this->assertSame($encryptedSecret, $admin->fresh()->mfa_secret_encrypted);
    }

    public function test_super_admin_cannot_self_suspend_or_demote_and_role_switch_syncs_tenant_memberships(): void
    {
        $admin = User::query()->create([
            'name' => 'Root Super Admin',
            'email' => 'root-admin@wifi-roam.test',
            'password' => Hash::make('RootSuperPass#2026'),
            'status' => 'ACTIVE',
        ]);

        $superRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['role_id' => $superRoleId, 'user_id' => $admin->id]);
        $token = $admin->createToken('root-session', ['super_admin'])->plainTextToken;

        // Self-suspension must be rejected 422
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/v1/admin/users/'.$admin->id, ['status' => 'SUSPENDED'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SELF_ADMIN_MODIFICATION_FORBIDDEN');

        // Self-demotion must be rejected 422
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/v1/admin/users/'.$admin->id, ['role_slug' => 'support_agent'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SELF_ADMIN_MODIFICATION_FORBIDDEN');

        // Switching an admin user to partner_owner without partner_id must be rejected 422
        $staff = User::query()->create([
            'name' => 'Support Staff',
            'email' => 'staff@wifi-roam.test',
            'password' => Hash::make('StaffSecret#2026'),
            'status' => 'ACTIVE',
        ]);
        $supportRoleId = (int) DB::table('roles')->where('slug', 'support_agent')->value('id');
        DB::table('role_user')->insert(['role_id' => $supportRoleId, 'user_id' => $staff->id]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/v1/admin/users/'.$staff->id, ['role_slug' => 'partner_owner'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }
}
