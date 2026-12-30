<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Shared privileged identity policy for normal authenticated APIs and human metrics scrapes.
 * Machine scrape tokens remain separate.
 */
final class CurrentIdentityAccessGate
{
    public function __construct(private readonly TotpMfaService $totp) {}

    public function isEnrollmentOnly(User $user): bool
    {
        return ($user->currentAccessToken()->abilities ?? []) === ['mfa:enroll'];
    }

    /** @return array{code: string, message: string}|null */
    public function violation(User $user): ?array
    {
        $requiresUsername = (bool) config('wifi_roam.require_username_transition', false);
        $enforcePrivilegedMfa = $requiresUsername || (bool) config('wifi_roam.enforce_privileged_mfa', false);

        $violation = match (true) {
            $this->isEnrollmentOnly($user) => ['code' => 'MFA_ENROLLMENT_REQUIRED', 'message' => 'Privileged account must complete MFA enrollment before accessing protected API endpoints.'],
            $enforcePrivilegedMfa && $user->requiresMfa() && ! $user->mfa_enabled => ['code' => 'MFA_ENROLLMENT_REQUIRED', 'message' => 'Sign in again to complete required MFA enrollment.'],
            $user->mfa_enabled && $this->totp->tryDecryptValidSecret($user->mfa_secret_encrypted) === null => ['code' => 'MFA_CONFIGURATION_INVALID', 'message' => 'Account requires administrative review.'],
            $requiresUsername && $user->username === null => ['code' => 'USERNAME_SETUP_REQUIRED', 'message' => 'Sign in again to complete username setup.'],
            default => null,
        };

        // Retire a presented legacy full token when policy no longer permits it.
        // Restricted enrollment tokens remain usable only for their designated endpoints.
        if ($violation !== null && ! $this->isEnrollmentOnly($user)) {
            $this->revokeStoredToken($user->currentAccessToken());
        }

        return $violation;
    }

    // Sanctum's runtime can also supply a transient session token or null.
    private function revokeStoredToken(mixed $token): void
    {
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }
}
