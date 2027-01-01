<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

final class WalletFundingDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        Storage::fake('recharge_evidence');
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function makeValidPng(string $filename = 'receipt.png', int $variant = 1): UploadedFile
    {
        $basePng = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );
        // Insert a valid PNG tEXt chunk before IEND so each variant has a distinct SHA-256 checksum
        $iend = substr($basePng, -12);
        $body = substr($basePng, 0, -12);
        $textData = "Receipt\0variant-{$variant}";
        $chunk = pack('N', strlen($textData)).'tEXt'.$textData.pack('N', crc32('tEXt'.$textData));
        $bytes = $body.$chunk.$iend;

        return UploadedFile::fake()->createWithContent($filename, $bytes);
    }

    private function createUserWithRole(string $roleSlug, string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    public function test_same_payment_reference_submitted_twice_and_normalization_variants_are_blocked(): void
    {
        $customer = $this->createUserWithRole('customer_account', 'dup1@example.com', 'Dup Customer 1');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'fin1@example.com', 'Finance Admin 1');

        Sanctum::actingAs($customer);

        // First submission succeeds
        $first = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'TXN-009876',
            'provider_name' => 'Al Kuraimi Bank',
            'provider_account_masked' => '****4421',
            'payment_date' => '2026-12-24',
            'attachment' => $this->makeValidPng('k1.png', 1),
        ])->assertStatus(201);

        $req1Id = (int) $first->json('data.recharge_request.id');
        $this->assertSame('KURAIMI', $first->json('data.recharge_request.normalized_provider_namespace'));
        $this->assertSame('TXN009876', $first->json('data.recharge_request.normalized_payment_reference'));

        // Same customer submits equivalent normalized reference (lowercase, spaces, Arabic-Indic digits, alias provider) while PENDING -> 409
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => '#txn ٠٠٩٨٧٦',
            'provider_name' => 'Kuraimi Islamic Bank',
            'provider_account_masked' => '****4421',
            'attachment' => $this->makeValidPng('k2.png', 2),
        ])->assertStatus(409);

        // Approve first request (must acknowledge the open duplicate flag recorded from the duplicate attempt)
        Sanctum::actingAs($financeAdmin);
        $approve = $this->postJson("/api/v1/admin/wallet-recharge-requests/{$req1Id}/approve", [
            'idempotency_key' => 'approve-dup1-req1',
            'receipt_verified' => true,
            'acknowledge_suspicious_flags' => true,
        ])->assertStatus(200);

        $this->assertSame('1500.0000', $approve->json('data.wallet.balance'));
        $this->assertNotNull($approve->json('data.funding_registry_id'));

        // After approval, submitting the same reference again is IMMEDIATELY blocked (409)
        Sanctum::actingAs($customer);
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'TXN-009876',
            'provider_name' => 'Al Kuraimi Bank',
            'provider_account_masked' => '****4421',
            'attachment' => $this->makeValidPng('k3.png', 3),
        ])->assertStatus(409);

        // Wallet balance must remain 1500.0000 (no double credit)
        $this->assertSame('1500.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    public function test_same_external_payment_submitted_by_different_customers_cannot_credit_both_wallets(): void
    {
        $customerA = $this->createUserWithRole('customer_account', 'custA@example.com', 'Customer A');
        $customerB = $this->createUserWithRole('customer_account', 'custB@example.com', 'Customer B');
        $customerC = $this->createUserWithRole('customer_account', 'custC@example.com', 'Customer C');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'fin-cross@example.com', 'Finance Admin');

        // Both Customer A and Customer B submit the same external remittance reference before admin reviews either
        Sanctum::actingAs($customerA);
        $reqA = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.0000',
            'payment_method' => 'REMITTANCE',
            'payment_reference' => 'REM-884422',
            'provider_name' => 'Al Amqi',
            'attachment' => $this->makeValidPng('remA.png', 10),
        ])->assertStatus(201);
        $reqAId = (int) $reqA->json('data.recharge_request.id');

        Sanctum::actingAs($customerB);
        $reqB = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.0000',
            'payment_method' => 'REMITTANCE',
            'payment_reference' => 'REM 884422',
            'provider_name' => 'AlAmqi',
            'attachment' => $this->makeValidPng('remB.png', 11),
        ])->assertStatus(201);
        $reqBId = (int) $reqB->json('data.recharge_request.id');

        // Cross-customer pending collision must automatically flag BOTH requests for admin review
        $this->assertTrue((bool) DB::table('customer_wallet_recharge_requests')->where('id', $reqAId)->value('has_suspicious_evidence'));
        $this->assertTrue((bool) DB::table('customer_wallet_recharge_requests')->where('id', $reqBId)->value('has_suspicious_evidence'));
        $this->assertGreaterThanOrEqual(2, DB::table('wallet_funding_duplicate_flags')->where('flag_type', 'CROSS_CUSTOMER_EVIDENCE_REUSE')->count());

        // The customer may see their own request, never the competing customer's
        // identifiers, funding registry, or administrative fraud-review record.
        $this->getJson("/api/v1/customer/wallet/recharge-requests/{$reqAId}")->assertNotFound();
        $privateFields = [
            'duplicate_flags', 'duplicate_flag_count', 'has_suspicious_evidence',
            'funding_registry', 'funding_registry_id', 'funding_identity_hash',
            'approval_idempotency_key', 'approval_payload_hash', 'reviewed_by_user_id',
            'under_review_by_user_id', 'journal_entry_id', 'wallet_transaction_id',
            'financial_transaction_reference',
        ];
        $customerDetail = $this->getJson("/api/v1/customer/wallet/recharge-requests/{$reqBId}")
            ->assertOk()
            ->assertJsonPath('data.recharge_request.id', $reqBId)
            ->assertJsonPath('data.recharge_request.state_history.0.to_status', 'PENDING');
        $customerList = $this->getJson('/api/v1/customer/wallet/recharge-requests')
            ->assertOk()
            ->assertJsonCount(1, 'data.recharge_requests')
            ->assertJsonPath('data.recharge_requests.0.id', $reqBId);
        foreach ($privateFields as $field) {
            $reqB->assertJsonMissingPath('data.recharge_request.'.$field);
            $customerDetail->assertJsonMissingPath('data.recharge_request.'.$field);
            $customerList->assertJsonMissingPath('data.recharge_requests.0.'.$field);
        }
        foreach (['actor_user_id', 'actor_role', 'reason'] as $field) {
            $customerDetail->assertJsonMissingPath('data.recharge_request.state_history.0.'.$field);
        }
        $customerDetail->assertJsonMissingPath('data.recharge_request.evidences.0.malware_scan_engine');

        Sanctum::actingAs($financeAdmin);
        $adminDetail = $this->getJson("/api/v1/admin/wallet-recharge-requests/{$reqBId}")->assertOk();
        $this->assertNotEmpty($adminDetail->json('data.recharge_request.duplicate_flags'));
        $adminDetail->assertJsonPath('data.recharge_request.state_history.0.actor_user_id', $customerB->id);

        // Admin cannot rubber-stamp Request A without acknowledging or resolving the open suspicious flag
        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqAId}/approve", [
            'idempotency_key' => 'approve-reqA-no-ack',
            'receipt_verified' => true,
        ])->assertStatus(409);

        // Admin verifies Customer A is the legitimate payer and approves Request A with explicit acknowledgment
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqAId}/approve", [
            'idempotency_key' => 'approve-reqA-verified',
            'receipt_verified' => true,
            'acknowledge_suspicious_flags' => true,
        ])->assertStatus(200);

        Sanctum::actingAs($customerA);
        $approvedDetail = $this->getJson("/api/v1/customer/wallet/recharge-requests/{$reqAId}")
            ->assertOk()
            ->assertJsonPath('data.recharge_request.status', 'APPROVED')
            ->assertJsonPath('data.recharge_request.approved_amount', '2500.0000');
        foreach ($privateFields as $field) {
            $approvedDetail->assertJsonMissingPath('data.recharge_request.'.$field);
        }
        $transactions = $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertOk()
            ->assertJsonPath('data.transactions.0.amount', '2500.0000');
        $dashboard = $this->getJson('/api/v1/customer/dashboard')
            ->assertOk()
            ->assertJsonPath('data.recent_transactions.0.amount', '2500.0000');
        foreach (['actor_user_id', 'journal_entry_id', 'idempotency_key', 'notes'] as $field) {
            $transactions->assertJsonMissingPath('data.transactions.0.'.$field);
            $dashboard->assertJsonMissingPath('data.recent_transactions.0.'.$field);
        }

        Sanctum::actingAs($financeAdmin);
        // Attempting to approve Customer B's request with the same funding event MUST fail with 409 (DB unique constraint)
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqBId}/approve", [
            'idempotency_key' => 'approve-reqB-blocked',
            'receipt_verified' => true,
            'acknowledge_suspicious_flags' => true,
        ])->assertStatus(409);

        // Customer C submitting the already-funded reference is blocked immediately at submission (409)
        Sanctum::actingAs($customerC);
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.0000',
            'payment_method' => 'REMITTANCE',
            'payment_reference' => 'REM-884422',
            'provider_name' => 'Al Amqi',
            'attachment' => $this->makeValidPng('remC.png', 12),
        ])->assertStatus(409);

        // Final balances: ONLY Customer A credited 2500.0000; Customer B remains 0.0000
        $this->assertSame('2500.0000', DB::table('customer_wallets')->where('user_id', $customerA->id)->value('balance'));
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customerB->id)->value('balance'));
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->count());
    }

    public function test_repeated_approval_of_same_request_and_cash_controlled_internal_receipt_id(): void
    {
        $customer = $this->createUserWithRole('customer_account', 'cash-cust@example.com', 'Cash Customer');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'cash-fin@example.com', 'Cash Finance');

        Sanctum::actingAs($customer);
        $req = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '500.0000',
            'payment_method' => 'CASH',
            'payment_reference' => 'DESK-001',
        ])->assertStatus(201);

        $reqId = (int) $req->json('data.recharge_request.id');
        $internalReceipt = (string) $req->json('data.recharge_request.internal_receipt_id');
        $this->assertMatchesRegularExpression('/^CASH-\d{8}-[A-F0-9]{10}$/', $internalReceipt);

        Sanctum::actingAs($financeAdmin);
        $firstApprove = $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
            'idempotency_key' => 'cash-approve-1',
            'receipt_verified' => true,
        ])->assertStatus(200);
        $this->assertFalse((bool) $firstApprove->json('data.idempotent_replay'));
        $this->assertSame($internalReceipt, $firstApprove->json('data.internal_receipt_id'));

        // Repeated approval with SAME idempotency key -> idempotent replay, no extra credit
        $replay = $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
            'idempotency_key' => 'cash-approve-1',
            'receipt_verified' => true,
        ])->assertStatus(200);
        $this->assertTrue((bool) $replay->json('data.idempotent_replay'));

        $this->assertSame($firstApprove->json('data.transaction.journal_entry_id'), $replay->json('data.transaction.journal_entry_id'));
        foreach ([
            ['financial_transaction_reference' => 'DESK-DIFFERENT'],
            ['approved_amount' => '501.0000'],
        ] as $changedPayload) {
            $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
                'idempotency_key' => 'cash-approve-1',
                'receipt_verified' => true,
                ...$changedPayload,
            ])->assertStatus(409);
        }

        // Repeated approval with DIFFERENT idempotency key -> 409 conflict
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
            'idempotency_key' => 'cash-approve-2',
            'receipt_verified' => true,
        ])->assertStatus(409);

        $this->assertSame('500.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(1, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->count());
    }

    public function test_legitimate_identical_reference_strings_from_different_provider_namespaces_succeed(): void
    {
        $customer = $this->createUserWithRole('customer_account', 'multi-ns@example.com', 'Multi Provider Customer');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'fin-ns@example.com', 'Finance Admin');

        Sanctum::actingAs($customer);

        // Kuraimi Bank transfer with ref 123456
        $req1 = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => '123456',
            'provider_name' => 'Kuraimi Bank',
            'attachment' => $this->makeValidPng('kuraimi.png', 20),
        ])->assertStatus(201);

        // CAC Bank transfer with the EXACT same ref string 123456 (legitimate different provider namespace)
        $req2 = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => '123456',
            'provider_name' => 'CAC Bank',
            'attachment' => $this->makeValidPng('cac.png', 21),
        ])->assertStatus(201);

        // Electronic Wallet (Jawali) with the EXACT same ref string 123456
        $req3 = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '750.0000',
            'payment_method' => 'ELECTRONIC_WALLET',
            'payment_reference' => '123456',
            'provider_name' => 'Jawali',
            'attachment' => $this->makeValidPng('jawali.png', 22),
        ])->assertStatus(201);

        Sanctum::actingAs($financeAdmin);
        foreach ([$req1, $req2, $req3] as $idx => $r) {
            $id = (int) $r->json('data.recharge_request.id');
            $this->postJson("/api/v1/admin/wallet-recharge-requests/{$id}/approve", [
                'idempotency_key' => "approve-ns-{$idx}",
                'receipt_verified' => true,
            ])->assertStatus(200);
        }

        $this->assertSame('3750.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(3, DB::table('wallet_funding_evidence_registry')->where('status', 'CONSUMED')->count());
        $this->assertSame(0, DB::table('wallet_funding_duplicate_flags')->count());
    }

    public function test_reused_attachment_with_modified_filename_is_flagged_for_admin_review(): void
    {
        $customerA = $this->createUserWithRole('customer_account', 'attA@example.com', 'Att Customer A');
        $customerB = $this->createUserWithRole('customer_account', 'attB@example.com', 'Att Customer B');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'att-fin@example.com', 'Att Finance');

        $origFile = $this->makeValidPng('original_receipt_01.png', 42);
        $rawBytes = (string) file_get_contents((string) $origFile->getRealPath());

        Sanctum::actingAs($customerA);
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '900.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'ATT-REF-A',
            'provider_name' => 'Kuraimi Bank',
            'attachment' => $origFile,
        ])->assertStatus(201);

        // Customer B uploads the EXACT same binary receipt under a completely different filename and reference
        Sanctum::actingAs($customerB);
        $renamedCopy = UploadedFile::fake()->createWithContent('totally_renamed_photo_99.png', $rawBytes);
        $reqB = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '900.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'ATT-REF-B',
            'provider_name' => 'Kuraimi Bank',
            'attachment' => $renamedCopy,
        ])->assertStatus(201);
        $reqBId = (int) $reqB->json('data.recharge_request.id');

        // Flag must be created and visible in admin duplicate flags endpoint
        $flag = DB::table('wallet_funding_duplicate_flags')
            ->where('recharge_request_id', $reqBId)
            ->first();
        $this->assertNotNull($flag);
        $this->assertSame('CROSS_CUSTOMER_EVIDENCE_REUSE', (string) $flag->flag_type);
        $this->assertSame('OPEN', (string) $flag->status);
        $this->assertTrue((bool) DB::table('customer_wallet_recharge_requests')->where('id', $reqBId)->value('has_suspicious_evidence'));

        // Admin lists and resolves the flag
        Sanctum::actingAs($financeAdmin);
        $this->getJson('/api/v1/admin/wallet-funding-duplicate-flags?status=OPEN')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.duplicate_flags');

        // Approval blocked until flag is resolved or explicitly acknowledged
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqBId}/approve", [
            'idempotency_key' => 'approve-renamed-blocked',
            'receipt_verified' => true,
        ])->assertStatus(409);

        // Admin resolves flag as CONFIRMED_DUPLICATE and rejects Request B
        $this->postJson("/api/v1/admin/wallet-funding-duplicate-flags/{$flag->id}/resolve", [
            'status' => 'CONFIRMED_DUPLICATE',
            'review_notes' => 'Confirmed reused screenshot of Customer A bank transfer.',
        ])->assertStatus(200);

        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqBId}/reject", [
            'rejection_reason' => 'Duplicate receipt image reused from another customer.',
        ])->assertStatus(200);

        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customerB->id)->value('balance'));
    }

    public function test_historical_duplicate_detection_produces_read_only_reconciliation_report(): void
    {
        $customer1 = $this->createUserWithRole('customer_account', 'hist1@example.com', 'Hist Customer 1');
        $customer2 = $this->createUserWithRole('customer_account', 'hist2@example.com', 'Hist Customer 2');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'hist-fin@example.com', 'Hist Finance');

        // Seed two simulated pre-Stage-04 historical approved recharge requests with identical external payment (no registry row)
        $now = Carbon::now('UTC');
        $w1Id = DB::table('customer_wallets')->insertGetId([
            'user_id' => $customer1->id,
            'currency_code' => 'YER',
            'balance' => '4000.0000',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $w2Id = DB::table('customer_wallets')->insertGetId([
            'user_id' => $customer2->id,
            'currency_code' => 'YER',
            'balance' => '4000.0000',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('customer_wallet_recharge_requests')->insert([
            [
                'user_id' => $customer1->id,
                'wallet_id' => $w1Id,
                'requested_amount' => '4000.0000',
                'approved_amount' => '4000.0000',
                'currency_code' => 'YER',
                'payment_method' => 'BANK_TRANSFER',
                'payment_reference' => 'LEGACY-DUP-555',
                'provider_name' => 'Kuraimi Bank',
                'status' => 'APPROVED',
                'reviewed_by_user_id' => $financeAdmin->id,
                'reviewed_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'user_id' => $customer2->id,
                'wallet_id' => $w2Id,
                'requested_amount' => '4000.0000',
                'approved_amount' => '4000.0000',
                'currency_code' => 'YER',
                'payment_method' => 'BANK_TRANSFER',
                'payment_reference' => 'legacy dup 555',
                'provider_name' => 'Al Kuraimi',
                'status' => 'APPROVED',
                'reviewed_by_user_id' => $financeAdmin->id,
                'reviewed_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Run API reconciliation report
        Sanctum::actingAs($financeAdmin);
        $reportRes = $this->getJson('/api/v1/admin/finance/wallet-funding-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation_report.read_only_audit', true)
            ->assertJsonPath('data.reconciliation_report.balances_modified', false)
            ->assertJsonPath('data.reconciliation_report.summary.duplicate_funding_identity_groups', 1)
            ->assertJsonPath('data.reconciliation_report.summary.unregistered_historical_approved_count', 2)
            ->assertJsonPath('data.reconciliation_report.summary.estimated_duplicate_excess_amount_yer', '4000.0000')
            ->assertJsonPath('data.reconciliation_report.summary.requires_manual_reconciliation', true);

        $this->assertSame(
            'HISTORICAL_CROSS_CUSTOMER_DUPLICATE_FUNDING',
            $reportRes->json('data.reconciliation_report.duplicate_funding_identities.0.anomaly_type')
        );

        // Run CLI reconciliation command
        $exitCode = Artisan::call('wifi-roam:reconcile-wallet-funding', ['--json' => true]);
        $this->assertSame(0, $exitCode);
        $cliReport = json_decode(Artisan::output(), true);
        $this->assertSame(1, $cliReport['summary']['duplicate_funding_identity_groups']);

        // Historical balances MUST remain completely unmodified
        $this->assertSame('4000.0000', DB::table('customer_wallets')->where('id', $w1Id)->value('balance'));
        $this->assertSame('4000.0000', DB::table('customer_wallets')->where('id', $w2Id)->value('balance'));
    }

    public function test_authorized_financial_reversal_preserves_immutable_records_and_blocks_reuse(): void
    {
        $customer = $this->createUserWithRole('customer_account', 'rev-cust@example.com', 'Rev Customer');
        $supportAgent = $this->createUserWithRole('support_agent', 'rev-sup@example.com', 'Support Agent');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'rev-fin@example.com', 'Finance Admin');

        Sanctum::actingAs($customer);
        $req = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '3000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'REV-BANK-7788',
            'provider_name' => 'CAC Bank',
            'attachment' => $this->makeValidPng('rev.png', 30),
        ])->assertStatus(201);
        $reqId = (int) $req->json('data.recharge_request.id');

        Sanctum::actingAs($financeAdmin);
        $approve = $this->postJson("/api/v1/admin/wallet-recharge-requests/{$reqId}/approve", [
            'idempotency_key' => 'approve-for-rev',
            'receipt_verified' => true,
        ])->assertStatus(200);

        $registryId = (int) $approve->json('data.funding_registry_id');
        $origTxId = (int) $approve->json('data.transaction.id');
        $origJournalId = (int) $approve->json('data.transaction.journal_entry_id');
        $this->assertSame('3000.0000', $approve->json('data.wallet.balance'));

        // Unauthorized role cannot reverse funding
        Sanctum::actingAs($supportAgent);
        $this->postJson("/api/v1/admin/wallet-funding-registry/{$registryId}/reverse", [
            'reason' => 'Unauthorized attempt to reverse funding.',
            'idempotency_key' => 'rev-unauth-1',
        ])->assertStatus(403);

        // Authorized finance admin executes compensating reversal
        Sanctum::actingAs($financeAdmin);
        $rev = $this->postJson("/api/v1/admin/wallet-funding-registry/{$registryId}/reverse", [
            'reason' => 'Bank recalled transfer due to sender recall notice #991.',
            'idempotency_key' => 'rev-auth-1',
        ])->assertStatus(200);

        $this->assertFalse((bool) $rev->json('data.idempotent_replay'));
        $this->assertSame('0.0000', $rev->json('data.wallet.balance'));
        $this->assertSame('REVERSED', $rev->json('data.funding_registry.status'));
        $this->assertSame('REVERSAL', $rev->json('data.reversal_transaction.transaction_type'));
        $this->assertSame('DEBIT', $rev->json('data.reversal_transaction.direction'));

        $reversalJeId = (int) $rev->json('data.reversal_journal_entry_id');
        $this->assertNotSame($origJournalId, $reversalJeId);
        $this->assertSame($origJournalId, (int) DB::table('journal_entries')->where('id', $reversalJeId)->value('reverses_journal_entry_id'));

        // Original wallet transaction and journal entry are preserved immutably (never deleted)
        $this->assertNotNull(DB::table('customer_wallet_transactions')->where('id', $origTxId)->first());
        $this->assertNotNull(DB::table('journal_entries')->where('id', $origJournalId)->first());

        // Idempotent replay with same key succeeds without double-debiting
        $revReplay = $this->postJson("/api/v1/admin/wallet-funding-registry/{$registryId}/reverse", [
            'reason' => 'Bank recalled transfer due to sender recall notice #991.',
            'idempotency_key' => 'rev-auth-1',
        ])->assertStatus(200);
        $this->assertTrue((bool) $revReplay->json('data.idempotent_replay'));

        // Different idempotency key on already-reversed funding -> 409
        $this->postJson("/api/v1/admin/wallet-funding-registry/{$registryId}/reverse", [
            'reason' => 'Second reversal attempt',
            'idempotency_key' => 'rev-auth-2',
        ])->assertStatus(409);

        // Reversed external payment reference STILL cannot be reused to credit a wallet
        Sanctum::actingAs($customer);
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '3000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'REV-BANK-7788',
            'provider_name' => 'CAC Bank',
            'attachment' => $this->makeValidPng('rev2.png', 31),
        ])->assertStatus(409);
    }

    #[Group('serial')]
    public function test_funding_registry_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $migrationPath = 'database/migrations/2026_12_25_000005_create_wallet_funding_evidence_registry_tables.php';

        $this->artisan('migrate:rollback', ['--path' => $migrationPath, '--force' => true])
            ->assertExitCode(0);

        $this->assertFalse(DB::getSchemaBuilder()->hasTable('wallet_funding_evidence_registry'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('wallet_funding_duplicate_flags'));

        $this->artisan('migrate', ['--path' => $migrationPath, '--force' => true])
            ->assertExitCode(0);

        $this->assertTrue(DB::getSchemaBuilder()->hasTable('wallet_funding_evidence_registry'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('wallet_funding_duplicate_flags'));
    }
}
