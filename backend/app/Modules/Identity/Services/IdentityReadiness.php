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
