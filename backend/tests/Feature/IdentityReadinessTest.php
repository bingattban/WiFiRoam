<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Mail\VerifyAccountEmail;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class IdentityReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_gates_unverified_email_and_requires_reacceptance_of_current_terms(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'wifi_roam.require_identity_readiness' => true,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'noreply@example.test',
        ]);
        Mail::fake();
        $publisher = User::factory()->create();
        $version = $this->publishFixture((int) $publisher->id, 'v1');
        $input = [
            'name' => 'Identity Customer',
            'username' => 'identity.customer',
            'email' => 'customer@example.test',
            'phone' => '770000123',
            'password' => 'CustomerPassword#2026',
            'password_confirmation' => 'CustomerPassword#2026',
        ];

        $this->getJson('/api/v1/public/legal')->assertOk()->assertJsonPath('data.identity_gate_enabled', true);
        $this->postJson('/api/v1/auth/customer/register', $input)->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['username' => 'identity.customer']);
        $registration = $this->postJson('/api/v1/auth/customer/register', $input + [
            'terms_version_id' => $version,
            'accepted_terms' => true,
        ])->assertCreated()->assertJsonPath('data.user.identity_readiness.email_required', true);
        $userId = (int) $registration->json('data.user.id');
        $this->assertDatabaseHas('user_legal_acceptances', ['user_id' => $userId, 'legal_version_id' => $version]);
        $this->withToken((string) $registration->json('data.token'));
        $this->getJson('/api/v1/customer/wallet')->assertForbidden()->assertJsonPath('error.code', 'IDENTITY_READINESS_REQUIRED');
        $this->postJson('/api/v1/auth/email/verification/request')->assertAccepted();
        $code = '';
        Mail::assertSent(VerifyAccountEmail::class, function (VerifyAccountEmail $mail) use (&$code): bool {
            $code = $mail->verificationToken;

            return $mail->hasTo('customer@example.test');
        });
        $this->postJson('/api/v1/auth/email/verification/confirm', ['token' => $code])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/customer/wallet')->assertOk();

        $nextVersion = $this->publishFixture((int) $publisher->id, 'v2');
        $this->getJson('/api/v1/customer/wallet')->assertForbidden()->assertJsonPath('error.code', 'IDENTITY_READINESS_REQUIRED');
        $this->postJson('/api/v1/auth/legal/accept', ['terms_version_id' => $version, 'accepted_terms' => true])->assertConflict();
        $this->postJson('/api/v1/auth/legal/accept', ['terms_version_id' => $nextVersion, 'accepted_terms' => true])->assertOk();
        $this->getJson('/api/v1/customer/wallet')->assertOk();
        $this->assertDatabaseHas('user_legal_acceptances', ['user_id' => $userId, 'legal_version_id' => $version]);
        $this->assertDatabaseHas('user_legal_acceptances', ['user_id' => $userId, 'legal_version_id' => $nextVersion]);

        $withoutEmail = array_replace($input, [
            'name' => 'No Email Customer',
            'username' => 'identity.noemail',
            'email' => null,
            'phone' => '770000124',
            'terms_version_id' => $nextVersion,
            'accepted_terms' => true,
        ]);
        $this->postJson('/api/v1/auth/customer/register', $withoutEmail)
            ->assertCreated()->assertJsonPath('data.user.identity_readiness.email_required', false)
            ->assertJsonPath('data.user.identity_readiness.terms_required', false);
    }

    private function publishFixture(int $publisher, string $version): int
    {
        return (int) DB::table('public_legal_versions')->insertGetId([
            'version' => $version,
            'terms_ar' => 'شروط اختبار',
            'terms_en' => 'Test terms',
            'privacy_ar' => 'خصوصية اختبار',
            'privacy_en' => 'Test privacy',
            'created_by' => $publisher,
            'published_by' => $publisher,
            'published_at' => now('UTC'),
            'approval_reference' => 'TEST-FIXTURE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }
}
