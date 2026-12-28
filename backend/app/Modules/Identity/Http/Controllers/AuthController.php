<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Mail\RecoverAccountPassword;
use App\Modules\Identity\Services\IdentityReadiness;
use App\Modules\Identity\Services\SecureAccountMail;
use App\Modules\Identity\Services\TotpMfaService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Throwable;

final class AuthController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TotpMfaService $totp,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required_without:username', 'prohibits:username', 'email'],
            'username' => ['required_without:email', 'prohibits:email,new_username', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/'],
            'new_username' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/'],
            'password' => ['required', 'string'],
            'totp_code' => ['nullable', 'string', 'size:6'],
        ]);

        $email = isset($validated['email']) ? strtolower(trim((string) $validated['email'])) : null;
        $username = isset($validated['username']) ? strtolower((string) $validated['username']) : null;
        $newUsername = isset($validated['new_username']) ? strtolower((string) $validated['new_username']) : null;
        $requiresUsername = (bool) config('wifi_roam.require_username_transition', false);

        // Serialize token issuance against suspension, password reset and identity changes.
        try {
            return DB::transaction(function () use ($email, $username, $newUsername, $requiresUsername, $validated, $request): JsonResponse {
                $query = $username !== null
                    ? User::query()->where('username', $username)
                    : User::query()->where('email', $email)->whereNull('username');
                /** @var User|null $user */
                $user = $newUsername !== null ? $query->lockForUpdate()->first() : $query->sharedLock()->first();

                if (! $user || ! Hash::check($validated['password'], $user->password)) {
                    $this->audit->record(
                        action: 'auth.login_failed',
                        actorUserId: $user?->id,
                        reasonCode: 'INVALID_CREDENTIALS',
                        metadata: [
                            'identifier' => $email ?? $username,
                            'password' => $validated['password'], // Automatically redacted by SecretRedactor
                        ],
                        request: $request,
                    );

                    return ApiResponse::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401, [], $request);
                }

                if ($newUsername !== null && ! $requiresUsername) {
                    return ApiResponse::error('USERNAME_TRANSITION_DISABLED', 'Username assignment is not yet enabled.', 422, [], $request);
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

                if ($requiresUsername && $user->mfa_enabled && (! is_string($user->mfa_secret_encrypted) || $user->mfa_secret_encrypted === '')) {
                    return ApiResponse::error('MFA_CONFIGURATION_INVALID', 'Account requires administrative review.', 403, [], $request);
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
                $enforcePrivilegedMfa = $requiresUsername || (bool) config('wifi_roam.enforce_privileged_mfa', false);

                // A legacy login may enroll MFA first, but never receives a full token before migration.
                if ($requiresUsername && $user->username === null && ! ($enforcePrivilegedMfa && $mfaEnrollmentRequired)) {
                    if ($newUsername === null) {
                        return ApiResponse::error('USERNAME_SETUP_REQUIRED', 'Choose a unique username to complete sign-in.', 422, [], $request);
                    }
                    if (User::query()->where('username', $newUsername)->exists()) {
                        return ApiResponse::error('USERNAME_ALREADY_IN_USE', 'Choose another username.', 422, [], $request);
                    }
                    $user->forceFill(['username' => $newUsername, 'remember_token' => null])->save();
                    $user->tokens()->delete();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                    DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                    $this->audit->record(
                        action: 'auth.username_assigned',
                        actorUserId: $user->id,
                        targetType: 'user',
                        targetId: (string) $user->id,
                        request: $request,
                    );
                }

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
                        'email' => $user->email,
                        'username' => $user->username,
                        'roles' => $user->roleSlugs(),
                        'portal_layer' => $user->portalLayer(),
                        'partner_ids' => $user->authorizedPartnerIds(),
                        'mfa_enabled' => $user->mfa_enabled,
                        'requires_mfa' => $requiresMfa,
                        'identity_readiness' => IdentityReadiness::state($user),
                    ],
                ], 200, $request);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($newUsername !== null && User::query()->where('username', $newUsername)->exists()) {
                return ApiResponse::error('USERNAME_ALREADY_IN_USE', 'Choose another username.', 422, [], $request);
            }

            throw $exception;
        }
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
        $ttlMinutes = max(5, (int) config('wifi_roam.password_recovery_ttl_minutes', 60));
        $plainToken = bin2hex(random_bytes(32));
        $delivery = DB::transaction(function () use ($email, $plainToken, $request): ?array {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if (! $user || ! $user->isActiveAccount() || $user->portalLayer() === null
                || $user->email_verified_at === null || ! SecureAccountMail::configured()) {
                $this->audit->record('auth.recovery_requested_ignored', actorUserId: $user?->id, request: $request);

                return null;
            }

            // A new request must not continuously invalidate a recently issued code.
            $record = DB::table('password_reset_tokens')->where('email', $email)->lockForUpdate()->first();
            if ($record && $record->created_at && Carbon::parse((string) $record->created_at, 'UTC')->addMinute()->isFuture()) {
                return null;
            }

            // Bind the digest to the account and channel. Pre-upgrade (undelivered)
            // digests are intentionally incompatible with this recovery protocol.
            $hash = $this->recoveryHash($user, $plainToken);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                ['token' => $hash, 'created_at' => now('UTC')],
            );
            $this->audit->record('auth.recovery_requested', actorUserId: $user->id, request: $request);

            return ['user_id' => $user->id, 'hash' => $hash];
        }, 3);

        if ($delivery !== null) {
            try {
                Mail::mailer('smtp')->to($email)->send(new RecoverAccountPassword($plainToken, $ttlMinutes));
            } catch (Throwable) {
                // Never expose provider exceptions or secrets, and never delete a newer request.
                DB::table('password_reset_tokens')->where('email', $email)->where('token', $delivery['hash'])->delete();
                $this->audit->record('auth.recovery_delivery_failed', actorUserId: $delivery['user_id'], request: $request);
            }
        }

        // Anti-enumeration response: identical regardless of whether email exists or is active.
        return ApiResponse::ok([
            'accepted' => true,
            'ttl_minutes' => $ttlMinutes,
        ], 202, $request);
    }

    /**
     * Step 09.2: Complete verified email recovery and revoke active sessions.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'new_password' => ['required', 'string', 'max:128', Password::min(12)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        // Lock the token from validation through consumption. A concurrent
        // recovery cannot reuse an already consumed token or delete a newer token.
        $user = DB::transaction(function () use ($email, $validated): ?User {
            /** @var User|null $target */
            $target = User::query()->where('email', $email)->lockForUpdate()->first();
            if (! $target || ! $target->isActiveAccount() || $target->portalLayer() === null || $target->email_verified_at === null) {
                return null;
            }

            $record = DB::table('password_reset_tokens')->where('email', $email)->lockForUpdate()->first();
            if (! $record || ! is_string($record->token)) {
                return null;
            }

            $ttlMinutes = max(5, (int) config('wifi_roam.password_recovery_ttl_minutes', 60));
            $createdAt = $record->created_at ? Carbon::parse((string) $record->created_at, 'UTC') : null;
            if (! $createdAt || $createdAt->copy()->addMinutes($ttlMinutes)->isPast()) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return null;
            }

            $expectedHash = $this->recoveryHash($target, (string) $validated['token']);
            if (! hash_equals($record->token, $expectedHash)) {
                return null;
            }

            $target->password = (string) $validated['new_password'];
            $target->remember_token = null;
            $target->save();
            $target->tokens()->delete();
            DB::table('sessions')->where('user_id', $target->id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return $target;
        }, 3);

        if ($user === null) {
            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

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

    private function recoveryHash(User $user, string $token): string
    {
        return hash('sha256', 'verified-email-v1:'.$user->id.':'.$user->email.':'.$token);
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
            'new_password' => ['required', 'string', 'max:128', Password::min(12)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u', 'different:current_password'],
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
        if ($user->mfa_enabled) {
            $this->audit->record(
                action: 'auth.mfa_reenroll_blocked',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                reasonCode: 'MFA_ALREADY_ENABLED',
                request: $request,
            );

            return ApiResponse::error(
                'MFA_ALREADY_ENABLED',
                'MFA is already active for this account and cannot be overwritten without verified rotation.',
                409,
                [],
                $request,
            );
        }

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

        // Revoke all other active sessions on MFA enablement; if enrolled using a restricted
        // mfa:enroll token, revoke that restricted token as well so a fresh MFA-verified login is required.
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken->id ?? null;
        $abilities = $currentToken->abilities ?? [];
        $wasEnrollmentOnlyToken = $abilities === ['mfa:enroll'];

        if ($currentTokenId !== null && ! $wasEnrollmentOnlyToken) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        } else {
            $user->tokens()->delete();
        }

        $this->audit->record(
            action: 'auth.mfa_enabled',
            actorUserId: $user->id,
            actorRole: $user->roleSlugs()[0] ?? null,
            metadata: [
                'other_sessions_revoked' => true,
                'relogin_required' => $wasEnrollmentOnlyToken,
            ],
            request: $request,
        );

        return ApiResponse::ok([
            'mfa_enabled' => true,
            'other_sessions_revoked' => true,
            'relogin_required' => $wasEnrollmentOnlyToken,
        ], 200, $request);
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
            'username' => $user->username,
            'roles' => $user->roleSlugs(),
            'portal_layer' => $user->portalLayer(),
            'partner_ids' => $user->authorizedPartnerIds(),
            'mfa_enabled' => $user->mfa_enabled,
            'requires_mfa' => $requiresMfa,
            'identity_readiness' => IdentityReadiness::state($user),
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
}
