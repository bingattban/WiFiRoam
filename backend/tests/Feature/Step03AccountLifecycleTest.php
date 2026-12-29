<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerStatusEmailService;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Step03AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug, string $password = 'StrongPass#2026'): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $roleSlug.' User',
            'email' => $email,
            'password' => Hash::make($password),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    private function enableReviewerMfa(User $reviewer): string
    {
        $totp = app(TotpMfaService::class);
        $secret = $totp->generateSecret();
        $reviewer->forceFill([
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($secret),
        ])->save();

        return $secret;
    }

    private function registerCustomer(string $email, string $phone, string $name = 'Step03 Customer'): User
    {
        $res = $this->postJson('/api/v1/auth/customer/register', [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();

        return User::query()->findOrFail((int) $res->json('data.user.id'));
    }

    public function test_r007_sensitive_modification_requires_evidence_ref_reauth_mfa_blocks_self_review_collisions_and_replay(): void
    {
        $admin = $this->createUserWithRole('step03.admin@example.test', 'super_admin');
        $adminSecret = $this->enableReviewerMfa($admin);
        $totp = app(TotpMfaService::class);

        $customer = $this->registerCustomer('step03.cust@example.test', '771112233');
        $otherCustomer = $this->registerCustomer('step03.other@example.test', '771112244', 'Other Customer');

        $customer->forceFill([
            'email_verified_at' => now('UTC'),
            'remember_token' => 'step03-remember',
        ])->save();
        $customer->createToken('active-mobile', ['customer_account']);
        DB::table('sessions')->insert([
            'id' => 'step03-session-id',
            'user_id' => $customer->id,
            'payload' => base64_encode('payload'),
            'last_activity' => now()->timestamp,
        ]);
        $recoveryId = (string) Str::uuid();
        DB::table('account_recovery_reviews')->insert([
            'id' => $recoveryId,
            'user_id' => $customer->id,
            'claim_digest' => hash('sha256', 'claim'),
            'identity_digest' => hash('sha256', 'identity'),
            'status' => 'PENDING',
            'expires_at' => now('UTC')->addDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // 1. Self-review must be rejected even if the service is invoked directly.
        Sanctum::actingAs($customer);
        $modId = (int) $this->postJson('/api/v1/customer/modification-requests', [
            'requested_email' => 'step03.new@example.test',
            'requested_phone' => '771112255',
            'reason' => 'Ownership-verified email and phone update',
        ])->assertCreated()->json('data.modification_request.id');

        try {
            app(CustomerAccountService::class)->reviewModificationRequest(
                requestId: $modId,
                decision: 'APPROVED',
                actorUserId: (int) $customer->id,
                reviewNotes: 'Self attempt',
                evidenceReference: 'TKT-SELF-01',
                currentPassword: 'CustomerPass#2026',
            );
            $this->fail('Self-review should have been rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('SELF_REVIEW_FORBIDDEN', $e->getMessage());
        }

        Sanctum::actingAs($admin);
        $reviewUrl = "/api/v1/admin/customer-modification-requests/{$modId}/review";

        // 2. Reject approval without protected evidence_reference.
        $this->postJson($reviewUrl, [
            'decision' => 'APPROVED',
            'review_notes' => 'Checked ticket',
            'current_password' => 'StrongPass#2026',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertStatus(422)->assertSee('IDENTITY_EVIDENCE_REQUIRED');

        // 3. Reject approval without reviewer password reauthentication.
        $this->postJson($reviewUrl, [
            'decision' => 'APPROVED',
            'review_notes' => 'Checked ticket',
            'evidence_reference' => 'TKT-2026-007',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertStatus(422)->assertSee('REVIEWER_REAUTH_REQUIRED');

        // 4. Reject approval without valid TOTP when reviewer has MFA enabled.
        $this->postJson($reviewUrl, [
            'decision' => 'APPROVED',
            'review_notes' => 'Checked ticket',
            'evidence_reference' => 'TKT-2026-007',
            'current_password' => 'StrongPass#2026',
            'totp_code' => '000000',
        ])->assertStatus(422)->assertSee('REVIEWER_MFA_REQUIRED');

        // Old data and sessions must remain completely preserved after failed attempts.
        $this->assertSame('step03.cust@example.test', $customer->fresh()->email);
        $this->assertSame('+967771112233', DB::table('customer_profiles')->where('user_id', $customer->id)->value('phone'));
        $this->assertSame('PENDING', DB::table('customer_account_modification_requests')->where('id', $modId)->value('status'));
        $this->assertGreaterThan(0, $customer->tokens()->count());

        // 5. Reject duplicate canonical phone/email collision inside transaction, preserving old data.
        Sanctum::actingAs($customer);
        $dupModId = (int) $this->postJson('/api/v1/customer/modification-requests', [
            'requested_phone' => '771112244', // belongs to $otherCustomer
            'reason' => 'Duplicate phone collision test',
        ])->assertCreated()->json('data.modification_request.id');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/customer-modification-requests/{$dupModId}/review", [
            'decision' => 'APPROVED',
            'review_notes' => 'Attempting duplicate phone',
            'evidence_reference' => 'TKT-2026-DUP',
            'current_password' => 'StrongPass#2026',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertStatus(422);
        $this->assertSame('+967771112233', DB::table('customer_profiles')->where('user_id', $customer->id)->value('phone'));
        $this->assertSame('+967771112244', DB::table('customer_profiles')->where('user_id', $otherCustomer->id)->value('phone'));
        $this->assertSame('PENDING', DB::table('customer_account_modification_requests')->where('id', $dupModId)->value('status'));

        // 6. Valid approval succeeds with evidence_reference + reauth + MFA, revokes sessions/recovery, audits & notifies.
        $this->postJson($reviewUrl, [
            'decision' => 'APPROVED',
            'review_notes' => 'Ownership confirmed via support desk',
            'evidence_reference' => 'TKT-2026-007',
            'current_password' => 'StrongPass#2026',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertOk()
            ->assertJsonPath('data.modification_request.status', 'APPROVED')
            ->assertJsonPath('data.modification_request.evidence_reference', 'TKT-2026-007');

        $this->assertSame('step03.new@example.test', $customer->fresh()->email);
        $this->assertNull($customer->fresh()->email_verified_at);
        $this->assertSame('+967771112255', DB::table('customer_profiles')->where('user_id', $customer->id)->value('phone'));
        $this->assertSame(0, $customer->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'step03-session-id']);
        $this->assertDatabaseHas('account_recovery_reviews', ['id' => $recoveryId, 'status' => 'REVOKED']);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'event_type' => 'CUSTOMER_IDENTITY_MODIFIED',
            'channel' => 'IN_APP',
        ]);
        // New unverified email must NOT receive SMTP notification.
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $customer->id,
            'event_type' => CustomerStatusEmailService::EVENT,
            'channel' => 'EMAIL',
        ]);
        $audit = DB::table('audit_logs')
            ->where('action', 'customer.modification_request_approved')
            ->where('target_id', (string) $modId)
            ->first();
        $this->assertNotNull($audit);
        $meta = json_decode((string) $audit->metadata_redacted_json, true);
        $this->assertSame('TKT-2026-007', $meta['evidence_reference'] ?? null);
        $this->assertTrue((bool) ($meta['reviewer_reauthenticated'] ?? false));
        $this->assertTrue((bool) ($meta['reviewer_mfa_verified'] ?? false));

        // 7. Replay on already-processed request is rejected.
        $this->postJson($reviewUrl, [
            'decision' => 'APPROVED',
            'review_notes' => 'Replay attempt',
            'evidence_reference' => 'TKT-2026-007',
            'current_password' => 'StrongPass#2026',
            'totp_code' => $totp->computeCode($adminSecret),
        ])->assertStatus(422)->assertSee('MODIFICATION_REQUEST_ALREADY_PROCESSED');
    }

    public function test_r008_due_review_never_auto_reactivates_purchased_cards_continue_and_partially_used_expired_card_blocks_closure(): void
    {
        $admin = $this->createUserWithRole('step03.r008.admin@example.test', 'super_admin');
        $customer = $this->registerCustomer('step03.r008.cust@example.test', '772223344', 'Lifecycle Customer');

        // Create approved package & inventory, fund wallet, and purchase one card.
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-S03-1GB', 'CODE_ONLY', 1000000000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $batch = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $batch['batch_id'],
            actorUserId: (int) $admin->id,
        );

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/customers/{$customer->id}/wallet/fund", [
            'amount' => '1000.0000',
            'reference' => 'S03-FUND-01',
            'idempotency_key' => 's03-fund-01',
        ])->assertCreated();

        Sanctum::actingAs($customer);
        $purchase = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 's03-purchase-01',
        ])->assertCreated();
        $voucherId = (int) DB::table('customer_card_purchases')->where('user_id', $customer->id)->value('voucher_id');
        $this->assertGreaterThan(0, $voucherId);
        $this->assertSame('0.0000', bcadd((string) DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'), '0', 4));

        // Suspend with a future UTC review date.
        $reviewAt = Carbon::now('UTC')->addHours(2)->format('Y-m-d\TH:i:s\Z');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Compliance review hold',
            'review_at_utc' => $reviewAt,
        ])->assertOk()->assertJsonPath('data.customer.status', 'SUSPENDED');

        // Advance time past review_at_utc: account MUST NOT auto-reactivate; login remains blocked.
        Carbon::setTestNow(Carbon::now('UTC')->addHours(4));
        try {
            $this->assertSame('SUSPENDED', $customer->fresh()->status);
            $this->postJson('/api/v1/auth/login', [
                'email' => $customer->email,
                'password' => 'CustomerPass#2026',
            ])->assertForbidden()->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');

            // Purchased voucher remains untouched and active during suspension.
            $this->assertSame('SOLD', DB::table('vouchers')->where('id', $voucherId)->value('status'));

            // Mark purchased card as partially used & expired: closure MUST fail closed without refund or breakage.
            $journalCountBefore = DB::table('journal_entries')->count();
            DB::table('vouchers')->where('id', $voucherId)->update(['status' => 'EXPIRED']);
            DB::table('voucher_quotas')->where('voucher_id', $voucherId)->update([
                'confirmed_bytes_consumed' => 250000000,
            ]);

            Sanctum::actingAs($admin);
            $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", [
                'status' => 'CLOSED',
                'reason' => 'Attempt closure with partially used expired card',
            ])->assertStatus(422)->assertSee('ACCOUNT_CLOSURE_CARD_REVIEW_REQUIRED');

            // No automatic refund, no breakage journal entry, wallet remains 0.0000, account remains SUSPENDED.
            $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
            $this->assertSame('0.0000', bcadd((string) DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'), '0', 4));
            $this->assertSame('SUSPENDED', $customer->fresh()->status);

            // Explicit authorized reactivation succeeds and is audited.
            $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", [
                'status' => 'ACTIVE',
                'reason' => 'Compliance review completed by authorized admin',
            ])->assertOk()
                ->assertJsonPath('data.customer.status', 'ACTIVE')
                ->assertJsonPath('data.customer.review_at_utc', null);
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'customer.account_reactivated',
                'target_id' => (string) $customer->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_r009_suspension_decoupled_from_smtp_outage_bounded_retries_dedup_and_unverified_manual_review_state(): void
    {
        $admin = $this->createUserWithRole('step03.r009.admin@example.test', 'super_admin');
        $verifiedCustomer = $this->registerCustomer('step03.verified@example.test', '773334455', 'Verified Customer');
        $verifiedCustomer->forceFill(['email_verified_at' => now('UTC')])->save();
        $unverifiedCustomer = $this->registerCustomer('step03.unverified@example.test', '773334466', 'Unverified Customer');

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);

        // Simulate persistent SMTP outage transport.
        $failingTransport = new class extends AbstractTransport implements TransportInterface
        {
            public int $attempts = 0;

            protected function doSend(SentMessage $message): void
            {
                $this->attempts++;
                throw new RuntimeException('Simulated SMTP outage');
            }

            public function __toString(): string
            {
                return 'failing-smtp';
            }
        };
        Mail::mailer('smtp')->setSymfonyTransport($failingTransport);

        Sanctum::actingAs($admin);

        // 1. Unverified email customer: status commits, NO email queued, explicit manual review state recorded.
        $unverifiedRes = $this->patchJson("/api/v1/admin/customers/{$unverifiedCustomer->id}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Unverified customer suspension',
        ])->assertOk()
            ->assertJsonPath('data.customer.status', 'SUSPENDED')
            ->assertJsonPath('data.customer.manual_notification_review_required', true)
            ->assertJsonPath('data.customer.notification_channel_state', 'MANUAL_REVIEW_REQUIRED_NO_VERIFIED_EMAIL');

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $unverifiedCustomer->id,
            'event_type' => CustomerStatusEmailService::EVENT,
            'channel' => 'EMAIL',
        ]);

        // 2. Verified email customer: status commits independently of SMTP outage.
        $this->patchJson("/api/v1/admin/customers/{$verifiedCustomer->id}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Verified customer suspension during mail outage',
        ])->assertOk()
            ->assertJsonPath('data.customer.status', 'SUSPENDED')
            ->assertJsonPath('data.customer.manual_notification_review_required', false)
            ->assertJsonPath('data.customer.notification_channel_state', 'VERIFIED_EMAIL_QUEUED');

        $emailRow = DB::table('notifications')
            ->where('user_id', $verifiedCustomer->id)
            ->where('event_type', CustomerStatusEmailService::EVENT)
            ->where('channel', 'EMAIL')
            ->first();
        $this->assertNotNull($emailRow);
        // Redaction check: neither plaintext email nor admin reason is stored in payload/body.
        $this->assertStringNotContainsString('step03.verified@example.test', (string) $emailRow->payload_json);
        $this->assertStringNotContainsString('Verified customer suspension during mail outage', (string) $emailRow->body_en);

        // Dedup check: re-enqueuing the same in-app notification ID does not create duplicate email rows.
        $inAppId = (int) DB::table('notifications')
            ->where('user_id', $verifiedCustomer->id)
            ->where('event_type', 'CUSTOMER_ACCOUNT_STATUS_CHANGED')
            ->value('id');
        app(CustomerStatusEmailService::class)->enqueue($verifiedCustomer, $inAppId, 'dup ar', 'dup en');
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $verifiedCustomer->id)
            ->where('event_type', CustomerStatusEmailService::EVENT)
            ->count());

        // 3. Bounded retries under persistent SMTP outage (MAX_ATTEMPTS = 3 with 10-minute backoff).
        try {
            $baseTime = Carbon::now('UTC');
            Carbon::setTestNow($baseTime);
            $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
            $this->assertDatabaseHas('notifications', [
                'id' => $emailRow->id,
                'delivery_status' => 'FAILED',
                'attempt_count' => 1,
                'last_error' => 'SMTP_DELIVERY_FAILED',
            ]);

            // Immediate retry within 10-minute backoff window does not burn another attempt.
            $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
            $this->assertSame(1, $failingTransport->attempts);

            // Attempt 2 after 11 minutes.
            Carbon::setTestNow($baseTime->copy()->addMinutes(11));
            $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
            $this->assertDatabaseHas('notifications', ['id' => $emailRow->id, 'attempt_count' => 2, 'delivery_status' => 'FAILED']);

            // Attempt 3 after 22 minutes -> reaches MAX_ATTEMPTS (3).
            Carbon::setTestNow($baseTime->copy()->addMinutes(22));
            $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
            $this->assertDatabaseHas('notifications', ['id' => $emailRow->id, 'attempt_count' => 3, 'delivery_status' => 'FAILED', 'last_error' => 'SMTP_DELIVERY_FAILED']);

            // Attempt 4 after 40 minutes -> strictly bounded, never exceeds 3 attempts.
            Carbon::setTestNow($baseTime->copy()->addMinutes(40));
            $this->artisan('wifi-roam:deliver-customer-status-emails')->assertSuccessful();
            $this->assertSame(3, $failingTransport->attempts);

            // Health summary reflects exhausted failure visibly, while account stays SUSPENDED.
            $health = app(CustomerStatusEmailService::class)->healthSummary();
            $this->assertTrue($health['smtp_configured']);
            $this->assertSame(1, $health['failed_exhausted']);
            $this->assertSame('SUSPENDED', $verifiedCustomer->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }
    }
}
