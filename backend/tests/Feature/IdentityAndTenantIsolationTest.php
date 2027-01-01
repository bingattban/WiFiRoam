<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Http\Controllers\GuestVoucherContractController;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

class IdentityAndTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_role_seeder_is_idempotent_and_seeds_all_nine_roles_and_defaults(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertSame([
            'customer_account',
            'finance_admin',
            'general_manager',
            'network_ops',
            'partner_operator',
            'partner_owner',
            'sales_agent',
            'super_admin',
            'support_agent',
        ], DB::table('roles')->orderBy('slug')->pluck('slug')->all());
        $this->assertDatabaseHas('roles', ['slug' => 'general_manager', 'requires_mfa' => true]);
        $this->assertSame('"YER"', DB::table('system_settings')->where('key', 'default_currency')->value('value_json'));
        $this->assertSame('"Asia\/Aden"', DB::table('system_settings')->where('key', 'accounting_timezone')->value('value_json'));
    }

    public function test_sanctum_login_me_logout_and_redacted_failed_login_audit(): void
    {
        $user = User::query()->create([
            'name' => 'Platform Admin',
            'email' => 'admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);

        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'super_admin')->value('id')]);

        // Failed login must fail 401 and record redacted audit log (zero plaintext password)
        $bad = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@wifi-roam.test',
            'password' => 'WrongPassword123',
        ]);
        $bad->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        $auditMeta = (string) DB::table('audit_logs')
            ->where('action', 'auth.login_failed')
            ->value('metadata_redacted_json');
        $this->assertStringNotContainsString('WrongPassword123', $auditMeta);
        $this->assertStringContainsString('[REDACTED]', $auditMeta);

        // Successful login
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@wifi-roam.test',
            'password' => 'StrongPass#2026',
        ]);
        $login->assertOk()->assertJsonPath('data.user.email', 'admin@wifi-roam.test');
        $token = (string) $login->json('data.token');

        // /auth/me with Bearer token
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        // Logout revokes token
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('data.logged_out', true);
    }

    public function test_server_side_tenant_isolation_blocks_cross_partner_access(): void
    {
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');

        $partner101 = User::query()->create([
            'name' => 'Partner 101 Owner',
            'email' => 'p101@wifi-roam.test',
            'password' => Hash::make('Pass101!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $partner101->id, 'role_id' => $partnerRoleId]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $partner101->id,
            'partner_id' => 101,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $superAdmin = User::query()->create([
            'name' => 'Super Admin',
            'email' => 'root@wifi-roam.test',
            'password' => Hash::make('PassRoot!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $superAdmin->id, 'role_id' => $adminRoleId]);

        // Own partner allowed
        $this->actingAs($partner101, 'sanctum')
            ->getJson('/api/v1/partners/101/summary')
            ->assertOk()
            ->assertJsonPath('data.partner_id', 101)
            ->assertJsonPath('data.access_scope', 'PARTNER_TENANT');

        // Cross-tenant access to Partner 202 strictly denied (403) + audited
        $this->actingAs($partner101, 'sanctum')
            ->getJson('/api/v1/partners/202/summary')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $partner101->id,
            'action' => 'access.cross_tenant_denied',
            'partner_id' => 202,
        ]);

        // Super Admin allowed across partners
        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/v1/partners/202/summary')
            ->assertOk()
            ->assertJsonPath('data.access_scope', 'GLOBAL');
    }

    public function test_identity_cursor_lists_all_users_once_and_partner_role_change_updates_memberships(): void
    {
        $admin = User::factory()->create(['status' => 'ACTIVE']);
        $owner = User::factory()->create(['status' => 'ACTIVE']);
        $adminRole = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $ownerRole = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        $operatorRole = (int) DB::table('roles')->where('slug', 'partner_operator')->value('id');
        DB::table('role_user')->insert([
            ['user_id' => $admin->id, 'role_id' => $adminRole],
            ['user_id' => $owner->id, 'role_id' => $ownerRole],
        ]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $owner->id,
            'partner_id' => 101,
            'role_id' => $ownerRole,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $owner->createToken('old-owner-token', ['partner_owner']);
        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/admin/users/'.$owner->id, ['role_slug' => 'partner_operator'])
            ->assertOk()->assertJsonPath('data.roles.0', 'partner_operator');
        $this->assertDatabaseHas('tenant_memberships', ['user_id' => $owner->id, 'role_id' => $operatorRole, 'status' => 'ACTIVE']);
        $this->assertSame(0, $owner->tokens()->count());
        $this->assertFalse($owner->requiresMfa());

        $first = $this->getJson('/api/v1/admin/users?limit=1')->assertOk()
            ->assertJsonCount(1, 'data.users')
            ->assertJsonPath('data.users.0.id', $admin->id)
            ->assertJsonPath('data.next_after_id', $admin->id);
        $this->getJson('/api/v1/admin/users?limit=1&after_id='.$first->json('data.next_after_id'))
            ->assertOk()->assertJsonCount(1, 'data.users')
            ->assertJsonPath('data.users.0.id', $owner->id)
            ->assertJsonPath('data.users.0.roles.0', 'partner_operator')
            ->assertJsonPath('data.next_after_id', null);
    }

    public function test_guest_voucher_contract_requires_no_account_while_protected_routes_deny_guests(): void
    {
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => 'ROAM998877'])
            ->assertOk()
            ->assertJsonPath('data.account_required', false)
            ->assertJsonPath('data.guest_access_mode', 'DIRECT_WITHOUT_ACCOUNT');

        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->getJson('/api/v1/partners/101/summary')->assertStatus(401);

        $controller = new GuestVoucherContractController;
        $proofMethod = new ReflectionMethod($controller, 'passesCredentialProof');
        $this->assertTrue($proofMethod->invoke($controller, (object) ['credential_mode' => 'CODE_ONLY'], 'ROAM998877', null));
        $this->assertFalse($proofMethod->invoke($controller, (object) ['credential_mode' => 'UNKNOWN_FUTURE_MODE'], 'ROAM998877', null));
        $this->assertFalse($proofMethod->invoke($controller, (object) ['credential_mode' => ''], 'ROAM998877', null));
    }

    public function test_suspended_account_totp_mfa_enforcement_and_expired_sanctum_token(): void
    {
        $suspended = User::query()->create([
            'name' => 'Suspended User',
            'email' => 'suspended@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'SUSPENDED',
        ]);
        $this->postJson('/api/v1/auth/login', [
            'email' => $suspended->email,
            'password' => 'StrongPass#2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');

        // Privileged admin enrolls & enables RFC 6238 TOTP MFA
        $admin = User::query()->create([
            'name' => 'MFA Admin',
            'email' => 'mfa-admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => DB::table('roles')->where('slug', 'super_admin')->value('id')]);
        $enroll = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/auth/mfa/enroll')
            ->assertOk();
        $secret = (string) $enroll->json('data.provisioning_secret');

        $totp = app(TotpMfaService::class);
        $validCode = $totp->computeCode($secret);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/auth/mfa/confirm', ['totp_code' => $validCode])
            ->assertOk()
            ->assertJsonPath('data.mfa_enabled', true);

        // Login without TOTP blocked (403 MFA_REQUIRED)
        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass#2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MFA_REQUIRED');

        // Login with invalid TOTP blocked (401 INVALID_MFA_CODE) & secret redacted in audit
        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass#2026',
            'totp_code' => '000000',
        ])->assertStatus(401)->assertJsonPath('error.code', 'INVALID_MFA_CODE');

        $mfaAudit = (string) DB::table('audit_logs')->where('action', 'auth.mfa_failed')->value('metadata_redacted_json');
        $this->assertStringNotContainsString($secret, $mfaAudit);
        $this->assertStringContainsString('[REDACTED]', $mfaAudit);

        // Login with valid TOTP succeeds and issues expiring Sanctum token
        $loginOk = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass#2026',
            'totp_code' => $validCode,
        ])->assertOk();
        $token = (string) $loginOk->json('data.token');
        $this->assertNotEmpty($loginOk->json('data.expires_at_utc'));

        // Clear cached test guard from earlier actingAs() and verify Sanctum rejects expired token
        app('auth')->forgetGuards();
        DB::table('personal_access_tokens')->update(['expires_at' => now('UTC')->subMinute()]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_rbac_separates_finance_network_ops_support_and_read_only_partner_roles(): void
    {
        $createRoleUser = static function (string $slug, string $email): User {
            $roleId = (int) DB::table('roles')->where('slug', $slug)->value('id');
            $user = User::query()->create([
                'name' => ucfirst($slug),
                'email' => $email,
                'password' => Hash::make('RolePass#2026'),
                'status' => 'ACTIVE',
            ]);
            DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

            return $user;
        };

        $support = $createRoleUser('support_agent', 'support@wifi-roam.test');
        $finance = $createRoleUser('finance_admin', 'finance@wifi-roam.test');
        $netOps = $createRoleUser('network_ops', 'netops@wifi-roam.test');
        $partner = $createRoleUser('partner_owner', 'partner-ro@wifi-roam.test');

        // Support agent: read-only finance flag, denied on finance transitions, partner writes, connector scripts, maintenance
        $this->actingAs($support, 'sanctum')
            ->getJson('/api/v1/partners/1/summary')
            ->assertOk()
            ->assertJsonPath('data.read_only_finance', true);

        $this->actingAs($support, 'sanctum')
            ->postJson('/api/v1/admin/statements/1/transition', ['target_status' => 'UNDER_REVIEW'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->actingAs($support, 'sanctum')
            ->postJson('/api/v1/admin/partners', [
                'legal_name' => 'Unauthorized Partner',
                'display_name_ar' => 'شريك غير مصرح',
                'display_name_en' => 'Unauthorized Partner',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->actingAs($support, 'sanctum')
            ->getJson('/api/v1/admin/routers/1/connector-script')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->actingAs($support, 'sanctum')
            ->postJson('/api/v1/admin/maintenance/audit', [
                'action' => 'CACHE_CLEAR',
                'reason_code' => 'TEST',
                'notes' => 'Should be denied for support_agent',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Finance admin: finance write allowed, but denied on partner provisioning & maintenance
        $this->actingAs($finance, 'sanctum')
            ->getJson('/api/v1/partners/1/summary')
            ->assertOk()
            ->assertJsonPath('data.read_only_finance', false);

        $this->actingAs($finance, 'sanctum')
            ->postJson('/api/v1/admin/partners', [
                'legal_name' => 'Finance Should Not Create',
                'display_name_ar' => 'غير مصرح',
                'display_name_en' => 'Forbidden',
            ])
            ->assertStatus(403);

        $this->actingAs($finance, 'sanctum')
            ->postJson('/api/v1/admin/maintenance/audit', [
                'action' => 'CACHE_CLEAR',
                'reason_code' => 'TEST',
                'notes' => 'Should be denied for finance_admin',
            ])
            ->assertStatus(403);

        // Network ops: can provision partners & maintenance, but strictly denied on financial statement transitions
        $this->actingAs($netOps, 'sanctum')
            ->getJson('/api/v1/partners/1/summary')
            ->assertOk()
            ->assertJsonPath('data.read_only_finance', true);

        $this->actingAs($netOps, 'sanctum')
            ->postJson('/api/v1/admin/partners', [
                'legal_name' => 'NetOps Approved Partner LLC',
                'display_name_ar' => 'شريك عمليات الشبكة',
                'display_name_en' => 'NetOps Approved Partner',
            ])
            ->assertStatus(201);

        $this->actingAs($netOps, 'sanctum')
            ->postJson('/api/v1/admin/statements/1/transition', ['target_status' => 'UNDER_REVIEW'])
            ->assertStatus(403);

        // Partner owner: strictly read-only on all admin & finance mutations
        $this->actingAs($partner, 'sanctum')
            ->postJson('/api/v1/admin/partners', [
                'legal_name' => 'Partner Cannot Create',
                'display_name_ar' => 'غير مصرح',
                'display_name_en' => 'Forbidden',
            ])
            ->assertStatus(403);

        $this->actingAs($partner, 'sanctum')
            ->postJson('/api/v1/admin/statements/1/transition', ['target_status' => 'UNDER_REVIEW'])
            ->assertStatus(403);
    }

    public function test_login_endpoint_enforces_rate_limiting_against_brute_force(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'rate-limit@wifi-roam.test',
                'password' => 'BadAttempt#'.$i,
            ])->assertStatus(401);
        }

        // 6th attempt triggers R-005 progressive bounded backoff with HTTP 429 and Retry-After
        $this->postJson('/api/v1/auth/login', [
            'email' => 'rate-limit@wifi-roam.test',
            'password' => 'BadAttempt#6',
        ])->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After');
    }

    public function test_identity_admin_api_manages_accounts_and_roles_for_super_admin_only(): void
    {
        $totp = app(TotpMfaService::class);
        $superAdminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $supportRoleId = (int) DB::table('roles')->where('slug', 'support_agent')->value('id');

        $superAdmin = User::query()->create([
            'name' => 'Root Admin',
            'email' => 'root-id@wifi-roam.test',
            'password' => Hash::make('RootPass#2026'),
            'status' => 'ACTIVE',
            'username' => 'root.admin',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret()),
        ]);
        DB::table('role_user')->insert(['user_id' => $superAdmin->id, 'role_id' => $superAdminRoleId]);

        $support = User::query()->create([
            'name' => 'Support User',
            'email' => 'support-id@wifi-roam.test',
            'password' => Hash::make('SuppPass#2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $support->id, 'role_id' => $supportRoleId]);

        // Unauthorized role denied on all identity admin endpoints
        $this->actingAs($support, 'sanctum')->getJson('/api/v1/admin/roles')->assertStatus(403);
        $this->actingAs($support, 'sanctum')->getJson('/api/v1/admin/users')->assertStatus(403);
        $this->actingAs($support, 'sanctum')->postJson('/api/v1/admin/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@wifi-roam.test',
            'password' => 'StrongPass#99',
            'role_slug' => 'finance_admin',
        ])->assertStatus(403);

        // Verify exactly the eight enabled portal roles; deferred agent sales remains excluded.
        $roles = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/v1/admin/roles')
            ->assertOk()
            ->assertJsonCount(8, 'data.roles');
        $this->assertEqualsCanonicalizing([
            'super_admin',
            'general_manager',
            'finance_admin',
            'network_ops',
            'support_agent',
            'partner_owner',
            'partner_operator',
            'customer_account',
        ], array_column($roles->json('data.roles'), 'slug'));

        // Super admin creates a new finance account (password redacted in audit log)
        config(['wifi_roam.require_username_transition' => true]);
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/v1/admin/users', [
                'name' => 'Invalid Password',
                'username' => 'weak.finance',
                'email' => 'weak-finance@wifi-roam.test',
                'password' => 'SecretFinance2026',
                'role_slug' => 'finance_admin',
            ])->assertUnprocessable()->assertJsonValidationErrors('password', 'error.details.fields');

        $created = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/v1/admin/users', [
                'name' => 'New Finance Officer',
                'username' => 'Finance.Officer',
                'email' => 'new-finance@wifi-roam.test',
                'password' => 'SecretFinance#2026',
                'role_slug' => 'finance_admin',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.username', 'finance.officer')
            ->assertJsonPath('data.roles.0', 'finance_admin');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/v1/admin/users', [
                'name' => 'Duplicate Username',
                'username' => 'FINANCE.OFFICER',
                'email' => 'duplicate-finance@wifi-roam.test',
                'password' => 'SecretFinance#2026',
                'role_slug' => 'finance_admin',
            ])->assertStatus(409);

        $newUserId = (int) $created->json('data.id');
        $auditMeta = (string) DB::table('audit_logs')
            ->where('action', 'identity.user_created')
            ->where('target_id', (string) $newUserId)
            ->value('metadata_redacted_json');
        $this->assertStringNotContainsString('SecretFinance#2026', $auditMeta);
        $this->assertStringContainsString('[REDACTED]', $auditMeta);

        // Super admin updates account role & suspends it
        $this->actingAs($superAdmin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$newUserId}", [
                'role_slug' => 'network_ops',
                'status' => 'SUSPENDED',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonPath('data.roles.0', 'network_ops');

        // Super admin lists users
        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/v1/admin/users')
            ->assertOk();
    }

    public function test_guest_voucher_contract_enforces_proof_across_all_three_credential_modes_and_prevents_takeover(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]); // Retained future binding contract only.
        $now = now('UTC');
        $admin = User::factory()->create(['status' => 'ACTIVE']);
        $customerA = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $customerA->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);
        $customerB = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $customerB->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);

        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'ROAM-3MODES',
            'name_ar' => 'باقة الأنماط الثلاثة',
            'name_en' => 'Three Modes Package',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $makeVoucher = function (string $mode, int $verNum) use ($pkgId, $now, $admin): array {
            $verId = DB::table('package_versions')->insertGetId([
                'package_id' => $pkgId,
                'version_number' => $verNum,
                'data_limit_bytes' => 2_000_000_000,
                'time_limit_seconds' => 3600,
                'validity_duration_seconds' => 86400,
                'rate_limit_up_kbps' => 1024,
                'rate_limit_down_kbps' => 2048,
                'credential_mode' => $mode,
                'list_price' => '250.0000',
                'currency_code' => 'YER',
                'effective_from_utc' => $now->copy()->subDay(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $batch = app(VoucherGeneratorService::class)->generateBatch(
                packageVersionId: $verId,
                quantity: 1,
                fundingType: 'COMMERCIAL_PREPAID',
                actorUserId: $admin->id,
            );

            return $batch['vouchers'][0];
        };

        $codeOnly = $makeVoucher('CODE_ONLY', 1);
        $equalCreds = $makeVoucher('EQUAL_CREDENTIALS', 2);
        $distinctCreds = $makeVoucher('DISTINCT_CREDENTIALS', 3);

        // 1. CODE_ONLY works directly without account or password
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => $codeOnly['username']])
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.credential_mode', 'CODE_ONLY')
            ->assertJsonPath('data.remaining_bytes', 2_000_000_000);

        // 2. EQUAL_CREDENTIALS rejects empty password (no empty-password bypass) and accepts matching password
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => $equalCreds['username']])
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.status', 'NOT_FOUND');

        $this->postJson('/api/v1/public/vouchers/status', [
            'voucher_code' => $equalCreds['username'],
            'voucher_password' => $equalCreds['username'],
        ])
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.credential_mode', 'EQUAL_CREDENTIALS');

        $this->postJson('/api/v1/public/vouchers/status', [
            'voucher_code' => $equalCreds['username'],
            'voucher_password' => 'WRONGPASS',
        ])->assertOk()->assertJsonPath('data.found', false)->assertJsonPath('data.status', 'NOT_FOUND');

        // 3. DISTINCT_CREDENTIALS hides existence without valid password (anti-enumeration)
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => $distinctCreds['username']])
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.status', 'NOT_FOUND');

        $this->postJson('/api/v1/public/vouchers/status', [
            'voucher_code' => $distinctCreds['username'],
            'voucher_password' => $distinctCreds['password'],
        ])
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.credential_mode', 'DISTINCT_CREDENTIALS')
            ->assertJsonPath('data.remaining_bytes', 2_000_000_000);

        // 4. Voluntary binding of DISTINCT_CREDENTIALS requires valid password proof and blocks takeover by Customer B
        $this->actingAs($customerA, 'sanctum')
            ->postJson('/api/v1/customer/vouchers/bind', [
                'voucher_code' => $distinctCreds['username'],
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_VOUCHER_PROOF');

        $this->actingAs($customerA, 'sanctum')
            ->postJson('/api/v1/customer/vouchers/bind', [
                'voucher_code' => $distinctCreds['username'],
                'voucher_password' => $distinctCreds['password'],
            ])
            ->assertOk()
            ->assertJsonPath('data.linked', true);

        $this->actingAs($customerB, 'sanctum')
            ->postJson('/api/v1/customer/vouchers/bind', [
                'voucher_code' => $distinctCreds['username'],
                'voucher_password' => $distinctCreds['password'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VOUCHER_ALREADY_LINKED');
    }
}
