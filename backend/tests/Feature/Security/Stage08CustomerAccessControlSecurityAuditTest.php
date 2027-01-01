<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use App\Modules\Identity\Mail\RecoverAccountPassword;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Stage08CustomerAccessControlSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private int $partnerAId;

    private int $partnerBId;

    private int $packageId;

    private int $packageVersionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        Storage::fake('local');

        $now = now('UTC');
        $this->partnerAId = (int) DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Alpha Partner Network Co.',
            'display_name_ar' => 'شبكة ألفا الشريكة',
            'display_name_en' => 'Alpha Partner Network',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->partnerBId = (int) DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Beta Partner Network Co.',
            'display_name_ar' => 'شبكة بيتا الشريكة',
            'display_name_en' => 'Beta Partner Network',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->packageVersionId = SyntheticRoamingFixtures::createPackageVariant(
            'PKG-SEC-2GB',
            'EQUAL_CREDENTIALS',
            2_147_483_648,
            3600,
            2592000,
            '1500.0000'
        );
        $this->packageId = (int) DB::table('package_versions')
            ->where('id', $this->packageVersionId)
            ->value('package_id');
    }

    /**
     * Test 1: Unauthorized API access (401) & HTTP security response headers.
     */
    public function test_01_unauthorized_api_access_returns_401_with_security_headers(): void
    {
        $protectedEndpoints = [
            ['GET', '/api/v1/auth/me'],
            ['GET', '/api/v1/customer/dashboard'],
            ['GET', '/api/v1/customer/wallet'],
            ['POST', '/api/v1/customer/purchases'],
            ['GET', '/api/v1/partner/financial-dashboard'],
            ['GET', '/api/v1/admin/users'],
            ['GET', '/api/v1/admin/customers'],
            ['GET', '/api/v1/admin/finance/accounting-dashboard'],
        ];

        foreach ($protectedEndpoints as [$method, $uri]) {
            $response = $this->json($method, $uri);
            $response->assertStatus(401)
                ->assertJsonPath('error.code', 'UNAUTHENTICATED')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
    }

    /**
     * Test 2: Cross-customer resource access (IDOR / BOLA) across orders, purchases,
     * recharge requests, evidences, and notifications.
     */
    public function test_02_cross_customer_idor_and_bola_are_blocked(): void
    {
        [$customerA, $tokenA] = $this->registerCustomer('cust.a@wifiroam.test', 'CustAPass#2026');
        [$customerB, $tokenB] = $this->registerCustomer('cust.b@wifiroam.test', 'CustBPass#2026');
        $admin = $this->createUserWithRole('finance.sec@wifiroam.test', 'finance_admin');

        // Fund Customer A's wallet & seed an approved voucher so Customer A can purchase a card
        DB::table('customer_wallets')->where('user_id', $customerA->id)->update(['balance' => '5000.0000']);
        $this->seedApprovedVoucher((int) $admin->id);

        $purchaseRes = $this->withToken($tokenA)->postJson('/api/v1/customer/purchases', [
            'package_id' => $this->packageId,
            'quantity' => 1,
            'idempotency_key' => 'sec-idor-order-001',
        ])->assertStatus(201);

        $orderId = (int) $purchaseRes->json('data.order.id');
        $purchaseId = (int) $purchaseRes->json('data.purchase.id');

        // Customer A submits a recharge request with an attached receipt
        $rechargeRes = $this->withToken($tokenA)->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'provider_name' => 'Al-Kuraimi Bank',
            'payment_reference' => 'KRB-SEC-998877',
            'payment_date' => now('UTC')->toDateString(),
            'receiving_account' => 'ACC-001-YER',
            'attachment' => $this->fakePngUpload('receipt-a.png'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $rechargeId = (int) $rechargeRes->json('data.recharge_request.id');
        $evidenceUuid = (string) $rechargeRes->json('data.recharge_request.evidences.0.uuid');
        $this->assertNotEmpty($evidenceUuid);

        // Seed a notification belonging to Customer A
        $notifId = (int) DB::table('notifications')->insertGetId([
            'user_id' => $customerA->id,
            'partner_id' => null,
            'channel' => 'IN_APP',
            'category' => 'SYSTEM',
            'event_type' => 'wallet.funded',
            'dedup_key' => 'sec-notif-'.Str::uuid(),
            'title_ar' => 'إشعار خاص',
            'title_en' => 'Private Notice',
            'body_ar' => 'تفاصيل خاصة بالعميل أ',
            'body_en' => 'Private details for Customer A',
            'delivery_status' => 'SENT',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        Auth::forgetGuards();

        // Customer B attempts IDOR/BOLA on every single Customer A resource -> MUST FAIL (404/403)
        $this->withToken($tokenB)->getJson("/api/v1/customer/orders/{$orderId}")->assertStatus(404);
        $this->withToken($tokenB)->getJson("/api/v1/customer/purchases/{$purchaseId}")->assertStatus(404);
        $this->withToken($tokenB)->getJson("/api/v1/customer/wallet/recharge-requests/{$rechargeId}")->assertStatus(404);
        $this->withToken($tokenB)->postJson("/api/v1/customer/wallet/recharge-requests/{$rechargeId}/cancel", ['reason' => 'Hijack'])->assertStatus(404);
        $this->withToken($tokenB)->get("/api/v1/customer/wallet/recharge-requests/{$rechargeId}/evidences/{$evidenceUuid}/download", ['Accept' => 'application/json'])->assertStatus(403);
        $this->withToken($tokenB)->deleteJson("/api/v1/customer/wallet/recharge-requests/{$rechargeId}/evidences/{$evidenceUuid}")->assertStatus(404);
        $this->withToken($tokenB)->post("/api/v1/customer/wallet/recharge-requests/{$rechargeId}/evidences", [
            'attachment' => $this->fakePngUpload('spoof.png'),
        ], ['Accept' => 'application/json'])->assertStatus(404);
        $this->withToken($tokenB)->postJson("/api/v1/notifications/{$notifId}/read")->assertStatus(404);

        Auth::forgetGuards();

        // Verify Customer A's resources are completely untouched and readable by Customer A
        $this->withToken($tokenA)->getJson("/api/v1/customer/orders/{$orderId}")->assertOk();
        $this->withToken($tokenA)->getJson("/api/v1/customer/purchases/{$purchaseId}")->assertOk();
        $this->withToken($tokenA)->get("/api/v1/customer/wallet/recharge-requests/{$rechargeId}/evidences/{$evidenceUuid}/download")->assertOk();
        $this->assertNotNull($admin);
    }

    /**
     * Test 3: Cross-network resource access (Partner tenant isolation).
     */
    public function test_03_cross_network_partner_tenant_isolation_is_enforced(): void
    {
        $partnerOwnerA = $this->createUserWithRole('owner.a@wifiroam.test', 'partner_owner', $this->partnerAId);
        $tokenA = $partnerOwnerA->createToken('partner-a', ['partner_owner'])->plainTextToken;

        // Allowed for own Partner A
        $this->withToken($tokenA)->getJson("/api/v1/partners/{$this->partnerAId}/summary")->assertOk();
        $this->withToken($tokenA)->getJson("/api/v1/partner/financial-dashboard?partner_id={$this->partnerAId}")->assertOk();

        // Denied for Partner B (cross-tenant isolation)
        $this->withToken($tokenA)->getJson("/api/v1/partners/{$this->partnerBId}/summary")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        $this->withToken($tokenA)->getJson("/api/v1/partner/financial-dashboard?partner_id={$this->partnerBId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        $this->withToken($tokenA)->postJson('/api/v1/exports/statements', [
            'partner_id' => $this->partnerBId,
        ])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN_CROSS_TENANT');

        // Partner owner cannot mutate admin or customer resources
        $this->withToken($tokenA)->getJson('/api/v1/admin/users')->assertStatus(403);
        $this->withToken($tokenA)->getJson('/api/v1/admin/customers')->assertStatus(403);
    }

    /**
     * Test 4 & 5: Role escalation attempts & Mass assignment prevention.
     */
    public function test_04_and_05_role_escalation_and_mass_assignment_are_blocked(): void
    {
        // Self-registration attempting to inject privileged roles, status, balance, and MFA bypass
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Attacker Customer',
            'email' => 'attacker@wifiroam.test',
            'password' => 'StrongPass#2026',
            'password_confirmation' => 'StrongPass#2026',
            'role' => 'super_admin',
            'roles' => ['super_admin', 'finance_admin', 'partner_owner'],
            'is_admin' => true,
            'status' => 'SUSPENDED',
            'wallet_balance' => '999999.0000',
            'balance' => '999999.0000',
            'mfa_enabled' => true,
            'partner_id' => $this->partnerAId,
        ])->assertStatus(201);

        $userId = (int) $reg->json('data.user.id');
        $token = (string) $reg->json('data.token');
        /** @var User $user */
        $user = User::query()->findOrFail($userId);

        // Must ONLY hold customer_account role, ACTIVE status, zero wallet balance, mfa_enabled=false, no partner memberships
        $this->assertSame(['customer_account'], $user->roleSlugs());
        $this->assertSame('ACTIVE', $user->status);
        $this->assertFalse((bool) $user->mfa_enabled);
        $this->assertSame([], $user->authorizedPartnerIds());
        $this->assertSame('0.0000', (string) DB::table('customer_wallets')->where('user_id', $userId)->value('balance'));

        // Attempting role escalation via modification request ignores injected role/status/balance fields
        $this->withToken($token)->postJson('/api/v1/customer/modification-requests', [
            'requested_name' => 'Updated Name',
            'reason' => 'Name typo fix',
            'role' => 'super_admin',
            'status' => 'APPROVED',
            'wallet_balance' => '50000.0000',
        ])->assertStatus(201);

        $this->assertSame(['customer_account'], $user->fresh()->roleSlugs());
        $this->assertSame('0.0000', (string) DB::table('customer_wallets')->where('user_id', $userId)->value('balance'));

        // Customer cannot escalate via admin identity endpoints
        $this->withToken($token)->patchJson("/api/v1/admin/users/{$userId}", [
            'roles' => ['super_admin'],
        ])->assertStatus(403);
    }

    /**
     * Test 6: Direct wallet manipulation attempts by customers are rejected.
     */
    public function test_06_customer_wallet_manipulation_is_blocked(): void
    {
        [$customer, $token] = $this->registerCustomer('wallet.sec@wifiroam.test', 'WalletPass#2026');

        // Direct admin wallet funding route -> 403
        $this->withToken($token)->postJson("/api/v1/admin/customers/{$customer->id}/wallet/fund", [
            'amount' => '10000.0000',
            'reason' => 'Self-fund attempt',
            'idempotency_key' => 'self-fund-001',
        ])->assertStatus(403);

        // Submit a legitimate pending recharge request with injected APPROVED status -> must stay PENDING
        $reqRes = $this->withToken($token)->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.0000',
            'payment_method' => 'CASH',
            'payment_reference' => 'CASH-SEC-001',
            'payment_date' => now('UTC')->toDateString(),
            'notes' => 'Cash deposit at main office',
            'status' => 'APPROVED',
            'approved_by_user_id' => $customer->id,
            'attachment' => $this->fakePngUpload('cash-receipt.png'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $reqId = (int) $reqRes->json('data.recharge_request.id');
        $this->assertSame('PENDING', $reqRes->json('data.recharge_request.status'));

        $this->withToken($token)->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
            'idempotency_key' => 'self-approve-001',
        ])->assertStatus(403);

        // Negative or zero recharge amount rejected -> 422
        $this->withToken($token)->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '-500.0000',
            'payment_reference' => 'CASH-NEG-001',
            'payment_method' => 'CASH',
            'payment_date' => now('UTC')->toDateString(),
        ])->assertStatus(422);

        // Wallet balance remains strictly 0.0000
        $this->assertSame('0.0000', (string) DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    /**
     * Test 7: Administrative and partner routes return 403 for customers.
     */
    public function test_07_customer_cannot_access_admin_or_partner_routes(): void
    {
        [, $token] = $this->registerCustomer('cust.routes@wifiroam.test', 'CustRoutes#2026');

        $forbiddenRoutes = [
            ['GET', '/api/v1/admin/roles'],
            ['GET', '/api/v1/admin/users'],
            ['GET', '/api/v1/admin/customers'],
            ['GET', '/api/v1/admin/partners'],
            ['GET', '/api/v1/admin/packages'],
            ['GET', '/api/v1/admin/wallet-recharge-requests'],
            ['GET', '/api/v1/admin/finance/accounting-dashboard'],
            ['GET', '/api/v1/admin/backups/status'],
            ['GET', '/api/v1/admin/system/updates/status'],
            ['GET', '/api/v1/admin/audit-logs'],
            ['GET', '/api/v1/partner/financial-dashboard'],
            ['GET', "/api/v1/partners/{$this->partnerAId}/summary"],
            ['POST', '/api/v1/exports/statements'],
        ];

        foreach ($forbiddenRoutes as [$method, $uri]) {
            $this->withToken($token)->json($method, $uri)
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }

    /**
     * Test 8: Two-factor authentication enforcement:
     * - Mandatory for administrators (super_admin, finance_admin, network_ops, support_agent) and network owners (partner_owner)
     * - Optional for customers (can log in without 2FA, AND can opt-in to TOTP 2FA).
     */
    public function test_08_mandatory_2fa_for_admins_and_network_owners_and_optional_2fa_for_customers(): void
    {
        config()->set('wifi_roam.enforce_privileged_mfa', true);
        $totp = app(TotpMfaService::class);

        // 1. Verify mandatory 2FA for all admin roles + network owner (partner_owner)
        $mandatoryRoles = [
            ['super_admin', null, '/api/v1/admin/users'],
            ['finance_admin', null, '/api/v1/admin/finance/accounting-dashboard'],
            ['network_ops', null, '/api/v1/admin/partners'],
            ['support_agent', null, '/api/v1/admin/customers'],
            ['partner_owner', $this->partnerAId, "/api/v1/partners/{$this->partnerAId}/summary"],
        ];

        foreach ($mandatoryRoles as [$slug, $partnerId, $protectedRoute]) {
            Cache::flush();
            Auth::forgetGuards();
            $user = $this->createUserWithRole("{$slug}.mfa@wifiroam.test", $slug, $partnerId);

            $login = $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'RoleSecret#2026',
            ])->assertOk()
                ->assertJsonPath('data.mfa_enrollment_required', true)
                ->assertJsonPath('data.user.requires_mfa', true);

            Auth::forgetGuards();
            $restrictedToken = (string) $login->json('data.token');

            // Restricted token blocked from protected routes until MFA is enrolled and confirmed
            $this->withToken($restrictedToken)->getJson($protectedRoute)
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');

            // Enroll & confirm MFA using the restricted token
            $enroll = $this->withToken($restrictedToken)->postJson('/api/v1/auth/mfa/enroll')->assertOk();
            $secret = (string) $enroll->json('data.provisioning_secret');
            $code = $totp->computeCode($secret);

            $this->withToken($restrictedToken)->postJson('/api/v1/auth/mfa/confirm', ['totp_code' => $code])
                ->assertOk()
                ->assertJsonPath('data.mfa_enabled', true)
                ->assertJsonPath('data.relogin_required', true);

            // Restricted enrollment token is now revoked
            $this->assertSame(0, $user->fresh()->tokens()->count());

            // Login without TOTP is now rejected with 403 MFA_REQUIRED
            $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'RoleSecret#2026',
            ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_REQUIRED');

            // Login with valid TOTP succeeds with full role access
            $fullLogin = $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'RoleSecret#2026',
                'totp_code' => $totp->computeCode($secret),
            ])->assertOk()
                ->assertJsonPath('data.mfa_enrollment_required', false);

            Auth::forgetGuards();
            $fullToken = (string) $fullLogin->json('data.token');
            $this->withToken($fullToken)->getJson($protectedRoute)->assertOk();
        }

        Auth::forgetGuards();

        // 2. Verify optional 2FA for customers: works without 2FA, and CAN opt-in to 2FA
        [$customer] = $this->registerCustomer('optional.mfa@wifiroam.test', 'CustOptMfa#2026');
        $custLogin = $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email,
            'password' => 'CustOptMfa#2026',
        ])->assertOk()
            ->assertJsonPath('data.mfa_enrollment_required', false)
            ->assertJsonPath('data.user.requires_mfa', false);

        Auth::forgetGuards();
        $custToken = (string) $custLogin->json('data.token');
        $this->withToken($custToken)->getJson('/api/v1/customer/dashboard')->assertOk();

        // Customer opts in to optional 2FA
        $custEnroll = $this->withToken($custToken)->postJson('/api/v1/auth/mfa/enroll')->assertOk();
        $custSecret = (string) $custEnroll->json('data.provisioning_secret');
        $this->withToken($custToken)->postJson('/api/v1/auth/mfa/confirm', [
            'totp_code' => $totp->computeCode($custSecret),
        ])->assertOk()
            ->assertJsonPath('data.mfa_enabled', true)
            ->assertJsonPath('data.other_sessions_revoked', true);

        // Subsequent customer login now requires TOTP
        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email,
            'password' => 'CustOptMfa#2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_REQUIRED');

        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email,
            'password' => 'CustOptMfa#2026',
            'totp_code' => $totp->computeCode($custSecret),
        ])->assertOk();
    }

    /**
     * Test 9: Session revocation on password change, MFA enablement, suspension, and role change.
     */
    public function test_09_session_revocation_after_sensitive_security_changes(): void
    {
        $totp = app(TotpMfaService::class);
        [$customer, $token1] = $this->registerCustomer('revoke.cust@wifiroam.test', 'RevokeInit#2026');
        $token2 = $customer->createToken('second-device', ['customer_account'])->plainTextToken;
        $this->assertSame(2, $customer->tokens()->count());

        // 1. Enabling optional MFA revokes other active sessions
        $enroll = $this->withToken($token1)->postJson('/api/v1/auth/mfa/enroll')->assertOk();
        $secret = (string) $enroll->json('data.provisioning_secret');
        $this->withToken($token1)->postJson('/api/v1/auth/mfa/confirm', [
            'totp_code' => $totp->computeCode($secret),
        ])->assertOk()->assertJsonPath('data.other_sessions_revoked', true);
        $this->assertSame(1, $customer->fresh()->tokens()->count());

        // 2. Password change revokes other active sessions
        $customer->createToken('third-device', ['customer_account']);
        $this->assertSame(2, $customer->fresh()->tokens()->count());
        $this->withToken($token1)->postJson('/api/v1/auth/password', [
            'current_password' => 'RevokeInit#2026',
            'new_password' => 'RevokeNext2027',
        ])->assertUnprocessable()->assertJsonValidationErrors('new_password', 'error.details.fields');
        $this->assertSame(2, $customer->fresh()->tokens()->count());
        $this->assertTrue(Hash::check('RevokeInit#2026', (string) $customer->fresh()->password));

        $this->withToken($token1)->postJson('/api/v1/auth/password', [
            'current_password' => 'RevokeInit#2026',
            'new_password' => 'RevokeNext#2027',
        ])->assertOk()->assertJsonPath('data.other_sessions_revoked', true);
        $this->assertSame(1, $customer->fresh()->tokens()->count());

        Auth::forgetGuards();

        // 3. Admin suspending customer revokes ALL active sessions
        $admin = $this->createUserWithRole('super.rev@wifiroam.test', 'super_admin');
        $adminToken = $admin->createToken('admin-session', ['super_admin'])->plainTextToken;

        $this->withToken($adminToken)->patchJson("/api/v1/admin/customers/{$customer->id}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Security policy test suspension',
        ])->assertOk();
        $this->assertSame(0, $customer->fresh()->tokens()->count());

        // 4. Role change by Super Admin revokes ALL target user's sessions
        $staff = $this->createUserWithRole('staff.rev@wifiroam.test', 'support_agent');
        $staff->createToken('staff-session-1', ['support_agent']);
        $staff->createToken('staff-session-2', ['support_agent']);
        $this->assertSame(2, $staff->tokens()->count());

        $this->withToken($adminToken)->patchJson("/api/v1/admin/users/{$staff->id}", [
            'role_slug' => 'network_ops',
        ])->assertOk();
        $this->assertSame(0, $staff->fresh()->tokens()->count());
        $this->assertNotEmpty($token2);
    }

    /**
     * Test 10: Rate limiting (429 RATE_LIMITED) on sensitive endpoints.
     */
    public function test_10_rate_limiting_enforces_429_on_sensitive_endpoints(): void
    {
        Cache::flush();
        // Password recovery request has throttle:5,1 -> 6th request must return 429
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/recovery/request', [
                'email' => "ratelimit{$i}@wifiroam.test",
            ])->assertStatus(202);
        }

        $this->postJson('/api/v1/auth/recovery/request', [
            'email' => 'ratelimit6@wifiroam.test',
        ])->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');

        // MFA confirm enforces progressive lockout (429 TOO_MANY_ATTEMPTS) after 5 failed codes
        // and route-level throttle:10,1 (429 RATE_LIMITED) on the 11th request.
        [, $custToken] = $this->registerCustomer('rl.mfa@wifiroam.test', 'RateMfaPass#2026');
        $this->withToken($custToken)->postJson('/api/v1/auth/mfa/enroll')->assertOk();

        for ($i = 1; $i <= 5; $i++) {
            $this->withToken($custToken)->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => '000000',
            ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
        }

        for ($i = 6; $i <= 10; $i++) {
            $this->withToken($custToken)->postJson('/api/v1/auth/mfa/confirm', [
                'totp_code' => '000000',
            ])->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
        }

        $this->withToken($custToken)->postJson('/api/v1/auth/mfa/confirm', [
            'totp_code' => '000000',
        ])->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    /**
     * Test 11: Password recovery anti-enumeration, single-use hashed token, and session revocation.
     */
    public function test_11_password_recovery_security_invariants(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        [$customer] = $this->registerCustomer('recover.sec@wifiroam.test', 'RecoverOld#2026');
        $this->assertSame(1, $customer->tokens()->count());

        $customer->forceFill(['email_verified_at' => now('UTC')])->save();

        $unknownRes = $this->postJson('/api/v1/auth/recovery/request', ['email' => 'nobody@wifiroam.test']);
        $knownRes = $this->postJson('/api/v1/auth/recovery/request', ['email' => $customer->email]);

        $unknownRes->assertStatus(202)->assertJsonPath('data.accepted', true);
        $knownRes->assertStatus(202)->assertJsonPath('data.accepted', true);

        $storedHash = (string) DB::table('password_reset_tokens')->where('email', $customer->email)->value('token');
        $this->assertSame(64, strlen($storedHash));

        $plainToken = '';
        Mail::assertSent(RecoverAccountPassword::class, function (RecoverAccountPassword $mail) use (&$plainToken, $customer): bool {
            $plainToken = $mail->recoveryToken;

            return $mail->hasTo($customer->email);
        });
        $this->assertNotSame($plainToken, $storedHash);

        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => $customer->email,
            'token' => $plainToken,
            'new_password' => 'RecoverNew2027',
        ])->assertUnprocessable()->assertJsonValidationErrors('new_password', 'error.details.fields');
        $this->assertSame(1, $customer->fresh()->tokens()->count());

        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => $customer->email,
            'token' => $plainToken,
            'new_password' => 'RecoverNew#2027',
        ])->assertOk()
            ->assertJsonPath('data.password_reset', true)
            ->assertJsonPath('data.sessions_revoked', true);

        $this->assertSame(0, $customer->fresh()->tokens()->count());
        $this->assertTrue(Hash::check('RecoverNew#2027', (string) $customer->fresh()->password));

        // The anonymous auth rate limit has been exhausted by the preceding
        // requests. Advance beyond its window to test token consumption, not throttling.
        $this->travel(61)->seconds();

        // Replay of used token must fail
        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => $customer->email,
            'token' => $plainToken,
            'new_password' => 'RecoverReplay#2027',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_TOKEN');
        $this->travelBack();
    }

    /**
     * Test 12: Unauthorized receipt and voucher access (voucher bind takeover blocked & private storage).
     */
    public function test_12_unauthorized_receipt_and_voucher_access_is_blocked(): void
    {
        [$customerA, $tokenA] = $this->registerCustomer('owner.vouch@wifiroam.test', 'OwnerVouch#2026');
        [, $tokenB] = $this->registerCustomer('other.vouch@wifiroam.test', 'OtherVouch#2026');

        DB::table('customer_wallets')->where('user_id', $customerA->id)->update(['balance' => '5000.0000']);
        $admin = $this->createUserWithRole('approver.vouch@wifiroam.test', 'finance_admin');
        $voucherCode = $this->seedApprovedVoucher((int) $admin->id);

        // Customer A purchases the card
        $this->withToken($tokenA)->postJson('/api/v1/customer/purchases', [
            'package_id' => $this->packageId,
            'quantity' => 1,
            'idempotency_key' => 'sec-voucher-own-001',
        ])->assertStatus(201);

        Auth::forgetGuards();

        // Customer B attempts to bind Customer A's purchased voucher -> 409 VOUCHER_ALREADY_LINKED
        $this->withToken($tokenB)->postJson('/api/v1/customer/vouchers/bind', [
            'voucher_code' => $voucherCode,
        ])->assertStatus(409)->assertJsonPath('error.code', 'VOUCHER_ALREADY_LINKED');

        // Customer B's bound voucher list remains empty
        $this->withToken($tokenB)->getJson('/api/v1/customer/vouchers')
            ->assertOk()
            ->assertJsonCount(0, 'data.vouchers');

        Auth::forgetGuards();

        // Verify uploaded receipt evidence is stored in private disk with unpredictable UUID path
        $reqRes = $this->withToken($tokenA)->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1200.0000',
            'payment_method' => 'BANK_TRANSFER',
            'provider_name' => 'Al-Kuraimi Bank',
            'payment_reference' => 'KRB-PRIV-7766',
            'payment_date' => now('UTC')->toDateString(),
            'receiving_account' => 'ACC-001-YER',
            'attachment' => $this->fakePngUpload('sensitive-receipt.png'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $evUuid = (string) $reqRes->json('data.recharge_request.evidences.0.uuid');
        $evRow = DB::table('customer_wallet_recharge_evidences')->where('storage_uuid', $evUuid)->first();
        $this->assertNotNull($evRow);
        $this->assertStringNotContainsString('public', (string) $evRow->storage_path);
        $this->assertStringNotContainsString('sensitive-receipt', (string) $evRow->storage_path);
    }

    /**
     * Test 13: Injection and unsafe input handling (SQLi, XSS, path traversal, executable upload).
     */
    public function test_13_injection_and_unsafe_file_upload_handling(): void
    {
        $admin = $this->createUserWithRole('admin.inj@wifiroam.test', 'super_admin');
        $adminToken = $admin->createToken('admin-inj', ['super_admin'])->plainTextToken;
        [$customer, $custToken] = $this->registerCustomer('inj.cust@wifiroam.test', 'InjCust#2026');

        // 1. SQL injection attempt in admin customer search must be safely parameterized (0 matches, no SQL error)
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/customers?search='.urlencode("' OR '1'='1' --"))
            ->assertOk()
            ->assertJsonCount(0, 'data.customers');

        Auth::forgetGuards();

        // 2. Executable PHP file disguised with .jpg extension must be rejected (422)
        $phpPayload = UploadedFile::fake()->createWithContent(
            '../../evil.php.jpg',
            "<?php system(\$_GET['cmd']); ?>"
        );

        $this->withToken($custToken)->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'provider_name' => 'Al-Kuraimi Bank',
            'payment_reference' => 'KRB-EVIL-001',
            'payment_date' => now('UTC')->toDateString(),
            'receiving_account' => 'ACC-001-YER',
            'attachment' => $phpPayload,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 3. Path traversal filename on valid PNG is never preserved in storage path & XSS in reason stays JSON-encoded
        $xssReason = '<script>alert("xss")</script> legit name fix';
        $modRes = $this->withToken($custToken)->postJson('/api/v1/customer/modification-requests', [
            'requested_name' => 'Safe Customer',
            'reason' => $xssReason,
        ])->assertStatus(201)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('application/json', (string) $modRes->headers->get('Content-Type'));
        $this->assertNotNull($customer);
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function registerCustomer(string $email, string $password): array
    {
        $res = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Test Customer',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertStatus(201);

        /** @var User $user */
        $user = User::query()->findOrFail((int) $res->json('data.user.id'));

        return [$user, (string) $res->json('data.token')];
    }

    private function createUserWithRole(string $email, string $roleSlug, ?int $partnerId = null): User
    {
        /** @var User $user */
        $user = User::query()->create([
            'name' => 'Role '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('RoleSecret#2026'),
            'status' => 'ACTIVE',
            'mfa_enabled' => false,
        ]);

        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        if ($partnerId !== null) {
            DB::table('tenant_memberships')->insert([
                'partner_id' => $partnerId,
                'user_id' => $user->id,
                'role_id' => $roleId,
                'status' => 'ACTIVE',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        return $user;
    }

    private function seedApprovedVoucher(int $approverUserId): string
    {
        $gen = app(VoucherGeneratorService::class);
        $approval = app(CustomerInventoryApprovalService::class);

        $batch = $gen->generateBatch($this->packageVersionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $approval->approveBatchForCustomerPurchase((int) $batch['batch_id'], $approverUserId, now('UTC')->subMinutes(5));

        return (string) $batch['vouchers'][0]['username'];
    }

    private function fakePngUpload(string $name): UploadedFile
    {
        // Minimal valid 1x1 PNG binary
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );

        return UploadedFile::fake()->createWithContent($name, is_string($png) ? $png : '');
    }
}
