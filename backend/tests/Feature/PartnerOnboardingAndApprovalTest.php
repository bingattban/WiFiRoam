<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Contracts\EmailOtpGatewayInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class PartnerOnboardingAndApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_network_owner_registration_requires_password_policy_email_otp_and_admin_approval_before_login(): void
    {
        $capturedOtp = null;
        $this->app->instance(EmailOtpGatewayInterface::class, new class($capturedOtp) implements EmailOtpGatewayInterface
        {
            public function __construct(private ?string &$otpRef) {}

            public function isLiveDeliveryConfigured(): bool
            {
                return true;
            }

            public function sendOtp(string $email, string $otpCode, string $locale = 'ar'): array
            {
                $this->otpRef = $otpCode;

                return ['delivered' => true, 'channel' => 'email_smtp', 'provider_reference' => 'mail-test-1'];
            }

            public function sendStatusNotification(string $email, string $networkName, string $status, ?string $reason = null, string $locale = 'ar'): bool
            {
                return true;
            }
        });

        // 1. Weak password (<3 English letters) MUST be rejected
        $this->postJson('/api/v1/public/partner-registrations', [
            'owner_name' => 'أحمد باوزير',
            'network_name' => 'شبكة المكلا بلس',
            'coverage_areas' => 'المكلا - الديس',
            'username' => 'mukalla_plus',
            'password' => 'ab1234',
            'password_confirmation' => 'ab1234',
            'email' => 'owner@mukalla-net.example',
            'alomqi_account_number' => '100200300',
            'accepted_terms' => true,
        ])->assertStatus(422);

        // 2. Valid registration sends Email OTP and starts in PENDING_EMAIL_VERIFICATION
        $regRes = $this->postJson('/api/v1/public/partner-registrations', [
            'owner_name' => 'أحمد باوزير',
            'network_name' => 'شبكة المكلا بلس',
            'coverage_areas' => 'المكلا - الديس',
            'username' => 'mukalla_plus',
            'password' => 'abc1234',
            'password_confirmation' => 'abc1234',
            'email' => 'owner@mukalla-net.example',
            'alomqi_account_number' => '100200300',
            'accepted_terms' => true,
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'PENDING_EMAIL_VERIFICATION');

        $uuid = (string) $regRes->json('data.registration_uuid');
        $this->assertNotNull($capturedOtp);

        // Login MUST fail before email verification
        $this->postJson('/api/v1/auth/login', [
            'email' => 'mukalla_plus',
            'password' => 'abc1234',
        ])->assertStatus(403);

        // 3. Verify Email OTP -> moves to PENDING_ADMIN_APPROVAL
        $this->postJson("/api/v1/public/partner-registrations/{$uuid}/verify-email", [
            'otp_code' => $capturedOtp,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'PENDING_ADMIN_APPROVAL');

        // Login MUST still fail until super_admin approves
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@mukalla-net.example',
            'password' => 'abc1234',
        ])->assertStatus(403);

        // 4. Super Admin approves -> creates Partner + User with verified email + partner_owner role
        $superRoleId = DB::table('roles')->insertGetId([
            'slug' => 'super_admin', 'name' => 'Super Admin', 'requires_mfa' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'slug' => 'partner_owner', 'name' => 'Partner Owner', 'requires_mfa' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::query()->create([
            'name' => 'Admin', 'email' => 'admin@wifiroam.test',
            'password' => Hash::make('AdminPass123!'), 'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $superRoleId]);

        $regId = (int) DB::table('partner_registration_requests')->where('registration_uuid', $uuid)->value('id');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/partner-registrations/{$regId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.email', 'owner@mukalla-net.example');

        // 5. Login succeeds with username OR verified email after admin approval,
        // and enforces OD-20261221-RELEASE-ACCESS (PARTNER_READ_ONLY layer).
        $usernameLogin = $this->postJson('/api/v1/auth/login', [
            'login' => 'mukalla_plus',
            'password' => 'abc1234',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.username', 'mukalla_plus')
            ->assertJsonPath('data.user.portal_layer', 'PARTNER_READ_ONLY');

        $partnerToken = (string) $usernameLogin->json('data.token');
        $this->assertNotSame('', $partnerToken);
        $this->assertNotEmpty($usernameLogin->json('data.user.partner_ids'));

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@mukalla-net.example',
            'password' => 'abc1234',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.portal_layer', 'PARTNER_READ_ONLY');

        // 6. Approved partner token has scoped read-only access and is blocked from admin & deferred agent routes
        $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.portal_layer', 'PARTNER_READ_ONLY');

        $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->getJson('/api/v1/partner/networks')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->getJson('/api/v1/admin/partner-registrations')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->getJson('/api/v1/admin/voucher-stock')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$partnerToken)
            ->getJson('/api/v1/agent/sales/overview')
            ->assertStatus(403);
    }

    public function test_invalid_email_otp_attempts_persist_across_failures_and_lock_after_five_tries(): void
    {
        $capturedOtp = null;
        $this->app->instance(EmailOtpGatewayInterface::class, new class($capturedOtp) implements EmailOtpGatewayInterface
        {
            public function __construct(private ?string &$otpRef) {}

            public function isLiveDeliveryConfigured(): bool
            {
                return true;
            }

            public function sendOtp(string $email, string $otpCode, string $locale = 'ar'): array
            {
                $this->otpRef = $otpCode;

                return ['delivered' => true, 'channel' => 'email_smtp', 'provider_reference' => 'mail-test-lockout'];
            }

            public function sendStatusNotification(string $email, string $networkName, string $status, ?string $reason = null, string $locale = 'ar'): bool
            {
                return true;
            }
        });

        $regRes = $this->postJson('/api/v1/public/partner-registrations', [
            'owner_name' => 'سالم باحميد',
            'network_name' => 'شبكة الشحر نت',
            'coverage_areas' => 'الشحر',
            'username' => 'shihr_net',
            'password' => 'abc1234',
            'password_confirmation' => 'abc1234',
            'email' => 'owner@shihr-net.example',
            'alomqi_account_number' => '555666777',
            'accepted_terms' => true,
        ])->assertStatus(201);

        $uuid = (string) $regRes->json('data.registration_uuid');
        $wrongCode = $capturedOtp === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson("/api/v1/public/partner-registrations/{$uuid}/verify-email", [
                'otp_code' => $wrongCode,
            ])->assertStatus(422)
                ->assertJsonPath('error.code', 'INVALID_OTP_CODE');

            $storedAttempts = (int) DB::table('partner_registration_requests')
                ->where('registration_uuid', $uuid)
                ->value('otp_attempts');
            $this->assertSame($attempt, $storedAttempts);
        }

        // 6th attempt MUST fail with OTP_MAX_ATTEMPTS_EXCEEDED even with the real OTP code
        $this->postJson("/api/v1/public/partner-registrations/{$uuid}/verify-email", [
            'otp_code' => (string) $capturedOtp,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'OTP_MAX_ATTEMPTS_EXCEEDED');
    }
}
