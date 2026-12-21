<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\TotpMfaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

final class AuthController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TotpMfaService $totp,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'string', 'max:160'],
            'username' => ['nullable', 'string', 'max:64'],
            'password' => ['required', 'string'],
            'totp_code' => ['nullable', 'string', 'size:6'],
        ]);

        $identifier = trim((string) ($validated['login'] ?? $validated['email'] ?? $validated['username'] ?? ''));
        if ($identifier === '') {
            return ApiResponse::error('VALIDATION_ERROR', 'Email or username is required.', 422, [], $request);
        }

        /** @var User|null $user */
        $user = User::query()
            ->where('email', $identifier)
            ->orWhere('username', strtolower($identifier))
            ->first();

        if (! $user && Schema::hasTable('partner_registration_requests')) {
            $pending = DB::table('partner_registration_requests')
                ->where(static function ($q) use ($identifier): void {
                    $q->where('username', strtolower($identifier))
                        ->orWhere('email', strtolower($identifier));
                })
                ->first();
            if ($pending && Hash::check($validated['password'], (string) $pending->password_hash)) {
                if ($pending->status === 'PENDING_EMAIL_VERIFICATION') {
                    return ApiResponse::error('EMAIL_VERIFICATION_REQUIRED', 'Please complete email verification first.', 403, [], $request);
                }
                if ($pending->status === 'PENDING_ADMIN_APPROVAL') {
                    return ApiResponse::error('ACCOUNT_PENDING_ADMIN_APPROVAL', 'Your network registration is awaiting administrator approval.', 403, [], $request);
                }
                if ($pending->status === 'REJECTED') {
                    return ApiResponse::error('REGISTRATION_REJECTED', 'Your network registration request was declined by administration.', 403, [], $request);
                }
            }
        }

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            $this->audit->record(
                action: 'auth.login_failed',
                actorUserId: $user?->id,
                reasonCode: 'INVALID_CREDENTIALS',
                metadata: [
                    'login' => $identifier,
                    'password' => $validated['password'], // Automatically redacted by SecretRedactor
                ],
                request: $request,
            );

            return ApiResponse::error('INVALID_CREDENTIALS', 'Invalid username/email or password.', 401, [], $request);
        }

        if (! $user->isActiveAccount()) {
            $this->audit->record(
                action: 'auth.login_blocked_inactive',
                actorUserId: $user->id,
                reasonCode: 'ACCOUNT_INACTIVE',
                metadata: ['status' => $user->status],
                request: $request,
            );

            return ApiResponse::error('ACCOUNT_INACTIVE', 'Account is not active.', 403, [], $request);
        }

        if ($user->portalLayer() === null) {
            return ApiResponse::error('PORTAL_ACCESS_DISABLED', 'Account access is disabled in this release.', 403, [], $request);
        }

        if ($user->mfa_enabled && is_string($user->mfa_secret_encrypted) && $user->mfa_secret_encrypted !== '') {
            $code = (string) ($validated['totp_code'] ?? '');
            if ($code === '') {
                return ApiResponse::error('MFA_REQUIRED', 'A 6-digit TOTP verification code is required.', 403, [], $request);
            }

            $plainSecret = $this->totp->decryptSecret($user->mfa_secret_encrypted);
            if (! $this->totp->verify($plainSecret, $code)) {
                $this->audit->record(
                    action: 'auth.mfa_failed',
                    actorUserId: $user->id,
                    actorRole: $user->roleSlugs()[0] ?? null,
                    reasonCode: 'INVALID_MFA_CODE',
                    metadata: ['mfa_secret' => $plainSecret], // Automatically redacted by SecretRedactor
                    request: $request,
                );

                return ApiResponse::error('INVALID_MFA_CODE', 'Invalid TOTP verification code.', 401, [], $request);
            }
        }

        $requiresMfa = $user->requiresMfa();
        $mfaEnrollmentRequired = $requiresMfa && ! $user->mfa_enabled;
        $enforcePrivilegedMfa = (bool) config('wifi_roam.enforce_privileged_mfa', false);

        if ($enforcePrivilegedMfa && $mfaEnrollmentRequired) {
            $abilities = ['mfa:enroll'];
            $expiresAt = now('UTC')->addMinutes(30);
        } else {
            $abilities = $user->roleSlugs() !== [] ? $user->roleSlugs() : ['basic'];
            $expiresAt = now('UTC')->addHours(12);
        }

        $token = $user->createToken('wifi-roam-api', $abilities, $expiresAt)->plainTextToken;

        $this->audit->record(
            action: 'auth.login_succeeded',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            metadata: [
                'email' => $user->email,
                'mfa_verified' => $user->mfa_enabled,
                'mfa_enrollment_required' => $mfaEnrollmentRequired,
            ],
            request: $request,
        );

        return ApiResponse::ok([
            'token' => $token,
            'expires_at_utc' => $expiresAt->toIso8601String(),
            'mfa_enrollment_required' => $mfaEnrollmentRequired,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'roles' => $user->roleSlugs(),
                'portal_layer' => $user->portalLayer(),
                'partner_ids' => $user->authorizedPartnerIds(),
                'mfa_enabled' => $user->mfa_enabled,
                'requires_mfa' => $requiresMfa,
            ],
        ], 200, $request);
    }

    /**
     * Step 09.2: Request web account password recovery without enumerating accounts or logging raw tokens.
     */
    public function requestRecovery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();

        if ($user && $user->isActiveAccount() && $user->portalLayer() !== null) {
            $plainToken = bin2hex(random_bytes(32));
            $hashedToken = hash('sha256', $plainToken);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                [
                    'token' => $hashedToken,
                    'created_at' => now('UTC'),
                ],
            );

            $this->audit->record(
                action: 'auth.recovery_requested',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                metadata: [
                    'email' => $email,
                    'recovery_token' => $plainToken, // Automatically redacted by SecretRedactor
                ],
                request: $request,
            );
        } else {
            $this->audit->record(
                action: 'auth.recovery_requested_ignored',
                actorUserId: $user?->id,
                reasonCode: $user ? 'ACCOUNT_INACTIVE' : 'ACCOUNT_NOT_FOUND',
                metadata: ['email' => $email],
                request: $request,
            );
        }

        // Anti-enumeration response: identical regardless of whether email exists or is active.
        return ApiResponse::ok([
            'accepted' => true,
            'ttl_minutes' => (int) config('wifi_roam.password_recovery_ttl_minutes', 60),
        ], 202, $request);
    }

    /**
     * Step 09.2: Complete web account password recovery and revoke all active API tokens.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string', 'min:32', 'max:256'],
            'new_password' => ['required', 'string', 'min:12', 'max:128'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $record || ! is_string($record->token)) {
            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

        $ttlMinutes = max(5, (int) config('wifi_roam.password_recovery_ttl_minutes', 60));
        $createdAt = $record->created_at ? Carbon::parse((string) $record->created_at, 'UTC') : null;
        if (! $createdAt || $createdAt->copy()->addMinutes($ttlMinutes)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

        $expectedHash = hash('sha256', (string) $validated['token']);
        if (! hash_equals($record->token, $expectedHash)) {
            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();
        if (! $user || ! $user->isActiveAccount() || $user->portalLayer() === null) {
            return ApiResponse::error('ACCOUNT_INACTIVE', 'Account is not active.', 403, [], $request);
        }

        DB::transaction(function () use ($user, $email, $validated): void {
            $user->password = (string) $validated['new_password'];
            $user->save();
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        });

        $this->audit->record(
            action: 'auth.recovery_completed',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            metadata: [
                'email' => $email,
                'tokens_revoked' => true,
            ],
            request: $request,
        );

        return ApiResponse::ok([
            'password_reset' => true,
            'sessions_revoked' => true,
        ], 200, $request);
    }

    /**
     * Step 09.2: Authenticated password rotation with automatic revocation of other sessions.
     */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:12', 'max:128', 'different:current_password'],
        ]);

        if (! Hash::check((string) $validated['current_password'], $user->password)) {
            return ApiResponse::error('INVALID_CREDENTIALS', 'Current password is incorrect.', 422, [], $request);
        }

        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken->getKey();

        DB::transaction(function () use ($user, $validated, $currentTokenId): void {
            $user->password = (string) $validated['new_password'];
            $user->save();
            if ($currentTokenId !== null) {
                $user->tokens()->where('id', '!=', $currentTokenId)->delete();
            }
        });

        $this->audit->record(
            action: 'auth.password_changed',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            request: $request,
        );

        return ApiResponse::ok([
            'password_changed' => true,
            'other_sessions_revoked' => true,
        ], 200, $request);
    }

    public function enrollMfa(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $secret = $this->totp->generateSecret();
        $user->mfa_secret_encrypted = $this->totp->encryptSecret($secret);
        $user->mfa_enabled = false;
        $user->save();

        $this->audit->record(
            action: 'auth.mfa_enrolled',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            metadata: ['mfa_secret' => $secret], // Automatically redacted by SecretRedactor
            request: $request,
        );

        return ApiResponse::ok([
            'provisioning_secret' => $secret,
            'mfa_enabled' => false,
        ], 200, $request);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'totp_code' => ['required', 'string', 'size:6'],
        ]);

        if (! is_string($user->mfa_secret_encrypted) || $user->mfa_secret_encrypted === '') {
            return ApiResponse::error('MFA_NOT_ENROLLED', 'MFA enrollment must be initiated first.', 422, [], $request);
        }

        $plainSecret = $this->totp->decryptSecret($user->mfa_secret_encrypted);
        if (! $this->totp->verify($plainSecret, $validated['totp_code'])) {
            return ApiResponse::error('INVALID_MFA_CODE', 'Invalid TOTP verification code.', 422, [], $request);
        }

        $user->mfa_enabled = true;
        $user->save();

        $this->audit->record(
            action: 'auth.mfa_enabled',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            request: $request,
        );

        return ApiResponse::ok(['mfa_enabled' => true], 200, $request);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requiresMfa = $user->requiresMfa();

        return ApiResponse::ok([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->roleSlugs(),
            'portal_layer' => $user->portalLayer(),
            'partner_ids' => $user->authorizedPartnerIds(),
            'mfa_enabled' => $user->mfa_enabled,
            'requires_mfa' => $requiresMfa,
            'mfa_enrollment_required' => $requiresMfa && ! $user->mfa_enabled,
        ], 200, $request);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->currentAccessToken()->delete();

        $this->audit->record(
            action: 'auth.logout',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            request: $request,
        );

        return ApiResponse::ok(['logged_out' => true], 200, $request);
    }

    public function listSessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn ($token): array => [
                'id' => (int) $token->id,
                'name' => (string) $token->name,
                'abilities' => is_array($token->abilities) ? $token->abilities : [],
                'last_used_at_utc' => $token->last_used_at?->toIso8601String(),
                'expires_at_utc' => $token->expires_at?->toIso8601String(),
                'created_at_utc' => $token->created_at?->toIso8601String(),
                'is_current' => $currentTokenId !== null && (int) $token->id === (int) $currentTokenId,
            ])
            ->values()
            ->all();

        return ApiResponse::ok(['sessions' => $sessions], 200, $request);
    }

    public function revokeSession(Request $request, int $tokenId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $deleted = $user->tokens()->where('id', $tokenId)->delete();

        if ($deleted === 0) {
            return ApiResponse::error('SESSION_NOT_FOUND', 'Active session token not found for this account.', 404, [], $request);
        }

        $this->audit->record(
            action: 'auth.session_revoked',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            targetType: 'personal_access_token',
            targetId: (string) $tokenId,
            request: $request,
        );

        return ApiResponse::ok(['revoked' => true, 'token_id' => $tokenId], 200, $request);
    }
}
