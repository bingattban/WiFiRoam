<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Customers\Services\RechargeEvidenceService;
use App\Modules\Operations\Services\BackupAndRecoveryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

final class WalletRechargeEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        Storage::fake('recharge_evidence');
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::query()->create([
            'name' => 'Test '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

        return $user;
    }

    private function createCustomer(string $email): User
    {
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Customer '.$email,
            'email' => $email,
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();

        return User::query()->findOrFail((int) $reg->json('data.user.id'));
    }

    private function validPngBytes(): string
    {
        // Valid 1x1 transparent PNG binary
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );
    }

    private function validPdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private function makeUploadedFile(string $filename, string $bytes, string $clientMime = 'image/png'): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'ev_test_');
        assert(is_string($tmpPath));
        file_put_contents($tmpPath, $bytes);

        return new UploadedFile($tmpPath, $filename, $clientMime, UPLOAD_ERR_OK, true);
    }

    public function test_configured_unavailable_scanner_rejects_evidence_without_funding(): void
    {
        $customer = $this->createCustomer('ev.scanner.unavailable@example.com');
        Sanctum::actingAs($customer);
        config([
            'wifi_roam.wallet_recharge_evidence.malware_scanner_enabled' => true,
            'wifi_roam.wallet_recharge_evidence.malware_scanner_binary' => '/unavailable/wifi-roam-scanner',
            'wifi_roam.wallet_recharge_evidence.malware_scanner_fail_closed' => true,
        ]);

        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'SCANNER-UNAVAILABLE-1',
            'attachments' => [$this->makeUploadedFile('receipt.png', $this->validPngBytes())],
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertSame(0, DB::table('customer_wallet_recharge_evidences')->where('user_id', $customer->id)->count());
        $this->assertSame(0, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->count());
    }

    public function test_legacy_evidence_rescan_requires_fresh_clean_result_and_preserves_original_row_and_wallet(): void
    {
        $customer = $this->createCustomer('ev.legacy.rescan@example.com');
        Sanctum::actingAs($customer);
        config(['wifi_roam.wallet_recharge_evidence.malware_scanner_enabled' => false]);
        $res = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'LEGACY-RESCAN-1',
            'attachments' => [$this->makeUploadedFile('receipt.png', $this->validPngBytes())],
        ], ['Accept' => 'application/json'])->assertCreated();
        $uuid = (string) $res->json('data.recharge_request.evidences.0.uuid');
        $original = DB::table('customer_wallet_recharge_evidences')->where('storage_uuid', $uuid)->firstOrFail();
        $this->assertSame('SKIPPED_UNAVAILABLE', $original->malware_scan_status);

        // This isolated fixture exercises subprocess/receipt handling, not ClamAV detection.
        $scanner = tempnam(sys_get_temp_dir(), 'wr_scanner_test_');
        assert(is_string($scanner));
        $writeScanner = static function (string $date, int $exit) use ($scanner): void {
            file_put_contents($scanner, "#!/bin/sh\nif [ \"$1\" = --version ]; then printf '%s\\n' 'ClamAV fixture/12345/{$date}'; exit 0; fi\nexit {$exit}\n");
            chmod($scanner, 0700);
        };
        config([
            'wifi_roam.wallet_recharge_evidence.malware_scanner_enabled' => true,
            'wifi_roam.wallet_recharge_evidence.malware_scanner_binary' => $scanner,
            'wifi_roam.wallet_recharge_evidence.malware_scanner_fail_closed' => true,
        ]);
        try {
            $writeScanner(gmdate('D M j H:i:s Y', now('UTC')->subDays(8)->getTimestamp()), 0);
            $this->artisan('wifi-roam:rescan-recharge-evidence', ['uuid' => $uuid, '--change-reference' => 'CHG-123'])->assertFailed();
            $this->assertSame(0, DB::table('customer_wallet_recharge_evidence_rescans')->count());

            $writeScanner(gmdate('D M j H:i:s Y', now('UTC')->getTimestamp()), 1);
            $this->artisan('wifi-roam:rescan-recharge-evidence', ['uuid' => $uuid, '--change-reference' => 'CHG-123'])->assertFailed();
            $this->assertSame(0, DB::table('customer_wallet_recharge_evidence_rescans')->count());

            $writeScanner(gmdate('D M j H:i:s Y', now('UTC')->getTimestamp()), 0);
            $this->artisan('wifi-roam:rescan-recharge-evidence', ['uuid' => $uuid, '--change-reference' => 'CHG-123'])->assertSuccessful();
            $this->artisan('wifi-roam:rescan-recharge-evidence', ['uuid' => $uuid, '--change-reference' => 'CHG-123'])->assertSuccessful();
            $this->assertSame(1, DB::table('customer_wallet_recharge_evidence_rescans')->where('evidence_id', $original->id)->count());
            $this->assertEquals($original, DB::table('customer_wallet_recharge_evidences')->where('id', $original->id)->firstOrFail());
            $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

            $listed = app(RechargeEvidenceService::class)->listEvidencesForRequest((int) $original->recharge_request_id);
            $this->assertSame('CLEAN', $listed[0]['malware_scan_status']);
            $this->assertSame('SKIPPED_UNAVAILABLE', $listed[0]['original_malware_scan_status']);
        } finally {
            unlink($scanner);
        }
    }

    public function test_valid_evidence_upload_private_storage_and_controlled_download_without_crediting_wallet(): void
    {
        $financeAdmin = $this->createUserWithRole('ev.fin@example.com', 'finance_admin');
        $customer = $this->createCustomer('ev.cust@example.com');

        Sanctum::actingAs($customer);
        $pngBytes = $this->validPngBytes();
        $pdfBytes = $this->validPdfBytes();

        // Submit BANK_TRANSFER recharge with valid PNG attachment + payment metadata
        $res = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '3500.0000',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'KUR-2026-778899',
            'payment_date' => '2026-12-25',
            'provider_name' => 'Al-Kuraimi Islamic Bank',
            'provider_account_masked' => '****8821',
            'customer_notes' => 'Transfer receipt attached',
            'attachments' => [
                $this->makeUploadedFile('../../evil/../receipt_01.png', $pngBytes, 'image/png'),
            ],
        ], ['Accept' => 'application/json'])->assertCreated();

        $reqId = (int) $res->json('data.recharge_request.id');
        $uuid = (string) $res->json('data.recharge_request.evidences.0.uuid');
        $this->assertNotEmpty($uuid);
        $this->assertSame('BANK_TRANSFER', $res->json('data.recharge_request.payment_method'));
        $this->assertSame('2026-12-25', $res->json('data.recharge_request.payment_date'));
        $this->assertSame('Al-Kuraimi Islamic Bank', $res->json('data.recharge_request.provider_name'));
        $this->assertTrue((bool) $res->json('data.recharge_request.evidence_required'));
        $this->assertSame(1, (int) $res->json('data.recharge_request.evidence_count'));
        // Internal private storage path MUST NEVER be leaked in API responses
        $this->assertArrayNotHasKey('storage_path', (array) $res->json('data.recharge_request.evidences.0'));

        // Upload a second valid PDF receipt to the same PENDING request
        $upload2 = $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('bank_slip.pdf', $pdfBytes, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $pdfUuid = (string) $upload2->json('data.evidences.0.uuid');
        $this->assertSame('application/pdf', $upload2->json('data.evidences.0.mime_type'));
        $upload2->assertJsonMissingPath('data.evidences.0.malware_scan_engine')
            ->assertJsonMissingPath('data.evidences.0.storage_path');

        // Verify stored in private disk with unpredictable path & NOT in public disk
        $dbEvidence = DB::table('customer_wallet_recharge_evidences')->where('storage_uuid', $uuid)->firstOrFail();
        $this->assertSame('recharge_evidence', $dbEvidence->storage_disk);
        $this->assertStringNotContainsString('receipt_01', (string) $dbEvidence->storage_path);
        $this->assertStringNotContainsString('..', (string) $dbEvidence->storage_path);
        Storage::disk('recharge_evidence')->assertExists((string) $dbEvidence->storage_path);

        // Uploading evidence MUST NEVER increase wallet balance
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

        // Customer can download own evidence with hardened headers
        $dl = $this->get("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences/{$uuid}/download")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Evidence-SHA256', hash('sha256', $pngBytes));
        $this->assertSame($pngBytes, $dl->getContent());

        // Authorized finance admin can also download PDF evidence
        Sanctum::actingAs($financeAdmin);
        $adminDl = $this->get("/api/v1/admin/wallet-recharge-requests/{$reqId}/evidences/{$pdfUuid}/download")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($pdfBytes, $adminDl->getContent());

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/wallet/recharge-requests/{$reqId}/cancel", ['reason' => 'Submitted in error'])
            ->assertOk()
            ->assertJsonPath('data.recharge_request.status', 'CANCELLED')
            ->assertJsonMissingPath('data.recharge_request.duplicate_flag_count')
            ->assertJsonMissingPath('data.recharge_request.reviewed_by_user_id')
            ->assertJsonMissingPath('data.recharge_request.funding_identity_hash')
            ->assertJsonMissingPath('data.recharge_request.evidences.0.malware_scan_engine');

        // Verify all 4 approved payment methods (CASH, BANK_TRANSFER, REMITTANCE, ELECTRONIC_WALLET)
        Sanctum::actingAs($customer);
        foreach (['CASH', 'REMITTANCE', 'ELECTRONIC_WALLET'] as $method) {
            $mRes = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
                'requested_amount' => '1000.00',
                'payment_method' => $method,
                'payment_reference' => 'REF-'.$method,
                'provider_name' => 'Provider '.$method,
            ])->assertCreated();
            $this->assertSame($method, $mRes->json('data.recharge_request.payment_method'));
            $this->assertSame($method !== 'CASH', (bool) $mRes->json('data.recharge_request.evidence_required'));
        }

        // Unsupported payment method rejected
        $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1000.00',
            'payment_method' => 'CRYPTO_DIRECT',
            'payment_reference' => 'BAD-METHOD',
        ])->assertStatus(422);
    }

    public function test_invalid_mime_executable_and_oversized_files_are_rejected(): void
    {
        $customer = $this->createCustomer('ev.badfiles@example.com');
        Sanctum::actingAs($customer);

        $reqRes = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1500.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'BAD-FILES-REF',
        ])->assertCreated();
        $reqId = (int) $reqRes->json('data.recharge_request.id');

        // 1. Invalid MIME: plain text disguised as .jpg
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('fake.jpg', 'This is not a JPEG image at all', 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2. Extension mismatch: valid PDF bytes named .png
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('mismatch.png', $this->validPdfBytes(), 'image/png'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 3. Executable PHP script
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('shell.php', '<?php system($_GET["c"]); ?>', 'application/x-php'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 4. Double extension executable (.php.png)
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('receipt.php.png', $this->validPngBytes(), 'image/png'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 5. Embedded PHP payload inside PNG bytes
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('polyglot.png', $this->validPngBytes().'<?php echo 1; ?>', 'image/png'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 6. ELF binary disguised as .pdf
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('bin.pdf', "\x7FELF\x02\x01\x01\x00".str_repeat("\x00", 64), 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 7. PDF with embedded /JavaScript action
        $evilPdf = "%PDF-1.4\n1 0 obj << /Type /Action /S /JavaScript /JS (app.alert(1)) >> endobj\n%%EOF\n";
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('js_action.pdf', $evilPdf, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 8. Oversized file (> configured 65536 bytes cap)
        config(['wifi_roam.wallet_recharge_evidence.max_file_size_bytes' => 65_536]);
        $oversizedPdf = $this->validPdfBytes().str_repeat('A', 70_000);
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('huge.pdf', $oversizedPdf, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 9. Nested multipart arrays must be rejected rather than silently dropped.
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachments' => [['nested' => $this->makeUploadedFile('receipt.png', $this->validPngBytes())]],
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => ['nested' => $this->makeUploadedFile('receipt.png', $this->validPngBytes())],
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        // Zero evidence rows created, zero files written to private disk
        $this->assertSame(0, DB::table('customer_wallet_recharge_evidences')->count());
        $this->assertSame([], Storage::disk('recharge_evidence')->allFiles());
    }

    public function test_unauthorized_and_cross_customer_evidence_access_are_blocked(): void
    {
        $customerA = $this->createCustomer('ev.a@example.com');
        $customerB = $this->createCustomer('ev.b@example.com');
        $partner = $this->createUserWithRole('ev.partner@example.com', 'partner_owner');

        Sanctum::actingAs($customerA);
        $res = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2000.00',
            'payment_method' => 'ELECTRONIC_WALLET',
            'payment_reference' => 'EW-5544',
            'provider_name' => 'Jawali',
            'attachment' => $this->makeUploadedFile('jawali.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertCreated();

        $reqId = (int) $res->json('data.recharge_request.id');
        $uuid = (string) $res->json('data.recharge_request.evidences.0.uuid');

        // Cross-customer access attempts by Customer B MUST be denied
        Sanctum::actingAs($customerB);
        $this->getJson("/api/v1/customer/wallet/recharge-requests/{$reqId}")->assertNotFound();
        $this->get("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences/{$uuid}/download", ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences/{$uuid}")->assertNotFound();
        $this->postJson("/api/v1/customer/wallet/recharge-requests/{$reqId}/cancel")->assertNotFound();
        $this->post("/api/v1/customer/wallet/recharge-requests/{$reqId}/evidences", [
            'attachment' => $this->makeUploadedFile('intruder.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertNotFound();

        // Unauthorized partner role cannot access admin download or admin detail
        Sanctum::actingAs($partner);
        $this->getJson("/api/v1/admin/wallet-recharge-requests/{$reqId}")->assertForbidden();
        $this->get("/api/v1/admin/wallet-recharge-requests/{$reqId}/evidences/{$uuid}/download", ['Accept' => 'application/json'])->assertForbidden();

        // Customer cannot access admin download endpoint
        Sanctum::actingAs($customerA);
        $this->get("/api/v1/admin/wallet-recharge-requests/{$reqId}/evidences/{$uuid}/download", ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_approval_requires_evidence_permissions_receipt_verification_and_valid_state_transitions(): void
    {
        $financeAdmin = $this->createUserWithRole('st.fin@example.com', 'finance_admin');
        $supportAgent = $this->createUserWithRole('st.sup@example.com', 'support_agent');
        $customer = $this->createCustomer('st.cust@example.com');

        // 1. Submit BANK_TRANSFER WITHOUT evidence
        Sanctum::actingAs($customer);
        $bankReq = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '4000.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'NO-EVIDENCE-1',
        ])->assertCreated();
        $bankReqId = (int) $bankReq->json('data.recharge_request.id');

        // Support agent lacks permission to start review, approve, or reject
        Sanctum::actingAs($supportAgent);
        $this->getJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}")->assertForbidden();
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/review-start")->assertForbidden();
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/approve", [
            'idempotency_key' => 'sup-try-1',
        ])->assertForbidden();
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/reject", [
            'rejection_reason' => 'Not allowed',
        ])->assertForbidden();

        // Finance admin CANNOT approve BANK_TRANSFER without uploaded evidence
        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/approve", [
            'idempotency_key' => 'fin-no-ev-1',
            'receipt_verified' => true,
        ])->assertStatus(422);
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

        // Customer uploads valid evidence
        Sanctum::actingAs($customer);
        $up = $this->post("/api/v1/customer/wallet/recharge-requests/{$bankReqId}/evidences", [
            'attachment' => $this->makeUploadedFile('valid_slip.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertCreated();
        $evUuid = (string) $up->json('data.evidences.0.uuid');

        Sanctum::actingAs($supportAgent);
        $this->get("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/evidences/{$evUuid}/download", ['Accept' => 'application/json'])->assertForbidden();

        // Finance admin transitions PENDING -> UNDER_REVIEW
        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/review-start", [
            'review_notes' => 'Checking bank statement',
        ])->assertOk()->assertJsonPath('data.recharge_request.status', 'UNDER_REVIEW');

        // Customer CANNOT cancel or delete evidence once UNDER_REVIEW
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/wallet/recharge-requests/{$bankReqId}/cancel")->assertStatus(409);
        $this->deleteJson("/api/v1/customer/wallet/recharge-requests/{$bankReqId}/evidences/{$evUuid}")->assertStatus(409);

        // Finance admin CANNOT approve with receipt_verified = false
        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/approve", [
            'idempotency_key' => 'fin-unverified-1',
            'receipt_verified' => false,
        ])->assertStatus(422);

        foreach ([[], ['receipt_verified' => 'forged']] as $unverified) {
            $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/approve", [
                'idempotency_key' => 'fin-unverified-1',
                ...$unverified,
            ])->assertStatus(422);
        }
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseMissing('customer_wallet_transactions', ['reference_id' => (string) $bankReqId, 'transaction_type' => 'RECHARGE_APPROVAL']);
        $this->assertDatabaseMissing('wallet_funding_evidence_registry', ['recharge_request_id' => $bankReqId]);

        // Finance admin approves UNDER_REVIEW -> APPROVED with verified financial ref
        $approved = $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/approve", [
            'idempotency_key' => 'fin-approve-bank-1',
            'financial_transaction_reference' => 'BANK-SETTLE-9981',
            'review_notes' => 'Funds verified in bank account',
            'receipt_verified' => true,
        ])->assertOk()
            ->assertJsonPath('data.recharge_request.status', 'APPROVED')
            ->assertJsonPath('data.recharge_request.decision', 'APPROVED')
            ->assertJsonPath('data.recharge_request.financial_transaction_reference', 'BANK-SETTLE-9981')

            ->assertJsonPath('data.wallet.balance', '4000.0000');

        $this->assertTrue((bool) $approved->json('data.recharge_request.receipt_verified_by_admin'));

        // Evidence is permanently locked and preserved after approval
        $this->assertTrue((bool) $approved->json('data.recharge_request.evidences.0.is_locked'));
        $this->assertNotNull($approved->json('data.recharge_request.evidences.0.locked_at_utc'));

        // Customer CANNOT modify, delete, or add evidence after approval
        Sanctum::actingAs($customer);
        $this->deleteJson("/api/v1/customer/wallet/recharge-requests/{$bankReqId}/evidences/{$evUuid}")->assertStatus(409);
        $this->post("/api/v1/customer/wallet/recharge-requests/{$bankReqId}/evidences", [
            'attachment' => $this->makeUploadedFile('post_approve.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertStatus(409);

        // Invalid terminal transitions from APPROVED MUST be rejected (409)
        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/reject", [
            'rejection_reason' => 'Too late',
        ])->assertStatus(409);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}/review-start")->assertStatus(409);

        // State history recorded cleanly: NULL->PENDING, PENDING->UNDER_REVIEW, UNDER_REVIEW->APPROVED
        $detail = $this->getJson("/api/v1/admin/wallet-recharge-requests/{$bankReqId}")->assertOk();
        $states = array_map(
            static fn (array $h): string => (string) $h['to_status'],
            (array) $detail->json('data.recharge_request.state_history')
        );
        $this->assertSame(['PENDING', 'UNDER_REVIEW', 'APPROVED'], $states);

        // 2. Rejected recharge request preserves evidence and cannot be approved later
        Sanctum::actingAs($customer);
        $rejReq = $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '1200.00',
            'payment_method' => 'REMITTANCE',
            'payment_reference' => 'REM-BAD-1',
            'attachment' => $this->makeUploadedFile('remit.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertCreated();
        $rejId = (int) $rejReq->json('data.recharge_request.id');
        $rejUuid = (string) $rejReq->json('data.recharge_request.evidences.0.uuid');

        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$rejId}/reject", [
            'rejection_reason' => 'Remittance number not received',
        ])->assertOk()
            ->assertJsonPath('data.recharge_request.status', 'REJECTED')
            ->assertJsonPath('data.recharge_request.decision', 'REJECTED')
            ->assertJsonPath('data.recharge_request.rejection_reason', 'Remittance number not received');

        // Cannot approve a REJECTED request
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$rejId}/approve", [
            'idempotency_key' => 'try-approve-rejected',
            'receipt_verified' => true,
        ])->assertStatus(409);

        // Rejected evidence remains downloadable for audit, wallet stays at 4000.0000
        $this->get("/api/v1/admin/wallet-recharge-requests/{$rejId}/evidences/{$rejUuid}/download")->assertOk();
        $this->assertSame('4000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

        // 3. CASH method allows approval without uploaded receipt when admin verifies receipt
        Sanctum::actingAs($customer);
        $cashReq = $this->postJson('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '500.00',
            'payment_method' => 'CASH',
            'payment_reference' => 'OFFICE-CASH-101',
        ])->assertCreated();
        $cashId = (int) $cashReq->json('data.recharge_request.id');

        Sanctum::actingAs($financeAdmin);
        $this->postJson("/api/v1/admin/wallet-recharge-requests/{$cashId}/approve", [
            'idempotency_key' => 'cash-approve-101',
            'receipt_verified' => true,
            'financial_transaction_reference' => 'CASH-VOUCHER-101',
        ])->assertOk()->assertJsonPath('data.wallet.balance', '4500.0000');

        // 4. Sensitive financial keys redacted from logs & backup policy includes private evidence inventory
        $redacted = SecretRedactor::redact([
            'payment_reference' => 'KUR-2026-778899',
            'financial_transaction_reference' => 'BANK-SETTLE-9981',
            'storage_path' => '2026/12/abc123.png',
            'iban' => 'YE00123456',
            'safe_field' => 'ok',
        ]);
        $this->assertSame('[REDACTED]', $redacted['payment_reference']);
        $this->assertSame('[REDACTED]', $redacted['financial_transaction_reference']);
        $this->assertSame('[REDACTED]', $redacted['storage_path']);
        $this->assertSame('[REDACTED]', $redacted['iban']);
        $this->assertSame('ok', $redacted['safe_field']);

        $backupStatus = app(BackupAndRecoveryService::class)->getStatus();
        $this->assertTrue((bool) $backupStatus['wallet_recharge_evidence']['included_in_backup_policy']);
        $this->assertSame(2, (int) $backupStatus['wallet_recharge_evidence']['active_evidence_files']);
        $this->assertSame(1, (int) $backupStatus['wallet_recharge_evidence']['locked_approved_files']);
    }

    public function test_storage_failure_rolls_back_recharge_submission_with_zero_orphans(): void
    {
        $customer = $this->createCustomer('ev.storfail@example.com');

        // Simulate private storage disk write failure
        Storage::shouldReceive('disk')
            ->with('recharge_evidence')
            ->andReturn(new class
            {
                public function put(string $path, mixed $contents, mixed $options = []): bool
                {
                    return false;
                }

                public function exists(string $path): bool
                {
                    return false;
                }

                public function delete(string $path): bool
                {
                    return true;
                }
            });

        Sanctum::actingAs($customer);
        $this->post('/api/v1/customer/wallet/recharge-requests', [
            'requested_amount' => '2500.00',
            'payment_method' => 'BANK_TRANSFER',
            'payment_reference' => 'STOR-FAIL-1',
            'attachment' => $this->makeUploadedFile('receipt.png', $this->validPngBytes()),
        ], ['Accept' => 'application/json'])->assertStatus(500);

        // Full transaction rollback: zero recharge requests, zero evidence rows, zero state history, balance untouched
        $this->assertSame(0, DB::table('customer_wallet_recharge_requests')->count());
        $this->assertSame(0, DB::table('customer_wallet_recharge_evidences')->count());
        $this->assertSame(0, DB::table('customer_wallet_recharge_state_history')->count());
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    #[Group('serial')]
    public function test_wallet_recharge_evidence_migration_rolls_back_and_reapplies_cleanly(): void
    {
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_30_010010_create_recharge_evidence_rescans.php', '--force' => true]);
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_evidence_rescans'));
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_25_000004_create_wallet_recharge_evidence_tables.php', '--force' => true]);
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_evidences'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_state_history'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_evidences'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_state_history'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('customer_wallet_recharge_evidence_rescans'));
    }
}
