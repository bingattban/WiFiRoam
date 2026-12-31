<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OnboardingDirectoryAndChangeRequestsTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role): User
    {
        $user = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', $role)->value('id'),
        ]);

        return $user;
    }

    /** @return array{int,int} */
    private function tenant(string $name, string $status = 'ACTIVE'): array
    {
        $partner = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(), 'legal_name' => $name, 'display_name_ar' => $name,
            'display_name_en' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $network = DB::table('networks')->insertGetId([
            'partner_id' => $partner, 'code' => $name, 'name' => $name,
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$partner, $network];
    }

    public function test_application_consent_receipt_review_and_permissions(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->getJson('/api/v1/public/legal')->assertOk()->assertJsonPath('data.version', null);
        $application = [
            'request_id' => (string) Str::uuid(), 'legal_name' => 'Applicant LLC', 'network_name' => 'Example Network',
            'coverage' => 'Coverage', 'contact_name' => 'Applicant', 'contact_email' => 'apply@example.test',
            'terms_version_id' => 1, 'accepted_terms' => true,
        ];
        $this->postJson('/api/v1/public/partner-applications', $application)->assertConflict();

        Sanctum::actingAs($this->account('network_ops'));
        $legal = ['version' => 'test-1', 'terms_ar' => 'نص الاختبار', 'terms_en' => 'Test terms', 'privacy_ar' => 'اختبار الخصوصية', 'privacy_en' => 'Test privacy'];
        $this->postJson('/api/v1/admin/legal', $legal)->assertForbidden();

        Sanctum::actingAs($this->account('super_admin'));
        $id = $this->postJson('/api/v1/admin/legal', $legal)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/public/legal')->assertOk()->assertJsonPath('data.version', null);
        $this->postJson("/api/v1/admin/legal/{$id}/publish", [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/legal/{$id}/publish", ['confirm_publication' => true])->assertUnprocessable();
        $this->postJson("/api/v1/admin/legal/{$id}/publish", ['confirm_publication' => true, 'approval_reference' => 'OWNER-TEST-001'])->assertOk();
        $this->assertDatabaseHas('public_legal_versions', ['id' => $id, 'approval_reference' => 'OWNER-TEST-001']);
        $this->postJson("/api/v1/admin/legal/{$id}/publish", ['confirm_publication' => true, 'approval_reference' => 'OWNER-TEST-001'])->assertConflict();
        $this->getJson('/api/v1/public/legal')->assertOk()->assertJsonPath('data.version.version', 'test-1');
        $application['terms_version_id'] = $id;
        $application['accepted_terms'] = false;
        $this->postJson('/api/v1/public/partner-applications', $application)->assertUnprocessable();
        $application['accepted_terms'] = true;
        $receipt = $this->postJson('/api/v1/public/partner-applications', $application)->assertCreated()->json('data');
        $this->assertDatabaseHas('partner_applications', [
            'reference' => $receipt['reference'], 'receipt_hash' => hash('sha256', $receipt['receipt_token']),
            'terms_version_id' => $id, 'status' => 'PENDING_RECEIPT',
        ]);
        $this->assertDatabaseMissing('partner_applications', ['receipt_hash' => $receipt['receipt_token']]);
        $this->postJson('/api/v1/public/partner-applications', $application)->assertConflict();
        $this->postJson('/api/v1/public/partner-applications/status', ['reference' => $receipt['reference'], 'receipt_token' => str_repeat('0', 64)])->assertNotFound();
        $body = ['reference' => $receipt['reference'], 'receipt_token' => $receipt['receipt_token']];
        $id = DB::table('partner_applications')->where('reference', $receipt['reference'])->value('id');
        $partnersBefore = DB::table('partners')->count();
        $this->postJson("/api/v1/admin/partner-applications/{$id}/review", [
            'status' => 'APPROVED', 'reason' => 'Manual review', 'external_review_confirmed' => true,
        ])->assertConflict();
        $this->postJson('/api/v1/public/partner-applications/verify', $body)->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');
        $this->postJson('/api/v1/public/partner-applications/verify', $body)->assertOk()->assertJsonPath('data.status', 'PENDING_REVIEW');
        $this->postJson("/api/v1/admin/partner-applications/{$id}/review", ['status' => 'APPROVED', 'reason' => 'Manual review'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/partner-applications/{$id}/review", [
            'status' => 'APPROVED', 'reason' => 'Manual review', 'external_review_confirmed' => true,
        ])->assertOk();
        $this->assertEquals($partnersBefore, DB::table('partners')->count());
        $this->postJson('/api/v1/public/partner-applications/status', $body)->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')->assertJsonMissingPath('data.contact_email')->assertJsonMissingPath('data.review_reason');
        $this->getJson('/api/v1/admin/partner-applications')->assertOk()->assertJsonMissingPath('data.applications.0.receipt_hash');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ONBOARDING_APPLICATION_REVIEWED', 'reason_code' => 'APPROVED']);
    }

    public function test_approved_owner_provisioning_is_separate_idempotent_scoped_and_mfa_gated(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        config(['wifi_roam.enforce_privileged_mfa' => false, 'wifi_roam.require_username_transition' => false]);
        $this->freezeTime();
        $totp = app(TotpMfaService::class);
        $secret = $totp->generateSecret();
        $admin = $this->account('super_admin');
        $admin->forceFill([
            'password' => Hash::make('Reviewer-Strong#2026'),
            'mfa_enabled' => true, 'mfa_secret_encrypted' => $totp->encryptSecret($secret),
        ])->save();

        [$partnerId] = $this->tenant('APPROVED-OWNER');
        [$otherPartnerId] = $this->tenant('OTHER-PARTNER');
        [$inactivePartnerId] = $this->tenant('INACTIVE-PARTNER', 'SUSPENDED');
        $versionId = DB::table('public_legal_versions')->insertGetId([
            'version' => 'owner-test', 'terms_ar' => 'test', 'terms_en' => 'test',
            'privacy_ar' => 'test', 'privacy_en' => 'test', 'created_by' => $admin->id,
            'published_by' => $admin->id, 'published_at' => now('UTC'), 'approval_reference' => 'TEST',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $applicationId = DB::table('partner_applications')->insertGetId([
            'reference' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(),
            'receipt_hash' => hash('sha256', Str::random(64)), 'legal_name' => 'Approved Owner',
            'network_name' => 'Approved Network', 'coverage' => 'Example', 'contact_name' => 'Owner',
            'contact_email' => 'new-owner@example.test', 'terms_version_id' => $versionId,
            'consented_at' => now('UTC'), 'receipt_confirmed_at' => now('UTC'),
            'receipt_expires_at' => now('UTC')->addHour(), 'status' => 'PENDING_REVIEW',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $body = [
            'approved_application_id' => $applicationId, 'partner_id' => $partnerId,
            'role_slug' => 'partner_owner', 'username' => 'new-owner', 'email' => 'new-owner@example.test',
            'password' => 'Initial-Owner#2026', 'ownership_confirmed' => true,
            'handoff_reference' => 'REVIEW-TEST-004', 'current_password' => 'Reviewer-Strong#2026',
            'totp_code' => $totp->computeCode($secret),
        ];
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/users', $body)->assertConflict()->assertJsonPath('error.code', 'OWNER_MFA_POLICY_PENDING');
        config(['wifi_roam.enforce_privileged_mfa' => true]);
        $this->postJson('/api/v1/admin/users', $body)->assertConflict()->assertJsonPath('error.code', 'APPLICATION_NOT_APPROVED');
        $this->postJson('/api/v1/admin/partner-applications/'.$applicationId.'/review', [
            'status' => 'APPROVED', 'reason' => 'Externally reviewed', 'external_review_confirmed' => true,
        ])->assertOk();
        $this->assertDatabaseCount('partner_application_owner_provisionings', 0);
        $this->assertDatabaseMissing('users', ['username' => 'new-owner']);

        $this->postJson('/api/v1/admin/users', array_replace($body, ['current_password' => 'Incorrect']))
            ->assertForbidden()->assertJsonPath('error.code', 'OWNER_PROVISIONING_REAUTH_REQUIRED');
        // Each valid privileged action consumes its MFA code, even when the business request is rejected.
        $this->postJson('/api/v1/admin/users', $body)->assertForbidden()->assertJsonPath('error.code', 'OWNER_PROVISIONING_REAUTH_REQUIRED');
        $this->travel(30)->seconds();
        $body['totp_code'] = $totp->computeCode($secret);
        $this->postJson('/api/v1/admin/users', array_replace($body, ['partner_id' => $inactivePartnerId]))
            ->assertConflict()->assertJsonPath('error.code', 'OWNER_PARTNER_NOT_ACTIVE');
        $conflict = $this->account('customer_account');
        $conflict->forceFill(['email' => $body['email']])->save();
        $this->travel(30)->seconds();
        $body['totp_code'] = $totp->computeCode($secret);
        $this->postJson('/api/v1/admin/users', $body)->assertConflict()->assertJsonPath('error.code', 'OWNER_IDENTITY_UNAVAILABLE');
        $this->assertTrue($conflict->hasRole('customer_account'));
        $conflict->forceFill(['email' => 'separate-customer@example.test'])->save();

        $this->travel(30)->seconds();
        $body['totp_code'] = $totp->computeCode($secret);
        $created = $this->postJson('/api/v1/admin/users', $body)->assertCreated()
            ->assertJsonPath('data.already_provisioned', false)->assertJsonMissingPath('data.password');
        $ownerId = (int) $created->json('data.id');
        $this->travel(30)->seconds();
        $body['totp_code'] = $totp->computeCode($secret);
        $this->postJson('/api/v1/admin/users', array_replace($body, ['password' => 'Different-Owner#2026']))
            ->assertOk()->assertJsonPath('data.already_provisioned', true)->assertJsonPath('data.id', $ownerId);
        $this->travel(30)->seconds();
        $body['totp_code'] = $totp->computeCode($secret);
        $this->postJson('/api/v1/admin/users', array_replace($body, ['partner_id' => $otherPartnerId]))
            ->assertConflict()->assertJsonPath('error.code', 'OWNER_ALREADY_PROVISIONED');
        $owner = User::query()->findOrFail($ownerId);
        $this->assertTrue(Hash::check($body['password'], $owner->password));
        $this->assertSame([$partnerId], $owner->authorizedPartnerIds());
        $this->assertNull($owner->email_verified_at);
        $this->assertDatabaseCount('partner_application_owner_provisionings', 1);
        $this->assertDatabaseCount('partners', 3);
        $this->getJson('/api/v1/admin/partner-applications')->assertOk()
            ->assertJsonPath('data.applications.0.owner_user_id', $ownerId)
            ->assertJsonMissingPath('data.applications.0.handoff_reference');
        $audit = (string) DB::table('audit_logs')->where('action', 'ONBOARDING_OWNER_PROVISIONED')->value('metadata_redacted_json');
        $this->assertStringNotContainsString($body['password'], $audit);
        $this->assertStringNotContainsString($body['current_password'], $audit);

        // A network operator may review but must never provision identities.
        $networkOps = $this->account('network_ops');
        $networkOps->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret())])->save();
        Sanctum::actingAs($networkOps);
        $this->postJson('/api/v1/admin/users', $body)->assertForbidden();
        $this->getJson('/api/v1/admin/partner-applications')->assertOk()->assertJsonPath('data.can_provision_owner', false);

        // The newly provisioned account receives an enrollment-only token.
        auth()->forgetGuards();
        $login = $this->postJson('/api/v1/auth/login', ['username' => $body['username'], 'password' => $body['password']])
            ->assertOk()->assertJsonPath('data.mfa_enrollment_required', true);
        $token = (string) $login->json('data.token');
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/partners/'.$partnerId.'/summary')
            ->assertForbidden()->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        // With valid configured MFA, the owner has only its own tenant scope.
        $owner->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret())])->save();
        $owner->tokens()->delete();
        $fullToken = $owner->createToken('verified-owner-fixture', ['partner_owner'])->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($fullToken)->getJson('/api/v1/partners/'.$partnerId.'/summary')->assertOk();
        auth()->forgetGuards();
        $this->withToken($fullToken)->getJson('/api/v1/partners/'.$otherPartnerId.'/summary')->assertForbidden();
    }

    public function test_location_publication_and_partner_change_request_are_scoped_and_review_only(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        [$partnerA, $networkA] = $this->tenant('SCOPE-A');
        [$partnerB, $networkB] = $this->tenant('SCOPE-B', 'SUSPENDED');

        $admin = $this->account('network_ops');
        Sanctum::actingAs($admin);
        $location = ['network_id' => $networkA, 'label_ar' => 'نقطة', 'label_en' => 'Point', 'address_ar' => 'عنوان', 'address_en' => 'Address'];
        $locationId = $this->postJson('/api/v1/admin/sales-locations', $location + ['active' => true])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/public/sales-locations?network_code=SCOPE-A')->assertOk()->assertJsonCount(0, 'data.locations');
        $this->patchJson("/api/v1/admin/sales-locations/{$locationId}", ['active' => true])->assertOk();
        $this->getJson('/api/v1/public/sales-locations?network_code=SCOPE-A')->assertOk()
            ->assertJsonPath('data.locations.0.label_en', 'Point');
        $location['network_id'] = $networkB;
        $hiddenId = $this->postJson('/api/v1/admin/sales-locations', $location)->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/admin/sales-locations/{$hiddenId}", ['active' => true])->assertOk();
        $this->getJson('/api/v1/public/sales-locations?network_code=SCOPE-B')->assertOk()->assertJsonCount(0, 'data.locations');

        $owner = $this->account('partner_owner');
        DB::table('tenant_memberships')->insert([
            'user_id' => $owner->id, 'partner_id' => $partnerA, 'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/admin/change-requests')->assertForbidden();
        $payload = [
            'request_id' => (string) Str::uuid(), 'partner_id' => $partnerA, 'network_id' => $networkB,
            'field' => 'name', 'proposed_value' => 'New Name', 'reason' => 'Correction',
        ];
        $this->postJson('/api/v1/partner/change-requests', $payload)->assertNotFound();
        $payload['network_id'] = $networkA;
        $payload['field'] = 'status';
        $this->postJson('/api/v1/partner/change-requests', $payload)->assertUnprocessable();
        $payload['field'] = 'name';
        $id = $this->postJson('/api/v1/partner/change-requests', $payload)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('partner_change_requests', ['id' => $id, 'old_value' => 'SCOPE-A', 'partner_id' => $partnerA]);
        $this->postJson('/api/v1/partner/change-requests', $payload)->assertConflict();
        $this->getJson('/api/v1/partner/change-requests')->assertOk()->assertJsonCount(1, 'data.requests')->assertJsonCount(1, 'data.partners');
        $this->postJson("/api/v1/admin/change-requests/{$id}/review", ['status' => 'APPROVED', 'reason' => 'OK'])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/change-requests/{$id}/review", ['status' => 'APPROVED', 'reason' => 'OK'])->assertOk();
        $this->postJson("/api/v1/admin/change-requests/{$id}/review", ['status' => 'REJECTED', 'reason' => 'Again'])->assertConflict();
        $this->assertDatabaseHas('networks', ['id' => $networkA, 'name' => 'SCOPE-A']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'PARTNER_CHANGE_REQUEST_REVIEWED', 'reason_code' => 'APPROVED']);
    }
}
