<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerStatusEmailService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Identity\Mail\RecoverAccountPassword;
use App\Modules\Identity\Services\AccountPhoneIdentity;
use App\Modules\Identity\Services\LoginThrottleService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\FundingEligibilityService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class CustomerWalletAndAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Retained customer feature contract: opt in only inside this isolated test instance.
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
    }

    private function attachValidReceiptEvidence(int $requestId): void
    {
        Storage::fake('recharge_evidence');
        $png = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt_');
        assert(is_string($tmp));
        file_put_contents($tmp, $png);
        $file = new UploadedFile($tmp, 'receipt.png', 'image/png', UPLOAD_ERR_OK, true);
        $this->post("/api/v1/customer/wallet/recharge-requests/{$requestId}/evidences", [
            'attachment' => $file,
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    private function createUserWithRole(string $email, string $roleSlug, ?int $partnerId = null): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $roleSlug.' User',
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        if ($partnerId !== null) {
            DB::table('tenant_memberships')->insert([
                'user_id' => $user->id,
                'partner_id' => $partnerId,
                'role_id' => $roleId,
                'status' => 'ACTIVE',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        return $user;
    }

    public function test_public_customer_registration_without_verification_and_strict_backend_rbac_isolation(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        config(['wifi_roam.require_username_transition' => true]);

        // Public self-registration succeeds without email/phone verification; ignores any escalated role field.
        $regResponse = $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Ali Customer',
            'username' => 'Ali.Customer',
            'email' => 'ali.customer@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
            'phone' => '777123456',
            'role' => 'super_admin', // Must be ignored
        ])->assertCreated();

        $regResponse
            ->assertJsonPath('data.user.username', 'ali.customer')
            ->assertJsonPath('data.user.portal_layer', 'CUSTOMER')
            ->assertJsonPath('data.user.roles.0', 'customer_account')
            ->assertJsonPath('data.wallet.balance', '0.0000')
            ->assertJsonPath('data.wallet.currency_code', 'YER');

        $customerId = (int) $regResponse->json('data.user.id');

        // Duplicate email registration rejected
        $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Ali Clone',
            'username' => 'ali.clone',
            'email' => 'ali.customer@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertStatus(409);

        // The unique username is case-insensitive across all accounts.
        $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Another Customer',
            'username' => 'ALI.CUSTOMER',
            'email' => 'another.customer@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertStatus(409);
        $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Missing Username',
            'email' => 'missing@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertUnprocessable();

        // A newly registered username account must not use legacy email login.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ali.customer@example.com',
            'password' => 'CustomerPass#2026',
        ])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', [
            'username' => 'ALI.CUSTOMER',
            'password' => 'CustomerPass#2026',
        ])->assertOk()->assertJsonPath('data.user.portal_layer', 'CUSTOMER');

        // New passwords must contain a number and a real symbol.
        foreach (['WeakPassword2026', 'WeakPassword!'] as $weakPassword) {
            $this->postJson('/api/v1/auth/customer/register', [
                'phone' => sprintf('770%06d', User::query()->count() + 1000),
                'name' => 'Invalid Password',
                'username' => 'weak.password',
                'password' => $weakPassword,
                'password_confirmation' => $weakPassword,
            ])->assertUnprocessable()->assertJsonValidationErrors('password', 'error.details.fields');
        }
        $this->assertDatabaseMissing('users', ['username' => 'weak.password']);
        $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Missing Phone',
            'username' => 'missing.phone',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone', 'error.details.fields');

        // Anonymous auth routes share a per-IP throttle window. Exercise the
        // next legitimate registration window without disabling security middleware.
        $this->travel(61)->seconds();

        // Multiple accounts without email are distinct and get normal zero-balance wallets.
        foreach (['without.mail.one', 'without.mail.two'] as $username) {
            $created = $this->postJson('/api/v1/auth/customer/register', [
                'phone' => sprintf('770%06d', User::query()->count() + 1000),
                'name' => 'Customer Without Email',
                'username' => $username,
                'password' => 'CustomerPass#2026',
                'password_confirmation' => 'CustomerPass#2026',
            ])->assertCreated()
                ->assertJsonPath('data.user.email', null)
                ->assertJsonPath('data.user.username', $username)
                ->assertJsonPath('data.wallet.balance', '0.0000');
            $this->assertDatabaseHas('users', ['id' => $created->json('data.user.id'), 'email' => null]);
            $this->postJson('/api/v1/auth/login', [
                'username' => $username,
                'password' => 'CustomerPass#2026',
            ])->assertOk()->assertJsonPath('data.user.id', $created->json('data.user.id'));
        }
        // The local, country-code and international spellings reserve the same number.
        $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Duplicate Phone',
            'username' => 'duplicate.phone',
            'phone' => '967777123456',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertStatus(409);
        $this->assertDatabaseMissing('users', ['username' => 'duplicate.phone']);
        $this->travelBack();

        /** @var User $customer */
        $customer = User::query()->findOrFail($customerId);
        Sanctum::actingAs($customer);

        // Permitted customer endpoints work
        $this->getJson('/api/v1/customer/dashboard')->assertOk();
        $this->getJson('/api/v1/customer/profile')->assertOk()->assertJsonPath('data.profile.phone', '+967777123456');
        $this->getJson('/api/v1/customer/wallet')->assertOk()->assertJsonPath('data.wallet.balance', '0.0000');

        // All privileged / partner / agent / export endpoints are strictly forbidden on backend
        $this->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->postJson('/api/v1/admin/customers/'.$customerId.'/wallet/fund', [
            'amount' => '1000',
            'reason' => 'Self credit attempt',
            'idempotency_key' => 'self-credit-1',
        ])->assertForbidden();
        $this->getJson('/api/v1/admin/finance/accounting-dashboard')->assertForbidden();
        $this->getJson('/api/v1/admin/partners')->assertForbidden();
        $this->getJson('/api/v1/partner/financial-dashboard')->assertForbidden();
        $this->getJson('/api/v1/partner/networks')->assertForbidden();
        $this->postJson('/api/v1/agent/sales/orders')->assertForbidden();

        // Permitted security operation: change own password
        $this->postJson('/api/v1/auth/password', [
            'current_password' => 'CustomerPass#2026',
            'new_password' => 'NewCustomerPass#2026',
        ])->assertOk();
    }

    public function test_wallet_recharge_requests_idempotent_approval_rejection_and_unauthorized_funding_blocked(): void
    {
        $admin = $this->createUserWithRole('finance@example.com', 'finance_admin');
        $support = $this->createUserWithRole('support@example.com', 'support_agent');
        $partner = $this->createUserWithRole('partner@example.com', 'partner_owner');

        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Salim Wallet',
            'email' => 'salim@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        // Customer submits two recharge requests -> balance MUST remain 0.0000
        Sanctum::actingAs($customer);
        $req1 = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'KURAIMI-REF-9001',
            'customer_notes' => 'Transfer from Kuraimi',
        ])->assertCreated();
        $req1Id = (int) $req1->json('data.recharge_request.id');
        $this->attachValidReceiptEvidence($req1Id);

        $req2 = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'CASH-REF-9002',
        ])->assertCreated();
        $req2Id = (int) $req2->json('data.recharge_request.id');

        $this->getJson('/api/v1/customer/wallet')->assertOk()->assertJsonPath('data.wallet.balance', '0.0000');

        // Unauthorized users (support_agent, partner_owner) cannot fund or approve recharge requests
        foreach ([$support, $partner] as $unauthorized) {
            Sanctum::actingAs($unauthorized);
            $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
                'amount' => '500',
                'reason' => 'Unauthorized',
                'idempotency_key' => 'unauth-'.$unauthorized->id,
            ])->assertForbidden();
            $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$req1Id.'/approve', [
                'idempotency_key' => 'unauth-approve-'.$unauthorized->id,
            ])->assertForbidden();
        }

        // Finance Admin approves req1 with idempotency key
        Sanctum::actingAs($admin);
        $approve1 = $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$req1Id.'/approve', [
            'approved_amount' => '2500.00',
            'review_notes' => 'Verified transfer receipt',
            'idempotency_key' => 'approve-req1-key',
            'receipt_verified' => true,
        ])->assertOk();
        $approve1
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.wallet.balance', '2500.0000')
            ->assertJsonPath('data.recharge_request.status', 'APPROVED');

        // Repeated approval with SAME idempotency key replays cleanly without double-crediting
        $approveReplay = $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$req1Id.'/approve', [
            'approved_amount' => '2500.00',
            'review_notes' => 'Verified transfer receipt',
            'idempotency_key' => 'approve-req1-key',
            'receipt_verified' => true,
        ])->assertOk();
        $approveReplay
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.wallet.balance', '2500.0000');

        // Repeated approval with DIFFERENT idempotency key is rejected (already processed)
        $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$req1Id.'/approve', [
            'approved_amount' => '2500.00',
            'idempotency_key' => 'approve-req1-second-attempt',
            'receipt_verified' => true,
        ])->assertStatus(409);

        // Finance Admin rejects req2 -> balance stays 2500.0000
        $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$req2Id.'/reject', [
            'review_notes' => 'Receipt reference not found',
        ])->assertOk()->assertJsonPath('data.recharge_request.status', 'REJECTED');

        // Verify wallet balance is exactly 2500.0000 and ZERO earned service revenue was posted
        $this->assertSame('2500.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(1, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->count());

        $revenueAccountIds = DB::table('ledger_accounts')->where('account_type', 'REVENUE')->pluck('id');
        $revenueCredits = $revenueAccountIds->isEmpty()
            ? '0.0000'
            : (string) DB::table('journal_lines')->whereIn('ledger_account_id', $revenueAccountIds)->sum('credit_amount');
        $this->assertSame(0, bccomp($revenueCredits, '0.0000', 4));
    }

    public function test_direct_funding_accepts_maximum_length_keys_and_binds_replay_to_canonical_identity(): void
    {
        $admin = $this->createUserWithRole('fund-key-finance@example.com', 'finance_admin');
        $customer = $this->createUserWithRole('fund-key-customer@example.com', 'customer_account');
        $other = $this->createUserWithRole('fund-key-other@example.com', 'customer_account');
        app(CustomerAccountService::class)->ensureWalletForUser((int) $other->id);
        Sanctum::actingAs($admin);

        $url = '/api/v1/admin/customers/'.$customer->id.'/wallet/fund';
        $otherUrl = '/api/v1/admin/customers/'.$other->id.'/wallet/fund';
        $shortKey = str_repeat('s', 128 - mb_strlen('je:wallet-fund:'));
        $longKey = str_repeat('k', 128);
        $longReference = str_repeat('A', 116).'BANK-KEY-001';
        $this->assertSame(128, mb_strlen($longReference));

        $this->postJson($url, [
            'amount' => '5.2500',
            'reference' => 'CASH-KEY-BOUNDARY',
            'idempotency_key' => $shortKey,
        ])->assertCreated()->assertJsonPath('data.wallet.balance', '5.2500');
        $this->assertDatabaseHas('journal_entries', ['idempotency_key' => 'je:wallet-fund:'.$shortKey]);

        $payload = [
            'amount' => '12.3456',
            'reference' => $longReference,
            'payment_method' => 'BANK_TRANSFER',
            'provider_name' => 'Kuraimi',
            'receiving_account' => '001-20',
            'idempotency_key' => $longKey,
        ];
        $fund = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.wallet.balance', '17.5956')
            ->assertJsonPath('data.idempotent_replay', false);
        $txId = (int) $fund->json('data.transaction.id');
        $journalId = (int) $fund->json('data.transaction.journal_entry_id');
        $registryId = (int) $fund->json('data.funding_registry_id');
        $this->assertDatabaseHas('customer_wallet_transactions', [
            'id' => $txId, 'idempotency_key' => $longKey, 'reference_id' => $longReference,
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $journalId, 'idempotency_key' => 'je:wallet-fund-v2:'.hash('sha256', $longKey),
        ]);

        // Exact and canonically equivalent payment identities replay the original transaction.
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.transaction.id', $txId);
        $this->postJson($url, array_replace($payload, [
            'reference' => str_repeat('a', 116).'bank key 001',
            'provider_name' => 'Al Kuraimi Bank',
            'receiving_account' => '00120',
        ]))->assertOk()->assertJsonPath('data.transaction.id', $txId);

        foreach ([
            ['reference' => 'BANK-KEY-002'],
            ['payment_method' => 'REMITTANCE'],
            ['provider_name' => 'CAC Bank'],
            ['receiving_account' => '00220'],
            ['amount' => '12.3457'],
        ] as $changed) {
            $this->postJson($url, array_replace($payload, $changed))->assertStatus(409)
                ->assertJsonPath('error.code', 'WALLET_FUNDING_FAILED');
        }
        $this->postJson($otherUrl, $payload)->assertStatus(409);

        $this->assertDatabaseHas('customer_wallets', ['user_id' => $customer->id, 'balance' => '17.5956']);
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $other->id, 'balance' => '0.0000']);
        $this->assertDatabaseHas('wallet_funding_evidence_registry', [
            'id' => $registryId,
            'wallet_transaction_id' => $txId,
            'journal_entry_id' => $journalId,
            'external_reference_raw' => $longReference,
            'status' => 'CONSUMED',
        ]);
        $this->assertSame(2, DB::table('customer_wallet_transactions')->count());
        $this->assertSame(2, DB::table('journal_entries')->count());
        $this->assertSame(4, DB::table('journal_lines')->count());
        $this->assertSame(2, DB::table('wallet_funding_evidence_registry')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'customer.wallet_funded_by_admin')->count());

        // Rollback must refuse to truncate the full reference already recorded.
        $migration = require database_path('migrations/2026_12_26_000004_expand_customer_wallet_transaction_reference.php');
        try {
            $migration->down();
            $this->fail('Narrowing the schema would lose a persisted reference.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot safely narrow wallet transaction references', $e->getMessage());
        }
        $this->assertDatabaseHas('customer_wallet_transactions', ['id' => $txId, 'reference_id' => $longReference]);
    }

    public function test_direct_funding_unique_violation_recovery_never_returns_the_winning_other_wallet(): void
    {
        $admin = $this->createUserWithRole('fund-race-finance@example.com', 'finance_admin');
        $winner = $this->createUserWithRole('fund-race-winner@example.com', 'customer_account');
        $other = $this->createUserWithRole('fund-race-other@example.com', 'customer_account');
        app(CustomerAccountService::class)->ensureWalletForUser((int) $other->id);
        $key = 'fund-race-shared-key';
        $service = app(CustomerWalletService::class);
        $original = $service->fundWalletByAdmin((int) $winner->id, '25.0000', 'RACE-REF', $key, (int) $admin->id);

        // With the winning row already visible, fault-inject a duplicate-key exception.
        // This deterministically exercises the catch/recovery path, not real concurrent workers.
        $injected = false;
        $connection = DB::connection();
        $connection->beforeExecuting(function (string $query, array $bindings) use (&$injected, $connection, $key): void {
            if (! $injected && str_contains($query, 'customer_wallet_transactions') && in_array($key, $bindings, true)) {
                $injected = true;
                throw new UniqueConstraintViolationException(
                    $connection->getName(), $query, $bindings, new PDOException('Injected duplicate key')
                );
            }
        });

        Sanctum::actingAs($admin);
        $response = $this->postJson('/api/v1/admin/customers/'.$other->id.'/wallet/fund', [
            'amount' => '25.0000',
            'reference' => 'RACE-REF',
            'idempotency_key' => $key,
        ])->assertStatus(409)->assertJsonPath('error.code', 'WALLET_FUNDING_FAILED');

        $this->assertTrue($injected);
        $this->assertNull($response->json('data.wallet'));
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $winner->id, 'balance' => '25.0000']);
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $other->id, 'balance' => '0.0000']);
        $this->assertDatabaseHas('customer_wallet_transactions', [
            'id' => (int) $original['transaction']['id'],
            'user_id' => $winner->id,
            'idempotency_key' => $key,
        ]);
        $this->assertSame(1, DB::table('customer_wallet_transactions')->count());
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->count());
        $this->assertSame(1, DB::table('journal_entries')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'customer.wallet_funded_by_admin')->count());
    }

    public function test_wallet_funding_reversal_replay_rejects_changed_reason_or_inconsistent_journal_link(): void
    {
        $admin = $this->createUserWithRole('rev-key-finance@example.com', 'finance_admin');
        $customer = $this->createUserWithRole('rev-key-customer@example.com', 'customer_account');
        Sanctum::actingAs($admin);

        $fund = $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '24.5000',
            'reference' => 'REVERSAL-KEY-001',
            'idempotency_key' => 'rev-key-original',
        ])->assertCreated();
        $registryId = (int) $fund->json('data.funding_registry_id');
        $originalJournalId = (int) $fund->json('data.transaction.journal_entry_id');
        $url = "/api/v1/admin/wallet-funding-registry/{$registryId}/reverse";
        $payload = ['reason' => 'Verified duplicate deposit', 'idempotency_key' => 'rev-key-correction'];

        $reverse = $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.wallet.balance', '0.0000');
        $reversalJournalId = (int) $reverse->json('data.reversal_journal_entry_id');
        $reversalTxId = (int) $reverse->json('data.reversal_transaction.id');

        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.reversal_transaction.id', $reversalTxId);
        $this->postJson($url, array_replace($payload, ['reason' => 'Different verified reason']))->assertStatus(409);

        // Even a structurally valid FK can point at the wrong journal entry; never report it as success.
        DB::table('wallet_funding_evidence_registry')->where('id', $registryId)->update([
            'reversal_journal_entry_id' => $originalJournalId,
        ]);
        $this->postJson($url, $payload)->assertStatus(409);
        DB::table('wallet_funding_evidence_registry')->where('id', $registryId)->update([
            'reversal_journal_entry_id' => $reversalJournalId,
        ]);

        $this->assertDatabaseHas('wallet_funding_evidence_registry', [
            'id' => $registryId,
            'status' => 'REVERSED',
            'reversal_reason' => $payload['reason'],
            'reversal_wallet_transaction_id' => $reversalTxId,
            'reversal_journal_entry_id' => $reversalJournalId,
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $reversalJournalId, 'reverses_journal_entry_id' => $originalJournalId,
        ]);
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $customer->id, 'balance' => '0.0000']);
        $this->assertSame(2, DB::table('customer_wallet_transactions')->count());
        $this->assertSame(2, DB::table('journal_entries')->count());
        $this->assertSame(4, DB::table('journal_lines')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'customer.wallet_funding_reversed')->count());
    }

    public function test_admin_customer_purchase_audit_never_discloses_the_customers_voucher_credential(): void
    {
        $admin = $this->createUserWithRole('audit-buy-admin@example.com', 'super_admin');
        $finance = $this->createUserWithRole('audit-buy-finance@example.com', 'finance_admin');
        $support = $this->createUserWithRole('audit-buy-support@example.com', 'support_agent');
        $customer = $this->createUserWithRole('audit-buy-owner@example.com', 'customer_account');
        $otherCustomer = $this->createUserWithRole('audit-buy-other@example.com', 'customer_account');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('AUDIT-CODE-ONLY', 'CODE_ONLY', 1000000000);
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $batch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '250.0000', 'AUDIT-BUY-DEP', 'audit-buy-funding', (int) $admin->id);

        Sanctum::actingAs($customer);
        $purchase = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'audit-buy-purchase',
        ])->assertCreated();
        $purchaseId = (int) $purchase->json('data.purchase.id');
        $voucherId = (int) $purchase->json('data.purchase.card.voucher_id');
        $voucherCode = (string) $purchase->json('data.purchase.card.username');
        $this->assertNotEmpty($voucherCode);
        $this->assertSame($voucherCode, DB::table('vouchers')->where('id', $voucherId)->value('username_display'));
        $voucherUuid = (string) DB::table('vouchers')->where('id', $voucherId)->value('uuid');

        // The owner retains access to the purchased code; the audit listing must never disclose it.
        $this->getJson('/api/v1/customer/purchases/'.$purchaseId)->assertOk()
            ->assertJsonPath('data.purchase.card.username', $voucherCode);
        $this->getJson('/api/v1/customer/purchases')->assertOk()
            ->assertJsonPath('data.purchases.0.card.username', $voucherCode);
        $this->getJson('/api/v1/customer/dashboard')->assertOk()
            ->assertJsonPath('data.recent_purchases.0.card.username', $voucherCode);
        Sanctum::actingAs($support);
        $this->getJson('/api/v1/admin/customer-purchases')->assertForbidden();
        $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()
            ->assertJsonPath('data.wallet', null)
            ->assertJsonPath('data.customer.wallet', null)
            ->assertJsonCount(0, 'data.purchases')
            ->assertJsonCount(0, 'data.audit_events')
            ->assertDontSee($voucherCode, false);

        foreach ([$finance, $admin] as $auditor) {
            Sanctum::actingAs($auditor);
            $this->getJson('/api/v1/admin/customer-purchases')->assertOk()
                ->assertJsonCount(1, 'data.purchases')
                ->assertJsonPath('data.purchases.0.id', $purchaseId)
                ->assertJsonPath('data.purchases.0.price_amount', '250.0000')
                ->assertJsonPath('data.purchases.0.voucher_uuid', $voucherUuid)
                ->assertJsonMissingPath('data.purchases.0.username_display')
                ->assertDontSee($voucherCode, false);
            $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()
                ->assertJsonPath('data.purchases.0.card.voucher_id', $voucherId)
                ->assertJsonPath('data.purchases.0.card.username', null)
                ->assertJsonPath('data.purchases.0.card.password', null)
                ->assertDontSee($voucherCode, false);
        }

        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/status', [
            'status' => 'CLOSED', 'reason' => 'Unresolved purchased card',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'STATUS_UPDATE_FAILED');
        $this->assertSame('ACTIVE', $customer->fresh()->status);
        $this->assertDatabaseHas('customer_card_purchases', ['id' => $purchaseId, 'user_id' => $customer->id, 'voucher_id' => $voucherId]);

        Sanctum::actingAs($otherCustomer);
        $this->getJson('/api/v1/customer/purchases/'.$purchaseId)->assertNotFound();
        $this->getJson('/api/v1/admin/customer-purchases')->assertForbidden();

        // Real server accounting, not an artificial exhausted status or a
        // manually inserted entitlement: the prepaid 250 YER must be consumed.
        $partner = SyntheticRoamingFixtures::createPartner('CLOSURE-FIN-P');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'CLOSURE-FIN-N');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'nas-closure-fin', '10.200.55.12', 'V7');
        app(TariffManagerService::class)->publishTariffVersion($partner, null, '250.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);
        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);

        $closurePath = '/api/v1/admin/customers/'.$customer->id.'/status';
        $closure = ['status' => 'CLOSED', 'reason' => 'Customer requested closure'];
        Sanctum::actingAs($admin);
        $this->assertSame('ACCEPT', $roaming->authorize('nas-closure-fin', $voucherCode, '', 'closure-fin-1', null, '10.200.55.12')['decision']);
        $accounting->ingest('nas-closure-fin', 'closure-fin-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.55.12');
        $accounting->ingest('nas-closure-fin', 'closure-fin-1', 'Stop', 500000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.55.12');
        $billing->processPendingOutbox();
        $this->patchJson($closurePath, $closure)->assertUnprocessable();

        $this->assertSame('ACCEPT', $roaming->authorize('nas-closure-fin', $voucherCode, '', 'closure-fin-2', null, '10.200.55.12')['decision']);
        $accounting->ingest('nas-closure-fin', 'closure-fin-2', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.55.12');
        $accounting->ingest('nas-closure-fin', 'closure-fin-2', 'Stop', 500000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.55.12');
        $this->assertDatabaseHas('vouchers', ['id' => $voucherId, 'status' => 'EXHAUSTED']);
        $this->patchJson($closurePath, $closure)->assertUnprocessable();
        $billing->processPendingOutbox();

        $journalCount = DB::table('journal_entries')->count();
        $this->patchJson($closurePath, $closure)->assertOk()->assertJsonPath('data.customer.status', 'CLOSED');
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $customer->id, 'status' => 'FROZEN']);
        $this->assertDatabaseHas('customer_card_purchases', ['id' => $purchaseId, 'user_id' => $customer->id, 'voucher_id' => $voucherId]);
        $this->assertSame($journalCount, DB::table('journal_entries')->count());
    }

    public function test_atomic_card_purchase_server_pricing_idempotency_roaming_consumption_revenue_and_settlement_integrity(): void
    {
        $admin = $this->createUserWithRole('super@example.com', 'super_admin');

        // Set up Partner 1 + Network A + Router A, and Partner 2 + Network B for isolation check
        $partnerA = SyntheticRoamingFixtures::createPartner('PARTNER-FIN-A');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-FIN-A');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-fin-a', '10.200.55.10', 'V7');

        $partnerB = SyntheticRoamingFixtures::createPartner('PARTNER-FIN-B');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-FIN-B');

        $partnerAUser = $this->createUserWithRole('owner.a@example.com', 'partner_owner', $partnerA);
        $partnerBUser = $this->createUserWithRole('owner.b@example.com', 'partner_owner', $partnerB);

        // Publish package (2 GB, authoritative server price = 1500.0000 YER)
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-CUST-2GB', 'CODE_ONLY', 2000000000, 7200, 86400 * 7, '1500.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');

        // Generate and approve an existing commercial batch (3 cards) for customer FIFO purchasing
        // (proves card generation != earned revenue and customer purchase allocates existing inventory)
        $gen = app(VoucherGeneratorService::class);
        $inventoryBatch = $gen->generateBatch($variantId, 3, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $inventoryBatch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        // Register two customers (Customer 1 and Customer 2 for cross-customer isolation)
        $reg1 = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Nadia Buyer',
            'email' => 'nadia@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer1 = User::query()->findOrFail((int) $reg1->json('data.user.id'));

        $reg2 = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Omar Other',
            'email' => 'omar@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer2 = User::query()->findOrFail((int) $reg2->json('data.user.id'));

        // Customer 1 tries to purchase with 0 balance -> rejected cleanly, no voucher created
        Sanctum::actingAs($customer1);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'purchase-fail-0bal',
        ])->assertStatus(422)->assertJsonPath('error.code', 'CARD_PURCHASE_FAILED');

        // Admin funds Customer 1 wallet with 2000.0000 YER (enough for 1 card of 1500, NOT 2 cards)
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customers/'.$customer1->id.'/wallet/fund', [
            'amount' => '2000.00',
            'reference' => 'DEP-2026-001',
            'notes' => 'Initial verified deposit',
            'idempotency_key' => 'fund-nadia-1',
        ])->assertCreated()->assertJsonPath('data.wallet.balance', '2000.0000');

        // Customer 1 purchases card — sends tampered price_amount=1.00 which MUST be ignored
        Sanctum::actingAs($customer1);
        $purchaseRes = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'price_amount' => '1.00', // Tampered client value
            'idempotency_key' => 'purchase-nadia-card-1',
        ])->assertCreated();

        $purchaseRes
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.purchase.price_amount', '1500.0000')
            ->assertJsonPath('data.wallet.balance', '500.0000');

        $purchaseId = (int) $purchaseRes->json('data.purchase.id');
        $voucherId = (int) $purchaseRes->json('data.purchase.card.voucher_id');
        $voucherCode = (string) $purchaseRes->json('data.purchase.card.username');
        $this->assertNotEmpty($voucherCode);
        $this->assertSame(3, DB::table('vouchers')->count());
        $this->assertSame((int) $inventoryBatch['vouchers'][0]['id'], $voucherId);

        // Idempotent replay with same key returns same purchase, balance remains 500.0000
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'purchase-nadia-card-1',
        ])->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.purchase.id', $purchaseId)
            ->assertJsonPath('data.wallet.balance', '500.0000');

        // Second purchase with new key exceeds remaining 500.0000 balance -> blocked cleanly (no overspend / negative balance)
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'purchase-nadia-card-2',
        ])->assertStatus(422)->assertJsonPath('error.code', 'CARD_PURCHASE_FAILED');
        $this->assertSame('500.0000', DB::table('customer_wallets')->where('user_id', $customer1->id)->value('balance'));

        // Cross-customer isolation: Customer 2 cannot view Customer 1's purchase
        Sanctum::actingAs($customer2);
        $this->getJson('/api/v1/customer/purchases/'.$purchaseId)->assertNotFound();

        // Verify purchased card is ledger-backed & eligible for FreeRADIUS roaming!
        $voucherRow = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertNotNull($voucherRow);
        $eligibility = app(FundingEligibilityService::class)->verifyVoucherEligibility($voucherRow, true);
        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('COMMERCIAL_PREPAID', (string) $voucherRow->funding_type);

        // CRITICAL ACCOUNTING INVARIANT: Before any internet consumption, earned service revenue MUST be 0.0000!
        Sanctum::actingAs($admin);
        $preUsageDash = $this->getJson('/api/v1/admin/finance/accounting-dashboard')->assertOk();
        $preUsageDash
            ->assertJsonPath('data.accounting_basis', 'CONSUMPTION_ONLY_RECOGNITION')
            ->assertJsonPath('data.recognized_consumption_revenue.recognized_consumption_value', '0.0000')
            ->assertJsonPath('data.recognized_consumption_revenue.platform_commission_amount', '0.0000')
            ->assertJsonPath('data.recognized_consumption_revenue.network_owner_entitlements_amount', '0.0000')
            ->assertJsonPath('data.liabilities_and_non_revenue.customer_wallet_funding_total', '2000.0000')
            ->assertJsonPath('data.liabilities_and_non_revenue.customer_wallet_available_balances_total', '500.0000')
            ->assertJsonPath('data.liabilities_and_non_revenue.customer_card_purchases_total', '1500.0000')
            ->assertJsonPath('data.liabilities_and_non_revenue.unconsumed_prepaid_obligations_balance', '1500.0000');

        // Publish approved tariff for Partner A: 100.0000 YER per GB (default platform commission rate from config)
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($partnerA, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);

        // Simulate actual validated roaming consumption on Network A: 1,000,000,000 bytes (1 GB decimal or binary per UsageBillingService)
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $authResult = $roaming->authorize('nas-fin-a', $voucherCode, '', 'sess-cust-1', null, '10.200.55.10');
        $this->assertSame('ACCEPT', $authResult['decision']);

        $acct->ingest('nas-fin-a', 'sess-cust-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.55.10');
        $acct->ingest('nas-fin-a', 'sess-cust-1', 'Stop', 1073741824, 0, 0, 0, 600, null, 'User-Request', null, '10.200.55.10'); // 1 GiB

        // Process consumption billing
        $billing = app(UsageBillingService::class);
        $posted = $billing->processPendingOutbox();
        $this->assertGreaterThanOrEqual(1, $posted);

        $entitlement = DB::table('partner_entitlements')->where('partner_id', $partnerA)->first();
        $this->assertNotNull($entitlement);
        $gross = bcadd((string) $entitlement->gross_amount, '0', 4);
        $commission = bcadd((string) $entitlement->platform_commission_amount, '0', 4);
        $net = bcadd((string) $entitlement->net_partner_amount, '0', 4);
        $this->assertTrue(bccomp($gross, '0.0000', 4) > 0);
        // Fundamental identity: Net Entitlement = Recognized Consumption Value - Platform Commission
        $this->assertSame($net, bcsub($gross, $commission, 4));

        // Partner A Financial Dashboard shows exact recognized consumption, commission, net earned, and outstanding
        Sanctum::actingAs($partnerAUser);
        $partnerDash1 = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $partnerDash1
            ->assertJsonPath('data.summary.recognized_consumption_value', $gross)
            ->assertJsonPath('data.summary.platform_commission_amount', $commission)
            ->assertJsonPath('data.summary.net_earned_amount', $net)
            ->assertJsonPath('data.summary.settled_amount', '0.0000')
            ->assertJsonPath('data.summary.outstanding_amount', $net);

        // Partner B isolation: Partner B sees ZERO of Partner A's consumption/entitlements
        Sanctum::actingAs($partnerBUser);
        $partnerBDash = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $partnerBDash
            ->assertJsonPath('data.summary.recognized_consumption_value', '0.0000')
            ->assertJsonPath('data.summary.net_earned_amount', '0.0000')
            ->assertJsonPath('data.summary.outstanding_amount', '0.0000');

        // Now perform PARTIAL settlement, then COMPLETE settlement, and verify settled amounts are NEVER double-counted in outstanding!
        $periodId = (int) $entitlement->accounting_period_id;
        $lifecycle = app(MonthlySettlementService::class);

        $statementId = $lifecycle->generateOrRefreshStatement($partnerA, $periodId, 'YER');
        $lifecycle->transitionLifecycle($statementId, 'UNDER_REVIEW', $admin->id);
        $lifecycle->transitionLifecycle($statementId, 'RECONCILED', $admin->id);

        // Partial settlement of half the net entitlement
        $partialAmount = bcdiv($net, '2', 4);
        $remainingAfterPartial = bcsub($net, $partialAmount, 4);

        $lifecycle->recordPayment(
            statementId: $statementId,
            amount: $partialAmount,
            paymentSource: 'BANK_TRANSFER',
            paymentReference: 'PAY-PARTIAL-001',
            idempotencyKey: 'settle-partial-001',
            actorUserId: $admin->id,
            networkAllocations: [['network_id' => $netA, 'amount' => $partialAmount]],
        );

        Sanctum::actingAs($partnerAUser);
        $partnerDashPartial = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $partnerDashPartial
            ->assertJsonPath('data.summary.net_earned_amount', $net)
            ->assertJsonPath('data.summary.settled_amount', $partialAmount)
            ->assertJsonPath('data.summary.outstanding_amount', $remainingAfterPartial);

        // Complete settlement of remaining balance
        $lifecycle->recordPayment(
            statementId: $statementId,
            amount: $remainingAfterPartial,
            paymentSource: 'BANK_TRANSFER',
            paymentReference: 'PAY-FINAL-002',
            idempotencyKey: 'settle-final-002',
            actorUserId: $admin->id,
            networkAllocations: [['network_id' => $netA, 'amount' => $remainingAfterPartial]],
        );

        $partnerDashSettled = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $partnerDashSettled
            ->assertJsonPath('data.summary.recognized_consumption_value', $gross)
            ->assertJsonPath('data.summary.net_earned_amount', $net)
            ->assertJsonPath('data.summary.settled_amount', $net)
            ->assertJsonPath('data.summary.outstanding_amount', '0.0000');

        // New consumption AFTER completed settlement generates a new independent unpaid obligation
        $roaming->authorize('nas-fin-a', $voucherCode, '', 'sess-cust-2', null, '10.200.55.10');
        $acct->ingest('nas-fin-a', 'sess-cust-2', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.55.10');
        $acct->ingest('nas-fin-a', 'sess-cust-2', 'Stop', 536870912, 0, 0, 0, 300, null, 'User-Request', null, '10.200.55.10'); // 0.5 GiB
        $billing->processPendingOutbox();

        $newEntitlement = DB::table('partner_entitlements')->where('partner_id', $partnerA)->orderByDesc('id')->first();
        $newNet = bcadd((string) $newEntitlement->net_partner_amount, '0', 4);
        $totalNet = bcadd($net, $newNet, 4);

        $partnerDashPostNewUsage = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $partnerDashPostNewUsage
            ->assertJsonPath('data.summary.net_earned_amount', $totalNet)
            ->assertJsonPath('data.summary.settled_amount', $net)
            ->assertJsonPath('data.summary.outstanding_amount', $newNet);
    }

    public function test_legacy_phone_conflict_is_reserved_without_changing_accounts_or_wallets(): void
    {
        $a = $this->createUserWithRole('phone-a@example.test', 'customer_account');
        $b = $this->createUserWithRole('phone-b@example.test', 'customer_account');
        $admin = $this->createUserWithRole('phone-admin@example.test', 'super_admin');
        DB::table('customer_profiles')->insert([
            ['user_id' => $a->id, 'phone' => '777123456', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $b->id, 'phone' => '+967777123456', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $accounts = app(CustomerAccountService::class);
        $funding = app(CustomerWalletService::class);
        $funding->fundWalletByAdmin((int) $a->id, '25.0000', 'PHONE-A', 'phone-fund-a', (int) $admin->id);
        $funding->fundWalletByAdmin((int) $b->id, '50.0000', 'PHONE-B', 'phone-fund-b', (int) $admin->id);
        $walletA = $accounts->ensureWalletForUser((int) $a->id);
        $walletB = $accounts->ensureWalletForUser((int) $b->id);
        $journalCount = DB::table('journal_entries')->count();

        AccountPhoneIdentity::backfillLegacy();
        $this->assertDatabaseHas('account_phone_claims', ['phone' => '+967777123456', 'user_id' => null]);
        $this->assertDatabaseHas('customer_profiles', ['user_id' => $a->id, 'phone' => '777123456']);
        $this->assertSame('REVIEW_REQUIRED', $accounts->getCustomerProfile((int) $a->id)['phone_status']);
        $this->assertSame('REVIEW_REQUIRED', $accounts->getCustomerProfile((int) $b->id)['phone_status']);

        $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Conflicting Customer',
            'username' => 'phone.conflict',
            'phone' => '967777123456',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertStatus(409);
        $this->assertDatabaseMissing('users', ['username' => 'phone.conflict']);

        // A reviewed correction moves only that account, leaving the old number
        // reserved until its remaining owner is reviewed explicitly.
        Sanctum::actingAs($a);
        $change = $this->postJson('/api/v1/customer/modification-requests', [
            'requested_phone' => '777123457',
            'reason' => 'Correct legacy phone',
        ])->assertCreated();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customer-modification-requests/'.$change->json('data.modification_request.id').'/review', [
            'decision' => 'APPROVED',
            'review_notes' => 'Ownership review completed',
            'evidence_reference' => 'OWN-REF-LEGACY-01',
            'current_password' => 'StrongPass#2026',
        ])->assertOk();
        $this->assertDatabaseHas('account_phone_claims', ['phone' => '+967777123457', 'user_id' => $a->id]);
        $this->assertDatabaseHas('account_phone_claims', ['phone' => '+967777123456', 'user_id' => null]);

        // The reservation also rejects a privileged account using this number.
        $this->postJson('/api/v1/admin/users', [
            'name' => 'Duplicate Staff Phone',
            'username' => 'duplicate.staff',
            'email' => 'duplicate-staff@example.test',
            'phone' => '+967777123456',
            'password' => 'CustomerPass#2026',
            'role_slug' => 'support_agent',
        ])->assertStatus(409);

        Sanctum::actingAs($b);
        $claim = $this->postJson('/api/v1/customer/modification-requests', [
            'requested_phone' => '777123456',
            'reason' => 'Confirm remaining legacy phone',
        ])->assertCreated();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customer-modification-requests/'.$claim->json('data.modification_request.id').'/review', [
            'decision' => 'APPROVED',
            'review_notes' => 'Ownership review completed',
            'evidence_reference' => 'OWN-REF-LEGACY-02',
            'current_password' => 'StrongPass#2026',
        ])->assertOk();
        $this->assertDatabaseHas('account_phone_claims', ['phone' => '+967777123456', 'user_id' => $b->id]);
        $this->assertSame('RECORDED', $accounts->getCustomerProfile((int) $b->id)['phone_status']);
        $this->assertSame($journalCount, DB::table('journal_entries')->count());
        $this->assertDatabaseHas('customer_wallets', ['id' => $walletA->id, 'user_id' => $a->id, 'balance' => $walletA->balance]);
        $this->assertDatabaseHas('customer_wallets', ['id' => $walletB->id, 'user_id' => $b->id, 'balance' => $walletB->balance]);
        $this->assertSame('ACTIVE', $a->fresh()->status);
        $this->assertSame('ACTIVE', $b->fresh()->status);
    }

    public function test_account_modification_requests_and_admin_suspension_lifecycle(): void
    {
        $admin = $this->createUserWithRole('ops@example.com', 'super_admin');
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Initial Name',
            'email' => 'modify.me@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
            'phone' => '770000111',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        // Existing verified email and remotely active sessions must not survive a sensitive change.
        $customer->forceFill([
            'email_verified_at' => now('UTC'),
            'remember_token' => 'synthetic-remember-token',
        ])->save();
        $customer->createToken('second-device', ['customer_account']);
        $this->assertSame(2, $customer->tokens()->count());
        DB::table('sessions')->insert([
            'id' => 'customer-identity-change-session',
            'user_id' => $customer->id,
            'payload' => base64_encode('test-session'),
            'last_activity' => now()->timestamp,
        ]);
        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        $this->postJson('/api/v1/auth/recovery/request', ['email' => $customer->email])->assertStatus(202);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'modify.me@example.com']);

        // Customer submits modification request
        Sanctum::actingAs($customer);
        $modRes = $this->postJson('/api/v1/customer/modification-requests', [
            'requested_name' => 'Updated Official Name',
            'requested_email' => 'updated.modify@example.com',
            'requested_phone' => '777999888',
            'requested_address' => 'Mukalla, Hadramout',
            'reason' => 'Updated phone number and address',
        ])->assertCreated();
        $modId = (int) $modRes->json('data.modification_request.id');
        $modRes->assertJsonMissingPath('data.modification_request.reviewed_by_user_id')
            ->assertJsonMissingPath('data.modification_request.evidence_reference');

        // Admin reviews and approves modification request
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customer-modification-requests/'.$modId.'/review', [
            'decision' => 'APPROVED',
        ])->assertStatus(422);
        $this->assertSame('modify.me@example.com', $customer->fresh()->email);
        $this->assertSame(2, $customer->tokens()->count());

        $this->postJson('/api/v1/admin/customer-modification-requests/'.$modId.'/review', [
            'decision' => 'APPROVED',
            'review_notes' => 'Verified customer identity',
            'evidence_reference' => 'OWN-REF-MOD-01',
            'current_password' => 'StrongPass#2026',
        ])->assertOk()->assertJsonPath('data.modification_request.status', 'APPROVED');

        $this->assertSame('Updated Official Name', DB::table('users')->where('id', $customer->id)->value('name'));
        $this->assertSame('+967777999888', DB::table('customer_profiles')->where('user_id', $customer->id)->value('phone'));

        $this->assertSame('updated.modify@example.com', $customer->fresh()->email);
        $this->assertNull($customer->fresh()->email_verified_at);
        $this->assertNull($customer->fresh()->remember_token);
        $this->assertSame(0, $customer->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'customer-identity-change-session']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'modify.me@example.com']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'updated.modify@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'modify.me@example.com',
            'password' => 'CustomerPass#2026',
        ])->assertUnauthorized();

        Sanctum::actingAs($customer->fresh());
        $this->getJson('/api/v1/customer/modification-requests')
            ->assertOk()
            ->assertJsonPath('data.modification_requests.0.id', $modId)
            ->assertJsonPath('data.modification_requests.0.status', 'APPROVED')
            ->assertJsonPath('data.modification_requests.0.review_notes', 'Verified customer identity')
            ->assertJsonMissingPath('data.modification_requests.0.reviewed_by_user_id')
            ->assertJsonMissingPath('data.modification_requests.0.evidence_reference');
        Sanctum::actingAs($admin);

        // Admin suspends customer with reason -> customer login blocked
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/status', [
            'status' => 'SUSPENDED',
            'reason' => 'Suspicious activity review',
        ])->assertOk()->assertJsonPath('data.customer.status', 'SUSPENDED');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'updated.modify@example.com',
            'password' => 'CustomerPass#2026',
        ])->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');

        // Admin reactivates customer -> login works again
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/status', [
            'status' => 'ACTIVE',
            'reason' => 'Review cleared',
        ])->assertOk()->assertJsonPath('data.customer.status', 'ACTIVE');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'updated.modify@example.com',
            'password' => 'CustomerPass#2026',
        ])->assertOk();
    }

    public function test_customer_administration_separates_identity_mutation_from_financial_funding(): void
    {
        $admin = $this->createUserWithRole('rbac.customer.admin@example.test', 'super_admin');
        $finance = $this->createUserWithRole('rbac.customer.finance@example.test', 'finance_admin');
        $support = $this->createUserWithRole('rbac.customer.support@example.test', 'support_agent');
        $network = $this->createUserWithRole('rbac.customer.network@example.test', 'network_ops');
        $customer = $this->createUserWithRole('rbac.customer.target@example.test', 'customer_account');

        Sanctum::actingAs($customer);
        $modificationId = $this->postJson('/api/v1/customer/modification-requests', [
            'requested_name' => 'Reviewed Name',
            'reason' => 'Name correction',
        ])->assertCreated()->json('data.modification_request.id');

        $statusPath = '/api/v1/admin/customers/'.$customer->id.'/status';
        $reviewPath = '/api/v1/admin/customer-modification-requests/'.$modificationId.'/review';
        $status = ['status' => 'SUSPENDED', 'reason' => 'Reviewed suspension'];
        $review = ['decision' => 'APPROVED', 'review_notes' => 'Ownership reviewed'];

        Sanctum::actingAs($finance);
        $this->getJson('/api/v1/admin/customers')->assertOk()->assertJsonPath('data.capabilities', [
            'change_status' => false,
            'close_account' => false,
            'review_modifications' => false,
            'fund_wallets' => true,
            'view_identity' => false,
            'view_financial' => true,
            'view_audit' => false,
        ]);
        $this->getJson('/api/v1/admin/customers?search='.urlencode((string) $customer->email))->assertOk()
            ->assertJsonCount(0, 'data.customers');
        $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()
            ->assertJsonPath('data.customer.email', null)
            ->assertJsonPath('data.customer.phone', null)
            ->assertJsonCount(0, 'data.modification_requests')
            ->assertJsonCount(0, 'data.audit_events')
            ->assertJsonPath('data.wallet.balance', '0.0000');
        $this->getJson('/api/v1/admin/customer-modification-requests')->assertForbidden();
        $this->getJson('/api/v1/admin/wallet-recharge-requests')->assertOk();
        $this->patchJson($statusPath, $status)->assertForbidden();
        $this->postJson($reviewPath, $review)->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $customer->id, 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('customer_account_modification_requests', ['id' => $modificationId, 'status' => 'PENDING']);

        Sanctum::actingAs($support);
        $this->getJson('/api/v1/admin/customers')->assertOk()->assertJsonPath('data.capabilities', [
            'change_status' => true,
            'close_account' => false,
            'review_modifications' => true,
            'fund_wallets' => false,
            'view_identity' => true,
            'view_financial' => false,
            'view_audit' => false,
        ]);
        $this->getJson('/api/v1/admin/customers?search='.urlencode((string) $customer->email))->assertOk()
            ->assertJsonCount(1, 'data.customers')
            ->assertJsonPath('data.customers.0.email', $customer->email)
            ->assertJsonPath('data.customers.0.wallet_balance', null)
            ->assertJsonPath('data.customers.0.purchases_count', null);
        $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()
            ->assertJsonPath('data.customer.email', $customer->email)
            ->assertJsonPath('data.wallet', null)
            ->assertJsonCount(0, 'data.wallet_transactions')
            ->assertJsonCount(1, 'data.modification_requests');
        $this->getJson('/api/v1/admin/customer-modification-requests')->assertOk();
        $this->getJson('/api/v1/admin/wallet-recharge-requests')->assertForbidden();
        $this->getJson('/api/v1/admin/wallet-funding-duplicate-flags')->assertForbidden();
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '100.0000', 'reference' => 'RBAC-TEST', 'idempotency_key' => 'rbac-test-fund',
        ])->assertForbidden();
        $this->postJson($reviewPath, $review)->assertOk()->assertJsonPath('data.modification_request.status', 'APPROVED');
        $this->patchJson($statusPath, $status)->assertOk()->assertJsonPath('data.customer.status', 'SUSPENDED');

        Sanctum::actingAs($network);
        $this->getJson('/api/v1/admin/customers')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/customers')->assertOk()->assertJsonPath('data.capabilities', [
            'change_status' => true,
            'close_account' => true,
            'review_modifications' => true,
            'fund_wallets' => true,
            'view_identity' => true,
            'view_financial' => true,
            'view_audit' => true,
        ]);
        $detail = $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk()
            ->assertJsonPath('data.customer.email', $customer->email)
            ->assertJsonPath('data.wallet.balance', '0.0000');
        $this->assertNotEmpty($detail->json('data.audit_events'));
        $detail->assertJsonMissingPath('data.audit_events.0.metadata_redacted_json');
        $this->patchJson($statusPath, ['status' => 'ACTIVE', 'reason' => 'Review cleared'])->assertOk();
    }

    public function test_account_closure_requires_settled_obligations_and_permanently_revokes_access(): void
    {
        $admin = $this->createUserWithRole('closure.admin@example.test', 'super_admin');
        $support = $this->createUserWithRole('closure.support@example.test', 'support_agent');
        $customer = $this->createUserWithRole('closure.customer@example.test', 'customer_account');
        $funded = $this->createUserWithRole('closure.funded@example.test', 'customer_account');
        $path = '/api/v1/admin/customers/'.$customer->id.'/status';
        $closure = ['status' => 'CLOSED', 'reason' => 'Customer requested permanent closure'];
        $customer->createToken('old-session');

        Sanctum::actingAs($customer);
        $modificationId = $this->postJson('/api/v1/customer/modification-requests', [
            'requested_name' => 'Updated name',
            'reason' => 'Name correction',
        ])->assertCreated()->json('data.modification_request.id');

        Sanctum::actingAs($support);
        $this->patchJson($path, $closure)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->patchJson($path, $closure)->assertUnprocessable();
        $this->postJson('/api/v1/admin/customer-modification-requests/'.$modificationId.'/review', [
            'decision' => 'APPROVED',
            'review_notes' => 'Ownership reviewed',
        ])->assertOk();

        $funding = ['amount' => '100.0000', 'reference' => 'CLOSURE-FUND', 'idempotency_key' => 'closure-fund'];
        $this->postJson('/api/v1/admin/customers/'.$funded->id.'/wallet/fund', $funding)->assertCreated();
        $this->patchJson('/api/v1/admin/customers/'.$funded->id.'/status', $closure)->assertUnprocessable();
        $this->assertSame('ACTIVE', $funded->fresh()->status);
        $this->assertSame('100.0000', bcadd((string) DB::table('customer_wallets')->where('user_id', $funded->id)->value('balance'), '0', 4));

        $customer->createToken('closure-session');
        $this->patchJson($path, $closure)->assertOk()->assertJsonPath('data.customer.status', 'CLOSED');
        $this->assertSame(0, $customer->tokens()->count());
        $this->assertDatabaseHas('customer_wallets', ['user_id' => $customer->id, 'status' => 'FROZEN']);
        $this->assertDatabaseHas('customer_account_modification_requests', ['id' => $modificationId, 'status' => 'APPROVED']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.account_closed', 'target_id' => (string) $customer->id]);
        $this->patchJson($path, ['status' => 'ACTIVE', 'reason' => 'Attempt to reopen'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '100.0000', 'reference' => 'CLOSED-FUND', 'idempotency_key' => 'closed-fund',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email,
            'password' => 'StrongPass#2026',
        ])->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');
    }

    public function test_security_suspension_revokes_sessions_and_requires_reviewed_reactivation(): void
    {
        $admin = $this->createUserWithRole('status.admin@example.test', 'super_admin');
        $customer = $this->createUserWithRole('status.customer@example.test', 'customer_account');
        $customer->forceFill(['remember_token' => 'old-remember-token', 'email_verified_at' => now('UTC')])->save();
        $customer->createToken('existing-customer-session');
        DB::table('sessions')->insert([
            'id' => 'status-customer-session',
            'user_id' => $customer->id,
            'payload' => '',
            'last_activity' => time(),
        ]);
        $reviewAt = Carbon::now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z');

        Sanctum::actingAs($admin);
        $path = '/api/v1/admin/customers/'.$customer->id.'/status';
        $this->patchJson($path, [
            'status' => 'SECURITY_SUSPENDED',
            'reason' => 'Investigate suspicious sign-in',
            'review_at_utc' => Carbon::now('UTC')->subDay()->format('Y-m-d\TH:i:s\Z'),
        ])->assertUnprocessable();
        $this->assertSame('ACTIVE', $customer->fresh()->status);

        $this->patchJson($path, [
            'status' => 'SECURITY_SUSPENDED',
            'reason' => 'Investigate suspicious sign-in',
            'review_at_utc' => $reviewAt,
        ])->assertOk()
            ->assertJsonPath('data.customer.status', 'SECURITY_SUSPENDED')
            ->assertJsonPath('data.customer.review_at_utc', $reviewAt);
        $this->assertSame(0, $customer->tokens()->count());
        $this->assertNull($customer->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'status-customer-session']);
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'event_type' => 'CUSTOMER_ACCOUNT_STATUS_CHANGED']);
        $emailId = (int) DB::table('notifications')->where('user_id', $customer->id)->where('event_type', CustomerStatusEmailService::EVENT)->value('id');
        $this->assertDatabaseHas('notifications', ['id' => $emailId, 'delivery_status' => 'PENDING', 'attempt_count' => 0]);
        config(['mail.default' => 'log']);
        $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
        $this->assertDatabaseHas('notifications', ['id' => $emailId, 'delivery_status' => 'PENDING', 'attempt_count' => 0]);
        $this->postJson("/api/v1/admin/notifications/{$emailId}/retry")->assertNotFound();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'smtps', 'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.from.address' => 'noreply@example.test']);
        // Use the actual Laravel mail rendering/transport pipeline, without an external SMTP server.
        $transport = new ArrayTransport;
        Mail::mailer('smtp')->setSymfonyTransport($transport);
        $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
        $this->assertCount(1, $transport->messages());
        $this->assertSame($customer->email, $transport->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress());
        $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
        $this->assertCount(1, $transport->messages());
        $this->assertDatabaseHas('notifications', ['id' => $emailId, 'delivery_status' => 'SENT', 'attempt_count' => 1]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.account_suspended', 'target_id' => (string) $customer->id]);

        $this->patchJson('/api/v1/admin/users/'.$customer->id, ['status' => 'ACTIVE'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CUSTOMER_STATUS_WORKFLOW_REQUIRED');
        $this->patchJson('/api/v1/admin/users/'.$customer->id, ['role_slug' => 'support_agent'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CUSTOMER_STATUS_WORKFLOW_REQUIRED');
        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email,
            'password' => 'StrongPass#2026',
        ])->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');

        $throttle = app(LoginThrottleService::class);
        $identifier = strtolower((string) $customer->email);
        foreach (['192.0.2.20', '192.0.2.21'] as $ip) {
            for ($i = 0; $i < 5; $i++) {
                $throttle->recordFailure($identifier, $ip);
            }
            $this->assertGreaterThan(0, $throttle->retryAfterSeconds($identifier, $ip));
        }
        $this->patchJson($path, ['status' => 'ACTIVE', 'reason' => 'Security review cleared'])
            ->assertUnprocessable();
        $this->patchJson($path, ['status' => 'SUSPENDED', 'reason' => 'Administrative downgrade'])
            ->assertUnprocessable();
        $this->assertSame('SECURITY_SUSPENDED', $customer->fresh()->status);

        $this->patchJson($path, [
            'status' => 'ACTIVE',
            'reason' => 'Security review cleared',
            'ownership_evidence_reference' => 'SUPPORT-REVIEW-EXAMPLE-123',
            'ownership_review_confirmed' => true,
        ])->assertOk()->assertJsonPath('data.customer.status', 'ACTIVE')->assertJsonPath('data.customer.review_at_utc', null);
        foreach (['192.0.2.20', '192.0.2.21'] as $ip) {
            $this->assertSame(0, $throttle->retryAfterSeconds($identifier, $ip));
        }
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'customer.account_reactivated',
            'target_id' => (string) $customer->id,
        ]);
        $customer->fresh()->forceFill(['email' => 'status.changed@example.test', 'email_verified_at' => null])->save();
        $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
        $this->assertCount(1, $transport->messages());
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'event_type' => CustomerStatusEmailService::EVENT, 'delivery_status' => 'FAILED', 'last_error' => 'VERIFIED_RECIPIENT_CHANGED']);
        $this->assertNull($customer->fresh()->customer_status_review_at_utc);
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_failed_card_allocation_rolls_back_atomically_without_deducting_wallet_balance(): void
    {
        $admin = $this->createUserWithRole('admin.rollback@example.com', 'super_admin');
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-ROLLBACK-1GB', 'CODE_ONLY', 1000000000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $rollbackBatch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $rollbackBatch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Rollback Customer',
            'email' => 'rollback.cust@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '1500.00',
            'reference' => 'DEP-ROLLBACK-1',
            'idempotency_key' => 'fund-rollback-1',
        ])->assertCreated();

        // Force a real mid-transaction DB failure AFTER voucher generation, customer linking,
        // ledger posting, and wallet balance update by planting a conflicting wallet tx key on another wallet.
        $otherReg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Collision Holder',
            'email' => 'collision.holder@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $otherId = (int) $otherReg->json('data.user.id');
        $otherWalletId = (int) DB::table('customer_wallets')->where('user_id', $otherId)->value('id');
        $existingJournalId = (int) DB::table('journal_entries')->orderByDesc('id')->value('id');
        DB::table('customer_wallet_transactions')->insert([
            'wallet_id' => $otherWalletId,
            'user_id' => $otherId,
            'idempotency_key' => 'card-purchase:'.$customer->id.':purchase-fail-alloc-1',
            'transaction_type' => 'ADMIN_FUNDING',
            'direction' => 'CREDIT',
            'amount' => '1.0000',
            'balance_before' => '0.0000',
            'balance_after' => '1.0000',
            'currency_code' => 'YER',
            'reference_type' => 'test_collision',
            'reference_id' => 'collision-1',
            'journal_entry_id' => $existingJournalId,
            'actor_user_id' => $admin->id,
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $vouchersBefore = DB::table('vouchers')->count();
        $purchaseJournalsBefore = DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'purchase-fail-alloc-1',
        ])->assertStatus(500);

        // Entire InnoDB transaction MUST roll back: wallet untouched, zero leaked voucher/link/journal/purchase/debit
        $this->assertSame('1500.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame($vouchersBefore, DB::table('vouchers')->count());
        $this->assertSame(0, DB::table('voucher_customer_links')->where('customer_user_id', $customer->id)->count());
        $this->assertSame($purchaseJournalsBefore, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
        $this->assertSame(0, DB::table('customer_card_purchases')->where('user_id', $customer->id)->count());
        $this->assertSame(
            0,
            DB::table('customer_wallet_transactions')
                ->where('user_id', $customer->id)
                ->where('direction', 'DEBIT')
                ->count()
        );
    }

    public function test_duplicate_radius_accounting_events_never_double_recognize_revenue_and_commission_history_is_immutable(): void
    {
        $admin = $this->createUserWithRole('admin.acct@example.com', 'super_admin');
        $partner = SyntheticRoamingFixtures::createPartner('PARTNER-DUP-ACCT');
        $net1 = SyntheticRoamingFixtures::createNetwork($partner, 'NET-DUP-1');
        $net2 = SyntheticRoamingFixtures::createNetwork($partner, 'NET-DUP-2');
        SyntheticRoamingFixtures::createRouter($partner, $net1, 'nas-dup-1', '10.200.66.10', 'V7');
        SyntheticRoamingFixtures::createRouter($partner, $net2, 'nas-dup-2', '10.200.66.20', 'V6');
        $partnerUser = $this->createUserWithRole('owner.dup@example.com', 'partner_owner', $partner);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-DUP-5GB', 'CODE_ONLY', 5000000000, 14400, 86400 * 7, '2500.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $dupBatch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $dupBatch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($partner, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);

        // Publish explicit 15% platform commission rule
        DB::table('commission_rule_versions')->insert([
            'scope_type' => 'PLATFORM_FEE',
            'partner_id' => $partner,
            'package_id' => null,
            'rate_percent' => '15.0000',
            'fixed_amount' => '0.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => '2026-01-01 00:00:00',
            'effective_to_utc' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Register customer, fund wallet, purchase card
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'MultiNet Customer',
            'email' => 'multinet.cust@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '3000.00',
            'reference' => 'DEP-MULTI-1',
            'idempotency_key' => 'fund-multi-1',
        ])->assertCreated();

        Sanctum::actingAs($customer);
        $buy = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'buy-multi-1',
        ])->assertCreated();
        $voucherCode = (string) $buy->json('data.purchase.card.username');

        // Verify admin customer directory & detail contracts include counts, currency_code, status, and audit_events
        Sanctum::actingAs($admin);
        $dirRes = $this->getJson('/api/v1/admin/customers?search=multinet.cust@example.com')->assertOk();
        $dirRes
            ->assertJsonPath('data.customers.0.currency_code', 'YER')
            ->assertJsonPath('data.customers.0.purchases_count', 1)
            ->assertJsonPath('data.customers.0.pending_recharge_requests_count', 0);

        $detailRes = $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertOk();
        $detailRes->assertJsonPath('data.customer.status', 'ACTIVE');
        $this->assertNotEmpty($detailRes->json('data.wallet_transactions'));
        $this->assertNotEmpty($detailRes->json('data.transactions'));
        $auditActions = array_column($detailRes->json('data.audit_events') ?? [], 'action');
        $this->assertContains('customer.wallet_funded_by_admin', $auditActions);

        // Session 1 on Network 1 (RouterOS v7): 1,000,000,000 bytes + duplicate Stop replay
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);

        $this->assertSame('ACCEPT', $roaming->authorize('nas-dup-1', $voucherCode, '', 'sess-dup-1', null, '10.200.66.10')['decision']);
        $acct->ingest('nas-dup-1', 'sess-dup-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.66.10');
        $acct->ingest('nas-dup-1', 'sess-dup-1', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.66.10');
        // Exact duplicate Stop replay MUST NOT double-count consumption or revenue
        $acct->ingest('nas-dup-1', 'sess-dup-1', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.66.10');
        $billing->processPendingOutbox();

        $net1Ents = DB::table('partner_entitlements')->where('network_id', $net1)->get();
        $this->assertCount(1, $net1Ents);
        $net1Gross = bcadd((string) $net1Ents[0]->gross_amount, '0', 4);
        $net1Comm = bcadd((string) $net1Ents[0]->platform_commission_amount, '0', 4);
        $net1Net = bcadd((string) $net1Ents[0]->net_partner_amount, '0', 4);
        $this->assertSame('100.0000', $net1Gross);
        $this->assertSame('15.0000', $net1Comm);
        $this->assertSame('85.0000', $net1Net);

        // Session 2 on Network 2 (RouterOS v6, same owner): 1,000,000,000 bytes
        $this->assertSame('ACCEPT', $roaming->authorize('nas-dup-2', $voucherCode, '', 'sess-dup-2', null, '10.200.66.20')['decision']);
        $acct->ingest('nas-dup-2', 'sess-dup-2', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.66.20');
        $acct->ingest('nas-dup-2', 'sess-dup-2', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.66.20');
        $billing->processPendingOutbox();

        // Now change commission rule to 25% for future dates -> historical entitlements MUST remain 15%
        DB::table('commission_rule_versions')
            ->where('partner_id', $partner)
            ->update(['effective_to_utc' => now('UTC')->addDay()->format('Y-m-d H:i:s')]);
        DB::table('commission_rule_versions')->insert([
            'scope_type' => 'PLATFORM_FEE',
            'partner_id' => $partner,
            'package_id' => null,
            'rate_percent' => '25.0000',
            'fixed_amount' => '0.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => now('UTC')->addDay()->format('Y-m-d H:i:s'),
            'effective_to_utc' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Settle ONLY Network 1 (85.0000 YER), leaving Network 2 completely unpaid (85.0000 YER)
        $periodId = (int) $net1Ents[0]->accounting_period_id;
        $lifecycle = app(MonthlySettlementService::class);
        $statementId = $lifecycle->generateOrRefreshStatement($partner, $periodId, 'YER');
        $lifecycle->transitionLifecycle($statementId, 'UNDER_REVIEW', $admin->id);
        $lifecycle->transitionLifecycle($statementId, 'RECONCILED', $admin->id);
        $lifecycle->recordPayment(
            statementId: $statementId,
            amount: '85.0000',
            paymentSource: 'BANK_TRANSFER',
            paymentReference: 'PAY-NET1-ONLY',
            idempotencyKey: 'settle-net1-only',
            actorUserId: $admin->id,
            networkAllocations: [['network_id' => $net1, 'amount' => '85.0000']],
        );

        Sanctum::actingAs($partnerUser);
        $dash = $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $dash
            ->assertJsonPath('data.summary.recognized_consumption_value', '200.0000')
            ->assertJsonPath('data.summary.platform_commission_amount', '30.0000')
            ->assertJsonPath('data.summary.net_earned_amount', '170.0000')
            ->assertJsonPath('data.summary.settled_amount', '85.0000')
            ->assertJsonPath('data.summary.outstanding_amount', '85.0000')
            ->assertJsonPath('data.periods.0.statement_status', 'RECONCILED')
            ->assertJsonPath('data.periods.0.payment_status', 'PARTIAL');

        $this->assertNotNull($dash->json('data.settlement_history.0.payment_id'));

        $networksById = collect($dash->json('data.networks'))->keyBy('network_id');
        $this->assertSame('85.0000', $networksById[$net1]['settled_amount']);
        $this->assertSame('0.0000', $networksById[$net1]['outstanding_amount']);
        $this->assertSame('0.0000', $networksById[$net2]['settled_amount']);
        $this->assertSame('85.0000', $networksById[$net2]['outstanding_amount']);
    }

    #[Group('serial')]
    public function test_customer_wallet_migration_can_rollback_and_reapply_cleanly(): void
    {
        $exitRollback = Artisan::call('migrate:rollback', ['--step' => 1]);
        $this->assertSame(0, $exitRollback);

        $exitMigrate = Artisan::call('migrate');
        $this->assertSame(0, $exitMigrate);
    }

    public function test_customer_password_change_and_recovery_revoke_sessions_without_enumeration(): void
    {
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Security Customer',
            'email' => 'security.cust@example.com',
            'password' => 'InitialPass#2026',
            'password_confirmation' => 'InitialPass#2026',
        ])->assertCreated();

        $token1 = (string) $reg->json('data.token');
        $login2 = $this->postJson('/api/v1/auth/login', [
            'email' => 'security.cust@example.com',
            'password' => 'InitialPass#2026',
        ])->assertOk();
        $token2 = (string) $login2->json('data.token');

        // Change password using token2 -> must succeed and revoke token1
        $this->withHeader('Authorization', 'Bearer '.$token2)
            ->postJson('/api/v1/auth/password', [
                'current_password' => 'InitialPass#2026',
                'new_password' => 'RotatedStrongPass#2026!',
            ])
            ->assertOk()
            ->assertJsonPath('data.password_changed', true)
            ->assertJsonPath('data.other_sessions_revoked', true);

        $customerId = (int) $reg->json('data.user.id');
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $customerId)->count());

        Mail::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        User::query()->findOrFail($customerId)->forceFill(['email_verified_at' => now('UTC')])->save();

        // Anti-enumeration recovery request: identical 202 for existing and nonexistent emails
        $this->postJson('/api/v1/auth/recovery/request', [
            'email' => 'security.cust@example.com',
        ])->assertStatus(202)->assertJsonPath('data.accepted', true);

        $this->postJson('/api/v1/auth/recovery/request', [
            'email' => 'does.not.exist@example.com',
        ])->assertStatus(202)->assertJsonPath('data.accepted', true);

        $knownToken = '';
        Mail::assertSent(RecoverAccountPassword::class, function (RecoverAccountPassword $mail) use (&$knownToken): bool {
            $knownToken = $mail->recoveryToken;

            return $mail->hasTo('security.cust@example.com');
        });

        $this->postJson('/api/v1/auth/recovery/reset', [
            'email' => 'security.cust@example.com',
            'token' => $knownToken,
            'new_password' => 'RecoveredStrongPass#2026!',
        ])->assertOk()
            ->assertJsonPath('data.password_reset', true)
            ->assertJsonPath('data.sessions_revoked', true);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $customerId)->count());
        $this->postJson('/api/v1/auth/login', [
            'email' => 'security.cust@example.com',
            'password' => 'RecoveredStrongPass#2026!',
        ])->assertOk();
    }

    public function test_partial_recharge_approval_frozen_wallet_block_and_suspended_token_revocation(): void
    {
        $admin = $this->createUserWithRole('admin.partial@example.com', 'super_admin');
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-FROZEN-1GB', 'CODE_ONLY', 1000000000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $frozenBatch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $frozenBatch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Partial & Freeze Customer',
            'email' => 'partial.freeze@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        // Customer submits recharge request for 2000 YER
        Sanctum::actingAs($customer);
        $reqRes = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2000.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'BANK-PARTIAL-77',
        ])->assertCreated();
        $requestId = (int) $reqRes->json('data.recharge_request.id');
        $this->attachValidReceiptEvidence($requestId);

        // Admin approves partial verified amount (1500.00 YER) with custom review note
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/wallet-recharge-requests/'.$requestId.'/approve', [
            'approved_amount' => '1500.00',
            'review_notes' => 'Bank statement confirmed 1500 YER transfer only',
            'idempotency_key' => 'approve-partial-77',
            'receipt_verified' => true,
        ])->assertOk()
            ->assertJsonPath('data.recharge_request.status', 'APPROVED')
            ->assertJsonPath('data.recharge_request.approved_amount', '1500.0000')
            ->assertJsonPath('data.wallet.balance', '1500.0000');

        // Freeze wallet -> card purchase MUST fail without deducting balance or generating a voucher
        DB::table('customer_wallets')->where('user_id', $customer->id)->update(['status' => 'FROZEN']);
        $vouchersBefore = DB::table('vouchers')->count();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'buy-while-frozen-1',
        ])->assertStatus(422);

        $this->assertSame('1500.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame($vouchersBefore, DB::table('vouchers')->count());

        // Suspending customer revokes all issued Sanctum tokens immediately
        $this->assertGreaterThan(0, DB::table('personal_access_tokens')->where('tokenable_id', $customer->id)->count());
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/admin/customers/'.$customer->id.'/status', [
            'status' => 'SUSPENDED',
            'reason' => 'Compliance hold',
        ])->assertOk();

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $customer->id)->count());
    }

    public function test_compound_commission_and_partner_financial_dashboard_isolation(): void
    {
        $admin = $this->createUserWithRole('admin.compound@example.com', 'super_admin');
        $partnerA = SyntheticRoamingFixtures::createPartner('PARTNER-COMP-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('PARTNER-COMP-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-COMP-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-COMP-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-comp-a', '10.200.88.10', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-comp-b', '10.200.88.20', 'V7');

        $ownerA = $this->createUserWithRole('owner.comp.a@example.com', 'partner_owner', $partnerA);
        $ownerB = $this->createUserWithRole('owner.comp.b@example.com', 'partner_owner', $partnerB);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-COMP-5GB', 'CODE_ONLY', 5000000000, 14400, 86400 * 7, '2000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $compBatch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $compBatch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($partnerA, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);
        $tariffs->publishTariffVersion($partnerB, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);

        // Compound commission for Partner A: 10% + 5.0000 YER fixed = 15.0000 YER on 100.0000 YER consumption
        DB::table('commission_rule_versions')->insert([
            'scope_type' => 'PLATFORM_FEE',
            'partner_id' => $partnerA,
            'package_id' => null,
            'rate_percent' => '10.0000',
            'fixed_amount' => '5.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => '2026-01-01 00:00:00',
            'effective_to_utc' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Compound Customer',
            'email' => 'compound.cust@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();
        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => '2000.00',
            'reference' => 'DEP-COMP-1',
            'idempotency_key' => 'fund-comp-1',
        ])->assertCreated();

        Sanctum::actingAs($customer);
        $buy = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'buy-comp-1',
        ])->assertCreated();
        $voucherCode = (string) $buy->json('data.purchase.card.username');

        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);

        $this->assertSame('ACCEPT', $roaming->authorize('nas-comp-a', $voucherCode, '', 'sess-comp-a1', null, '10.200.88.10')['decision']);
        $acct->ingest('nas-comp-a', 'sess-comp-a1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.88.10');
        $acct->ingest('nas-comp-a', 'sess-comp-a1', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.88.10');
        $billing->processPendingOutbox();

        // Partner A sees 100 gross, 15 compound commission (10% + 5 fixed), 85 net
        Sanctum::actingAs($ownerA);
        $this->getJson('/api/v1/partner/financial-dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.recognized_consumption_value', '100.0000')
            ->assertJsonPath('data.summary.platform_commission_amount', '15.0000')
            ->assertJsonPath('data.summary.net_earned_amount', '85.0000');

        // Partner B MUST see 0.0000 (strict tenant isolation — zero Partner A leakage)
        Sanctum::actingAs($ownerB);
        $this->getJson('/api/v1/partner/financial-dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.recognized_consumption_value', '0.0000')
            ->assertJsonPath('data.summary.net_earned_amount', '0.0000');

        // Customer MUST be denied access to partner financial dashboard
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/partner/financial-dashboard')->assertForbidden();
    }
}
