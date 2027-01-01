<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Mail\RecoverAccountPassword;
use App\Modules\Identity\Services\AccountCredentialMutationService;
use App\Modules\Identity\Services\IdentityReadiness;
use App\Modules\Identity\Services\LoginThrottleService;
use App\Modules\Identity\Services\SecureAccountMail;
use App\Modules\Identity\Services\TotpMfaService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Throwable;

final class AuthController
{
    private const MFA_ENROLLMENT_TTL_MINUTES = 15;

    // Pre-computed bcrypt hash for constant-time verification when an account does not exist (R-005).
    private const DUMMY_BCRYPT_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TotpMfaService $totp,
        private readonly AccountCredentialMutationService $credentialMutation,
        private readonly LoginThrottleService $loginThrottle,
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
        $canonicalIdentifier = $this->loginThrottle->canonicalize($email, $username);
        $clientIp = (string) ($request->ip() ?? '0.0.0.0');
        $identifierHash = $this->loginThrottle->identifierHashPrefix($canonicalIdentifier);

        // R-005: Progressive bounded backoff before DB lookup (obfuscated identifier + CGNAT-safe IP buckets).
        $retryAfter = $this->loginThrottle->retryAfterSeconds($canonicalIdentifier, $clientIp);
        if ($retryAfter > 0) {
            $this->audit->record(
                action: 'auth.login_throttled',
                actorUserId: null,
                reasonCode: 'TOO_MANY_ATTEMPTS',
                metadata: [
                    'identifier_hash' => $identifierHash,
                    'retry_after_seconds' => $retryAfter,
                ],
                request: $request,
            );

            return ApiResponse::error(
                'TOO_MANY_ATTEMPTS',
                'Too many failed sign-in attempts. Please try again later.',
                429,
                ['retry_after_seconds' => $retryAfter],
                $request,
            )->header('Retry-After', (string) $retryAfter);
        }

