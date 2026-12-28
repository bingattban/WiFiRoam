<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class AccountCredentialMutationService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Atomically rotate an authenticated account's password under a users row lock.
     *
     * @return array{ok: bool, status: int, error_code?: string, error_message?: string}
     */
    public function rotatePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        ?int $preserveTokenId,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($userId, $currentPassword, $newPassword, $preserveTokenId, $request): array {
            /** @var User|null $user */
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();

            if (! $user || ! $user->isActiveAccount()) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'error_code' => 'ACCOUNT_INACTIVE',
                    'error_message' => 'Account is not active.',
                ];
            }

            if ($user->portalLayer() === null) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'error_code' => 'PORTAL_ACCESS_DISABLED',
                    'error_message' => 'Account access is disabled in this release.',
                ];
            }

            if ($preserveTokenId !== null) {
                $tokenStillValid = $user->tokens()
                    ->whereKey($preserveTokenId)
                    ->lockForUpdate()
                    ->exists();
                if (! $tokenStillValid) {
                    return [
                        'ok' => false,
                        'status' => 401,
                        'error_code' => 'UNAUTHENTICATED',
                        'error_message' => 'Current session has been revoked.',
                    ];
                }
            }

            if (! Hash::check($currentPassword, (string) $user->password)) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'error_code' => 'INVALID_CREDENTIALS',
                    'error_message' => 'Current password is incorrect.',
                ];
            }

            $this->applyPasswordMutation(
                target: $user,
                newPassword: $newPassword,
                preserveTokenId: $preserveTokenId,
            );

            $this->audit->record(
                action: 'auth.password_changed',
                actorUserId: $user->id,
                actorRole: $user->roleSlugs()[0] ?? null,
                metadata: [
                    'other_sessions_revoked' => true,
                    'recovery_tokens_revoked' => true,
                ],
                request: $request,
            );

            return [
                'ok' => true,
                'status' => 200,
            ];
        }, 3);
    }

    /**
     * Atomically verify and consume a verified-email recovery token and rotate the password.
     */
    public function resetPasswordWithVerifiedEmailToken(
        string $email,
        string $plainToken,
        string $newPassword,
        ?Request $request = null,
    ): ?User {
        return DB::transaction(function () use ($email, $plainToken, $newPassword, $request): ?User {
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

            $expectedHash = $this->recoveryHash($target, $plainToken);
            if (! hash_equals($record->token, $expectedHash)) {
                return null;
            }

            $this->applyPasswordMutation(
                target: $target,
                newPassword: $newPassword,
                preserveTokenId: null,
            );

            $this->audit->record(
                action: 'auth.recovery_completed',
                actorUserId: $target->id,
                actorRole: $target->roleSlugs()[0] ?? null,
                metadata: [
                    'email' => $email,
                    'tokens_revoked' => true,
                ],
                request: $request,
            );

            return $target;
        }, 3);
    }

    /**
     * Apply password update and revoke sessions/tokens/pending recovery state inside an active users lock.
     * Preserves MFA configuration and all account/customer history.
     */
    public function applyPasswordMutation(
        User $target,
        string $newPassword,
        ?int $preserveTokenId = null,
        ?string $consumedReviewId = null,
    ): void {
        $target->forceFill([
            'password' => $newPassword,
            'remember_token' => null,
        ])->save();

        if ($preserveTokenId !== null) {
            $target->tokens()->where('id', '!=', $preserveTokenId)->delete();
        } else {
            $target->tokens()->delete();
        }

        DB::table('sessions')->where('user_id', $target->id)->delete();

        if (is_string($target->email) && $target->email !== '') {
            DB::table('password_reset_tokens')->where('email', $target->email)->delete();
        }

        $reviewsQuery = DB::table('account_recovery_reviews')
            ->where('user_id', $target->id)
            ->whereIn('status', ['PENDING', 'APPROVED']);

        if ($consumedReviewId !== null) {
            $reviewsQuery->where('id', '!=', $consumedReviewId);
        }

        $reviewsQuery->update([
            'status' => 'REVOKED',
            'updated_at' => now('UTC'),
        ]);
    }

    public function recoveryHash(User $user, string $token): string
    {
        return hash('sha256', 'verified-email-v1:'.$user->id.':'.$user->email.':'.$token);
    }
}
