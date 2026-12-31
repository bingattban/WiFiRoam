<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\AccountCredentialMutationService;
use App\Modules\Identity\Services\TotpMfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class AdministrativeRecoveryController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TotpMfaService $totp,
        private readonly AccountCredentialMutationService $credentialMutation,
    ) {}

    public function requestReview(Request $request): JsonResponse
    {
        $input = $request->validate([
            'identifier' => ['required', 'string', 'max:190'],
            'claim_digest' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        $identifier = strtolower(trim((string) $input['identifier']));
        $reference = (string) Str::uuid();

        DB::transaction(function () use ($identifier, $reference, $input, $request): void {
            $user = User::query()->where(str_contains($identifier, '@') ? 'email' : 'username', $identifier)
                ->lockForUpdate()->first();
            if (! $user || ! $this->eligible($user)) {
                return;
            }
            if (DB::table('account_recovery_reviews')->where('user_id', $user->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])->where('expires_at', '>', now('UTC'))->count() >= 3) {
                return;
            }
            DB::table('account_recovery_reviews')->insert([
                'id' => $reference,
                'user_id' => $user->id,
                'claim_digest' => $input['claim_digest'],
                'identity_digest' => $this->identityDigest($user),
                'status' => 'PENDING',
                'expires_at' => now('UTC')->addDay(),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record('auth.administrative_recovery_requested', targetType: 'account_recovery_review', targetId: $reference, request: $request);
        }, 3);

        // Identical response shape for unknown, inactive, verified and eligible accounts.
        return ApiResponse::ok(['accepted' => true, 'reference' => $reference], 202, $request);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin') || ! $actor->mfa_enabled) {
            return ApiResponse::error('FORBIDDEN', 'MFA-enabled super administrator required.', 403, [], $request);
        }
        $row = DB::table('account_recovery_reviews')->where('id', $reference)->first();
        $target = $row ? User::query()->find($row->user_id) : null;
        if (! $row || ! $target) {
            return ApiResponse::error('NOT_FOUND', 'Review not found.', 404, [], $request);
        }

        return ApiResponse::ok([
            'reference' => $reference,
            'user_id' => $target->id,
            'name' => $target->name,
            'username' => $target->username,
            'status' => $row->status,
            'expires_at' => $row->expires_at,
        ], 200, $request);
    }

    public function review(Request $request, string $reference): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin') || ! $actor->mfa_enabled) {
            return ApiResponse::error('FORBIDDEN', 'MFA-enabled super administrator required.', 403, [], $request);
        }
        $input = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'evidence_reference' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._:\/-]+\z/'],
            'current_password' => ['required', 'string', 'max:128'],
            'totp_code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);
        $success = DB::transaction(function () use ($actor, $reference, $input, $request): bool {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $reviewerSecret = $reviewer ? $this->totp->tryDecryptValidSecret($reviewer->mfa_secret_encrypted) : null;
            $lastUsedStep = $reviewer && $reviewer->mfa_last_used_step !== null ? (int) $reviewer->mfa_last_used_step : null;
            $matchedStep = $reviewerSecret !== null
                ? $this->totp->verifyAndReturnMatchedStep($reviewerSecret, (string) $input['totp_code'], $lastUsedStep)
                : null;
            if (! $reviewer || ! $reviewer->isActiveAccount() || ! $reviewer->hasRole('super_admin')
                || ! $reviewer->mfa_enabled || $reviewerSecret === null
                || ! Hash::check((string) $input['current_password'], $reviewer->password)
                || $matchedStep === null) {
                return false;
            }
            $reviewer->forceFill(['mfa_last_used_step' => $matchedStep])->save();
            $row = DB::table('account_recovery_reviews')->where('id', $reference)->first();
            $target = $row ? User::query()->whereKey($row->user_id)->lockForUpdate()->first() : null;
            if (! $target || $target->id === $reviewer->id || ! $this->eligible($target)) {
                return false;
            }
            $row = DB::table('account_recovery_reviews')->where('id', $reference)->where('status', 'PENDING')
                ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
            if (! $row || ! hash_equals((string) $row->identity_digest, $this->identityDigest($target))) {
                return false;
            }
            DB::table('account_recovery_reviews')->where('id', $reference)->update([
                'status' => $input['decision'],
                'reviewer_id' => $reviewer->id,
                'evidence_reference' => $input['evidence_reference'],
                'reviewed_at' => now('UTC'),
                'expires_at' => now('UTC')->addMinutes(30),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record('auth.administrative_recovery_reviewed', actorUserId: $reviewer->id, targetType: 'account_recovery_review', targetId: $reference, metadata: ['decision' => $input['decision']], request: $request);

            return true;
        }, 3);
        if (! $success) {
            return ApiResponse::error('RECOVERY_REVIEW_DENIED', 'Review cannot be completed; verify eligibility and credentials.', 422, [], $request);
        }

        return ApiResponse::ok(['status' => $input['decision']], 200, $request);
    }

    public function reset(Request $request): JsonResponse
    {
        $input = $request->validate([
            'reference' => ['required', 'uuid'],
            'token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'new_password' => ['required', 'string', 'max:128', Password::min(12)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u'],
        ]);
        $reference = (string) $input['reference'];
        $success = DB::transaction(function () use ($reference, $input, $request): bool {
            $row = DB::table('account_recovery_reviews')->where('id', $reference)->first();
            $target = $row ? User::query()->whereKey($row->user_id)->lockForUpdate()->first() : null;
            if (! $target || ! $this->eligible($target)) {
                return false;
            }
            $row = DB::table('account_recovery_reviews')->where('id', $reference)->where('status', 'APPROVED')
                ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
            if (! $row || ! hash_equals((string) $row->claim_digest, hash('sha256', (string) $input['token']))
                || ! hash_equals((string) $row->identity_digest, $this->identityDigest($target))) {
                return false;
            }
            $this->credentialMutation->applyPasswordMutation(
                target: $target,
                newPassword: (string) $input['new_password'],
                preserveTokenId: null,
                consumedReviewId: $reference,
            );
            DB::table('account_recovery_reviews')->where('id', $reference)->update([
                'status' => 'CONSUMED', 'consumed_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record('auth.administrative_recovery_completed', actorUserId: $target->id, targetType: 'account_recovery_review', targetId: $reference, request: $request);

            return true;
        }, 3);
        if (! $success) {
            return ApiResponse::error('INVALID_RECOVERY_TOKEN', 'Recovery token is invalid or expired.', 422, [], $request);
        }

        return ApiResponse::ok(['password_reset' => true, 'sessions_revoked' => true], 200, $request);
    }

    private function eligible(User $user): bool
    {
        return $user->isActiveAccount() && $user->portalLayer() !== null && $user->email_verified_at === null;
    }

    private function identityDigest(User $user): string
    {
        $roles = $user->roleSlugs();
        sort($roles);
        $partners = $user->authorizedPartnerIds();
        sort($partners);

        return hash('sha256', implode(':', [
            (string) $user->id, (string) $user->username, (string) $user->email, (string) $user->phone_normalized, (string) $user->password,
            (string) $user->updated_at, implode(',', $roles), implode(',', $partners),
        ]));
    }
}