        // Serialize token issuance against suspension, password reset, MFA confirmation and identity changes.
        try {
            return DB::transaction(function () use ($email, $username, $newUsername, $requiresUsername, $canonicalIdentifier, $clientIp, $identifierHash, $validated, $request): JsonResponse {
                $query = $username !== null
                    ? User::query()->where('username', $username)
                    : User::query()->where('email', $email)->whereNull('username');
                /** @var User|null $user */
                $user = $query->lockForUpdate()->first();

                if ($user === null) {
                    Hash::check($validated['password'], self::DUMMY_BCRYPT_HASH);
                    $passwordValid = false;
                } else {
                    $passwordValid = Hash::check($validated['password'], $user->password);
                }

                if (! $user || ! $passwordValid) {
                    $this->loginThrottle->recordFailure($canonicalIdentifier, $clientIp);
                    $this->audit->record(
                        action: 'auth.login_failed',
                        actorUserId: $user?->id,
                        reasonCode: 'INVALID_CREDENTIALS',
                        metadata: [
                            'identifier_hash' => $identifierHash,
                            'password' => '[REDACTED]',
                        ],
                        request: $request,
                    );

                    return ApiResponse::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401, [], $request);
                }

                if ($newUsername !== null && ! $requiresUsername) {
                    return ApiResponse::error('USERNAME_TRANSITION_DISABLED', 'Username assignment is not yet enabled.', 422, [], $request);
                }

                if (! $user->isActiveAccount()) {
                    $this->loginThrottle->recordFailure($canonicalIdentifier, $clientIp);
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

                // R-002: Fail closed on missing or malformed MFA secret regardless of rollout flags.
                if ($user->mfa_enabled) {
                    $plainSecret = $this->totp->tryDecryptValidSecret($user->mfa_secret_encrypted);
                    if ($plainSecret === null) {
                        $this->audit->record(
                            action: 'auth.mfa_configuration_invalid',
                            actorUserId: $user->id,
                            actorRole: $user->roleSlugs()[0] ?? null,
                            reasonCode: 'MFA_CONFIGURATION_INVALID',
                            request: $request,
                        );

                        return ApiResponse::error('MFA_CONFIGURATION_INVALID', 'Account requires administrative review.', 403, [], $request);
                    }

                    $code = (string) ($validated['totp_code'] ?? '');
                    if ($code === '') {
                        return ApiResponse::error('MFA_REQUIRED', 'A 6-digit TOTP verification code is required.', 403, [], $request);
                    }

                    $lastUsedStep = $user->mfa_last_used_step !== null ? (int) $user->mfa_last_used_step : null;
                    $matchedStep = $this->totp->verifyAndReturnMatchedStep($plainSecret, $code, $lastUsedStep);
                    if ($matchedStep === null) {
                        $this->loginThrottle->recordFailure($canonicalIdentifier, $clientIp);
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

                    $user->forceFill(['mfa_last_used_step' => $matchedStep])->save();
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
                $this->loginThrottle->clearOnSuccess($canonicalIdentifier, $clientIp);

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
                        'capabilities' => $this->portalCapabilities($user),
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
            $hash = $this->credentialMutation->recoveryHash($user, $plainToken);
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
        $user = $this->credentialMutation->resetPasswordWithVerifiedEmailToken(
            email: $email,
            plainToken: (string) $validated['token'],
            newPassword: (string) $validated['new_password'],
            request: $request,
        );

        if ($user === null) {
            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

        return ApiResponse::ok([
            'password_reset' => true,
            'sessions_revoked' => true,
        ], 200, $request);
    }

    /**
     * Step 09.2 / R-001: Atomic authenticated password rotation with full revocation of other sessions and recovery tokens.
     */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'max:128', Password::min(12)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u', 'different:current_password'],
        ]);

        $preserveTokenId = $this->currentTokenId($user);

        $result = $this->credentialMutation->rotatePassword(
            userId: (int) $user->id,
            currentPassword: (string) $validated['current_password'],
            newPassword: (string) $validated['new_password'],
            preserveTokenId: $preserveTokenId,
            request: $request,
        );

        if (! $result['ok']) {
            return ApiResponse::error(
                (string) ($result['error_code'] ?? 'INVALID_CREDENTIALS'),
                (string) ($result['error_message'] ?? 'Password change failed.'),
                (int) $result['status'],
                [],
                $request,
            );
        }

        return ApiResponse::ok([
            'password_changed' => true,
            'other_sessions_revoked' => true,
        ], 200, $request);
    }

    public function enrollMfa(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $currentToken = $actor->currentAccessToken();
        $currentTokenId = $this->currentTokenId($actor);
        $abilities = is_array($currentToken->abilities ?? null) ? $currentToken->abilities : [];
        $isEnrollmentOnlyToken = $abilities === ['mfa:enroll'];

        return DB::transaction(function () use ($actor, $currentTokenId, $isEnrollmentOnlyToken, $request): JsonResponse {
            /** @var User|null $user */
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (! $user || ! $user->isActiveAccount() || $user->portalLayer() === null) {
                return ApiResponse::error('ACCOUNT_INACTIVE', 'Account is not active.', 403, [], $request);
            }

            if ($currentTokenId !== null && ! $user->tokens()->whereKey($currentTokenId)->lockForUpdate()->exists()) {
                return ApiResponse::error('UNAUTHENTICATED', 'Current session has been revoked.', 401, [], $request);
            }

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
            $challengeId = (string) Str::uuid();
            $expiresAt = now('UTC')->addMinutes(self::MFA_ENROLLMENT_TTL_MINUTES);

            $user->mfa_secret_encrypted = $this->totp->encryptEnrollmentChallenge(
                plainBase32Secret: $secret,
                challengeId: $challengeId,
                expiresAtUtc: $expiresAt,
                tokenId: $currentTokenId,
                restrictedToken: $isEnrollmentOnlyToken,
            );
            $user->mfa_enabled = false;
            $user->mfa_last_used_step = null;
            $user->save();

            $this->audit->record(
                action: 'auth.mfa_enrolled',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                metadata: [
                    'mfa_secret' => $secret, // Automatically redacted by SecretRedactor
                    'challenge_id' => $challengeId,
                    'challenge_expires_at_utc' => $expiresAt->toIso8601String(),
                    'restricted_token' => $isEnrollmentOnlyToken,
                ],
                request: $request,
            );

            return ApiResponse::ok([
                'provisioning_secret' => $secret,
                'mfa_enabled' => false,
                'challenge_id' => $challengeId,
                'challenge_expires_at_utc' => $expiresAt->toIso8601String(),
            ], 200, $request);
        }, 3);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'totp_code' => ['required', 'string', 'size:6'],
            'challenge_id' => ['nullable', 'uuid'],
        ]);

        $mfaThrottleId = 'mfa-confirm:user:'.$actor->id;
        $clientIp = (string) ($request->ip() ?? '0.0.0.0');
        $retryAfter = $this->loginThrottle->retryAfterUserScopedSeconds($mfaThrottleId, $clientIp);
        if ($retryAfter > 0) {
            $this->audit->record(
                action: 'auth.mfa_confirm_throttled',
                actorUserId: $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                reasonCode: 'TOO_MANY_ATTEMPTS',
                metadata: ['retry_after_seconds' => $retryAfter],
                request: $request,
            );

            return ApiResponse::error(
                'TOO_MANY_ATTEMPTS',
                'Too many failed MFA confirmation attempts. Please try again later.',
                429,
                ['retry_after_seconds' => $retryAfter],
                $request,
            )->header('Retry-After', (string) $retryAfter);
        }

        $currentToken = $actor->currentAccessToken();
        $currentTokenId = $this->currentTokenId($actor);
        $abilities = is_array($currentToken->abilities ?? null) ? $currentToken->abilities : [];
        $wasEnrollmentOnlyToken = $abilities === ['mfa:enroll'];

        /** @var array{outcome: string, response: JsonResponse} $result */
        $result = DB::transaction(function () use ($actor, $validated, $currentTokenId, $wasEnrollmentOnlyToken, $mfaThrottleId, $clientIp, $request): array {
            /** @var User|null $user */
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (! $user || ! $user->isActiveAccount() || $user->portalLayer() === null) {
                return ['outcome' => 'other', 'response' => ApiResponse::error('ACCOUNT_INACTIVE', 'Account is not active.', 403, [], $request)];
            }

            // Re-check user-scoped MFA lockout under the user row lock so concurrent requests cannot bypass the threshold.
            $lockedRetryAfter = $this->loginThrottle->retryAfterUserScopedSeconds($mfaThrottleId, $clientIp);
            if ($lockedRetryAfter > 0) {
                $this->audit->record(
                    action: 'auth.mfa_confirm_throttled',
                    actorUserId: $user->id,
                    actorRole: $user->roleSlugs()[0] ?? null,
                    reasonCode: 'TOO_MANY_ATTEMPTS',
                    metadata: ['retry_after_seconds' => $lockedRetryAfter],
                    request: $request,
                );

                return [
                    'outcome' => 'other',
                    'response' => ApiResponse::error(
                        'TOO_MANY_ATTEMPTS',
                        'Too many failed MFA confirmation attempts. Please try again later.',
                        429,
                        ['retry_after_seconds' => $lockedRetryAfter],
                        $request,
                    )->header('Retry-After', (string) $lockedRetryAfter),
                ];
            }

            if ($currentTokenId !== null && ! $user->tokens()->whereKey($currentTokenId)->lockForUpdate()->exists()) {
                return ['outcome' => 'other', 'response' => ApiResponse::error('UNAUTHENTICATED', 'Current session has been revoked.', 401, [], $request)];
            }

            if ($user->mfa_enabled) {
                return [
                    'outcome' => 'other',
                    'response' => ApiResponse::error(
                        'MFA_ALREADY_ENABLED',
                        'MFA is already active for this account.',
                        409,
                        [],
                        $request,
                    ),
                ];
            }

            if (! is_string($user->mfa_secret_encrypted) || $user->mfa_secret_encrypted === '') {
                return ['outcome' => 'other', 'response' => ApiResponse::error('MFA_NOT_ENROLLED', 'MFA enrollment must be initiated first.', 422, [], $request)];
            }

            $pending = $this->totp->decryptPendingEnrollment($user->mfa_secret_encrypted);
            if ($pending === null) {
                $this->audit->record(
                    action: 'auth.mfa_configuration_invalid',
                    actorUserId: $user->id,
                    actorRole: $user->roleSlugs()[0] ?? null,
                    reasonCode: 'MFA_CONFIGURATION_INVALID',
                    request: $request,
                );

                return ['outcome' => 'other', 'response' => ApiResponse::error('MFA_CONFIGURATION_INVALID', 'MFA enrollment secret is invalid; initiate enrollment again.', 422, [], $request)];
            }

            if ($pending['expires_at_utc'] !== null && $pending['expires_at_utc']->isPast()) {
                return ['outcome' => 'other', 'response' => ApiResponse::error('MFA_CHALLENGE_EXPIRED', 'MFA enrollment challenge has expired; initiate enrollment again.', 422, [], $request)];
            }

            if ($pending['token_id'] !== null && $currentTokenId !== null && $pending['token_id'] !== $currentTokenId) {
                return ['outcome' => 'other', 'response' => ApiResponse::error('MFA_CHALLENGE_MISMATCH', 'MFA enrollment challenge is bound to a different session.', 422, [], $request)];
            }

            if (isset($validated['challenge_id']) && ($pending['challenge_id'] === null || ! hash_equals($pending['challenge_id'], (string) $validated['challenge_id']))) {
                return ['outcome' => 'other', 'response' => ApiResponse::error('MFA_CHALLENGE_MISMATCH', 'MFA enrollment challenge does not match the active secret version.', 422, [], $request)];
            }

            if (! $this->totp->verify($pending['secret'], (string) $validated['totp_code'])) {
                $this->audit->record(
                    action: 'auth.mfa_confirm_failed',
                    actorUserId: $user->id,
                    actorRole: $user->roleSlugs()[0] ?? null,
                    reasonCode: 'INVALID_MFA_CODE',
                    metadata: ['challenge_id' => $pending['challenge_id']],
                    request: $request,
                );

                return ['outcome' => 'invalid_code', 'response' => ApiResponse::error('INVALID_MFA_CODE', 'Invalid TOTP verification code.', 422, [], $request)];
            }

            $user->forceFill([
                'mfa_secret_encrypted' => $this->totp->encryptSecret($pending['secret']),
                'mfa_enabled' => true,
                'remember_token' => null,
            ])->save();

            DB::table('sessions')->where('user_id', $user->id)->delete();

            // Revoke all other active sessions on MFA enablement; if enrolled using a restricted
            // mfa:enroll token, revoke that restricted token as well so a fresh MFA-verified login is required.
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
                    'challenge_id' => $pending['challenge_id'],
                ],
                request: $request,
            );

            return [
                'outcome' => 'confirmed',
                'response' => ApiResponse::ok([
                    'mfa_enabled' => true,
                    'other_sessions_revoked' => true,
                    'relogin_required' => $wasEnrollmentOnlyToken,
                ], 200, $request),
            ];
        }, 3);

        // Apply cache-backed throttle mutations once after transaction completion so deadlock retries
        // cannot double-count failures and a cache outage cannot roll back a valid MFA confirmation.
        if ($result['outcome'] === 'invalid_code') {
            $this->loginThrottle->recordUserScopedFailure($mfaThrottleId, $clientIp);
        } elseif ($result['outcome'] === 'confirmed') {
            try {
                $this->loginThrottle->clearOnSuccess($mfaThrottleId, $clientIp);
            } catch (Throwable) {
                // Best-effort throttle cleanup after MFA persistence has committed.
            }
        }

        return $result['response'];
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
            'capabilities' => $this->portalCapabilities($user),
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

    /** @return array<string, bool> */
    private function portalCapabilities(User $user): array
    {
        return [
            'finance_access' => $user->canManageFinance(),
            'settlement_payment_execute' => $user->canExecuteSettlementPayments(),
            'monitoring_access' => $user->canReadMonitoringDiagnostics(),
            'monitoring_metrics' => $user->canReadOperationsMetrics(),
            'monitoring_backups' => $user->canManageBackups(),
        ];
    }

    private function currentTokenId(User $user): ?int
    {
        $token = $user->currentAccessToken();
        $key = $token->id ?? null;

        return $key !== null ? (int) $key : null;
    }
}
