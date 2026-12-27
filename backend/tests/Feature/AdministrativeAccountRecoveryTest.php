<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdministrativeAccountRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_recovery_requires_ownership_review_and_consumes_private_secret_once(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $customer = User::query()->create([
            'name' => 'Customer',
            'username' => 'recovery.customer',
            'email' => null,
            'password' => 'OriginalPassword#2026',
            'status' => 'ACTIVE',
        ]);
        $reviewer = User::query()->create([
            'name' => 'Reviewer',
            'username' => 'reviewer.admin',
            'email' => 'reviewer@example.test',
            'password' => 'Administrator#2026',
            'status' => 'ACTIVE',
        ]);
        $totp = app(TotpMfaService::class);
        $secret = $totp->generateSecret();
        $reviewer->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => $totp->encryptSecret($secret)])->save();
        foreach ([[$customer, 'customer_account'], [$reviewer, 'super_admin']] as [$user, $role]) {
            DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', $role)->value('id')]);
        }
        $customerToken = $customer->createToken('customer-device', ['customer_account'])->plainTextToken;
        $adminToken = $reviewer->createToken('admin-device', ['super_admin'])->plainTextToken;
        $customer->forceFill(['remember_token' => 'old-session'])->save();
        DB::table('sessions')->insert([
            'id' => 'reviewed-recovery-session',
            'user_id' => $customer->id,
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);

        // The client generates the secret; the server never receives it at request time.
        $claimSecret = bin2hex(random_bytes(32));
        $digest = hash('sha256', $claimSecret);
        $unknown = $this->postJson('/api/v1/auth/recovery/review/request', [
            'identifier' => 'unknown.customer', 'claim_digest' => $digest,
        ])->assertStatus(202)->assertJsonPath('data.accepted', true);
        $this->assertDatabaseMissing('account_recovery_reviews', ['id' => $unknown->json('data.reference')]);
        $request = $this->postJson('/api/v1/auth/recovery/review/request', [
            'identifier' => $customer->username, 'claim_digest' => $digest,
        ])->assertStatus(202)->assertJsonPath('data.accepted', true);
        $reference = (string) $request->json('data.reference');
        $this->assertStringNotContainsString($claimSecret, (string) $request->getContent());
        $this->assertDatabaseHas('account_recovery_reviews', ['id' => $reference, 'claim_digest' => $digest, 'status' => 'PENDING']);

        $reset = ['reference' => $reference, 'token' => $claimSecret, 'new_password' => 'RecoveredPassword#2026'];
        $this->postJson('/api/v1/auth/recovery/review/reset', $reset)->assertUnprocessable();
        $decision = [
            'decision' => 'APPROVED',
            'evidence_reference' => 'CASE-2026-01',
            'current_password' => 'Administrator#2026',
            'totp_code' => $totp->computeCode($secret),
        ];
        $path = '/api/v1/admin/recovery-reviews/'.$reference;
        $this->withToken($customerToken)->postJson($path, $decision)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson($path)->assertOk()->assertJsonPath('data.user_id', $customer->id);
        $this->withToken($adminToken)->postJson($path, array_replace($decision, ['current_password' => 'wrong']))->assertUnprocessable();
        $this->withToken($adminToken)->postJson($path, $decision)->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $this->postJson('/api/v1/auth/recovery/review/reset', array_replace($reset, ['token' => str_repeat('0', 64)]))->assertUnprocessable();
        $this->postJson('/api/v1/auth/recovery/review/reset', $reset)->assertOk()->assertJsonPath('data.sessions_revoked', true);
        $this->assertTrue(Hash::check('RecoveredPassword#2026', $customer->fresh()->password));
        $this->assertNull($customer->fresh()->remember_token);
        $this->assertSame(0, $customer->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'reviewed-recovery-session']);
        $this->assertDatabaseHas('account_recovery_reviews', ['id' => $reference, 'status' => 'CONSUMED', 'reviewer_id' => $reviewer->id]);
        $this->postJson('/api/v1/auth/recovery/review/reset', $reset)->assertUnprocessable();
    }
}
