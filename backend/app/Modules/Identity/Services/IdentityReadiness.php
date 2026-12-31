<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class IdentityReadiness
{
    public static function enforced(): bool
    {
        return config('wifi_roam.require_identity_readiness', false) === true;
    }

    public static function usernameTransitionEnforced(): bool
    {
        return config('wifi_roam.require_username_transition', false) === true;
    }

    /**
     * Read-only staged rollout checklist (R-004 / GAP-002).
     * Does not activate production gates automatically; External Qualification remains mandatory.
     *
     * @return array{
     *   username_transition_enabled: bool,
     *   identity_readiness_enabled: bool,
     *   smtp_encrypted_configured: bool,
     *   external_smtp_delivery_qualified: bool,
     *   owner_rollout_authorization_required: bool,
     *   published_legal_version_id: ?int,
     *   legacy_users_without_username_count: int,
     *   legacy_customers_missing_phone_count: int,
     *   reserved_duplicate_phone_conflicts_count: int,
     *   users_with_unverified_email_count: int,
     *   users_missing_current_legal_consent_count: ?int,
     *   ready_for_production_activation: bool
     * }
     */
    public static function rolloutChecklist(): array
    {
        $smtpConfigured = SecureAccountMail::configured();
        $legalVersionId = self::currentLegalVersionId();
        $legacyWithoutUsername = (int) DB::table('users')
            ->whereNull('username')
            ->count();
        $legacyCustomersMissingPhone = (int) DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('u.status', 'ACTIVE')
            ->whereIn('r.slug', User::CUSTOMER_ROLES)
            ->whereNull('u.phone_normalized')
            ->distinct()
            ->count('u.id');
        $reservedDuplicatePhones = (int) DB::table('account_phone_claims')
            ->whereNull('user_id')
            ->count();
        $usersWithUnverifiedEmail = (int) DB::table('users')
            ->where('status', 'ACTIVE')
            ->whereNotNull('email')
            ->whereNull('email_verified_at')
            ->count();
        $usersMissingLegalConsent = null;
        if ($legalVersionId !== null) {
            $usersMissingLegalConsent = (int) DB::table('users as u')
                ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
                ->join('roles as r', 'r.id', '=', 'ru.role_id')
                ->where('u.status', 'ACTIVE')
                ->whereIn('r.slug', array_merge(User::CUSTOMER_ROLES, User::PARTNER_ROLES))
                ->whereNotExists(function ($q) use ($legalVersionId): void {
                    $q->selectRaw('1')
                        ->from('user_legal_acceptances as ula')
                        ->whereColumn('ula.user_id', 'u.id')
                        ->where('ula.legal_version_id', $legalVersionId);
                })
                ->distinct()
                ->count('u.id');
        }

        return [
            'username_transition_enabled' => self::usernameTransitionEnforced(),
            'identity_readiness_enabled' => self::enforced(),
            'smtp_encrypted_configured' => $smtpConfigured,
            'external_smtp_delivery_qualified' => false,
            'owner_rollout_authorization_required' => true,
            'published_legal_version_id' => $legalVersionId,
            'legacy_users_without_username_count' => $legacyWithoutUsername,
            'legacy_customers_missing_phone_count' => $legacyCustomersMissingPhone,
            'reserved_duplicate_phone_conflicts_count' => $reservedDuplicatePhones,
            'users_with_unverified_email_count' => $usersWithUnverifiedEmail,
            'users_missing_current_legal_consent_count' => $usersMissingLegalConsent,
            'ready_for_production_activation' => $smtpConfigured && $legalVersionId !== null && $reservedDuplicatePhones === 0,
        ];
    }

    public static function currentLegalVersionId(): ?int
    {
        $id = DB::table('public_legal_versions')->whereNotNull('published_at')
            ->orderByDesc('published_at')->orderByDesc('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array{enforced: bool, email_required: bool, terms_required: bool, terms_version_id: ?int} */
    public static function state(User $user): array
    {
        if (! self::enforced()) {
            return ['enforced' => false, 'email_required' => false, 'terms_required' => false, 'terms_version_id' => null];
        }

        $termsApply = in_array($user->portalLayer(), ['CUSTOMER', 'PARTNER_READ_ONLY'], true);
        $current = $termsApply ? self::currentLegalVersionId() : null;
        $accepted = $current !== null && DB::table('user_legal_acceptances')
            ->where('user_id', $user->id)->where('legal_version_id', $current)->exists();

        return [
            'enforced' => true,
            'email_required' => $user->email !== null && $user->email_verified_at === null,
            'terms_required' => $termsApply && ! $accepted,
            'terms_version_id' => $current,
        ];
    }

    // Called inside the account creation or acceptance transaction.
    public static function acceptCurrent(User $user, int $versionId): bool
    {
        if (self::currentLegalVersionId() !== $versionId) {
            return false;
        }

        DB::table('user_legal_acceptances')->insertOrIgnore([
            'user_id' => $user->id,
            'legal_version_id' => $versionId,
            'accepted_at' => now('UTC'),
        ]);

        return DB::table('user_legal_acceptances')->where('user_id', $user->id)
            ->where('legal_version_id', $versionId)->exists();
    }
}
