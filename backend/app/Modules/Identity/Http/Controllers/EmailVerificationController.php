<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Mail\VerifyAccountEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class EmailVerificationController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function requestVerification(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        // Never deliver a verification secret using the default log/array mailer or an unencrypted SMTP connection.
        if (config('mail.default') !== 'smtp' || config('mail.mailers.smtp.scheme') !== 'smtps'
            || config('mail.mailers.smtp.url') || ! config('mail.mailers.smtp.host')
            || ! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('EMAIL_DELIVERY_UNAVAILABLE', 'Secure email delivery is not configured.', 503, [], $request);
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $email = DB::transaction(function () use ($actor, $hash): ?string {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (! $user || ! $user->isActiveAccount() || $user->email_verified_at !== null
                || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                return null;
            }

            DB::table('email_verification_tokens')->updateOrInsert(
                ['user_id' => $user->id],
                ['email' => $user->email, 'token_hash' => $hash, 'expires_at' => now('UTC')->addMinutes(30)],
            );

            return $user->email;
        }, 3);

        if ($email === null) {
            return ApiResponse::error('EMAIL_VERIFICATION_NOT_APPLICABLE', 'No unverified email is available for this account.', 422, [], $request);
        }

        try {
            Mail::mailer('smtp')->to($email)->send(new VerifyAccountEmail($token));
        } catch (Throwable) {
            // Do not expose SMTP errors: they may contain credentials or message content.
            DB::table('email_verification_tokens')->where('user_id', $actor->id)->where('token_hash', $hash)->delete();
            $this->audit->record('auth.email_verification_delivery_failed', actorUserId: $actor->id, request: $request);

            return ApiResponse::error('EMAIL_DELIVERY_FAILED', 'Email delivery failed; try again later.', 503, [], $request);
        }

        $this->audit->record('auth.email_verification_requested', actorUserId: $actor->id, request: $request);

        return ApiResponse::ok(['sent' => true, 'ttl_minutes' => 30], 202, $request);
    }

    public function confirm(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate(['token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']]);
        $hash = hash('sha256', (string) $validated['token']);
        $verified = DB::transaction(function () use ($actor, $hash, $request): bool {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            if (! $user || ! $user->isActiveAccount() || $user->email_verified_at !== null) {
                return false;
            }
            $record = DB::table('email_verification_tokens')->where('user_id', $user->id)
                ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
            if (! $record || $record->email !== $user->email || ! hash_equals((string) $record->token_hash, $hash)) {
                return false;
            }

            $user->forceFill(['email_verified_at' => now('UTC')])->save();
            DB::table('email_verification_tokens')->where('user_id', $user->id)->delete();
            $this->audit->record('auth.email_verified', actorUserId: $user->id, request: $request);

            return true;
        }, 3);

        if (! $verified) {
            return ApiResponse::error('INVALID_EMAIL_VERIFICATION_TOKEN', 'The verification token is invalid or expired.', 422, [], $request);
        }

        return ApiResponse::ok(['verified' => true], 200, $request);
    }
}
