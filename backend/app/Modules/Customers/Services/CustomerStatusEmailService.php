<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Models\User;
use App\Modules\Customers\Mail\CustomerAccountStatusMail;
use App\Modules\Identity\Services\SecureAccountMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class CustomerStatusEmailService
{
    public const EVENT = 'CUSTOMER_ACCOUNT_STATUS_EMAIL';

    public const DEDUP_PREFIX = 'customer-status-email:';

    public const MAX_ATTEMPTS = 3;

    private function recipientFingerprint(User $user): ?string
    {
        if ($user->email_verified_at === null || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return hash_hmac('sha256', $user->email.'|'.Carbon::parse($user->email_verified_at)->format('Y-m-d H:i:s'), (string) config('app.key'));
    }

    /**
     * Enqueue in the same transaction as the lifecycle change. No network
     * operation here, and no plaintext email address or administrative reason.
     * Returns true when a verified email notification row was queued, or false
     * when no verified email exists (caller must flag manual outreach/review).
     */
    public function enqueue(
        User $customer,
        int $inAppId,
        string $bodyAr,
        string $bodyEn,
        string $titleAr = 'تحديث حالة الحساب',
        string $titleEn = 'Account status changed',
    ): bool {
        $fingerprint = $this->recipientFingerprint($customer);
        if ($fingerprint === null) {
            return false;
        }

        $now = now('UTC');
        $dedupKey = self::DEDUP_PREFIX.hash_hmac('sha256', (string) $inAppId, (string) config('app.key'));

        DB::table('notifications')->insertOrIgnore([
            'user_id' => $customer->id,
            'channel' => 'EMAIL',
            'category' => 'OPERATIONAL',
            'event_type' => self::EVENT,
            'dedup_key' => $dedupKey,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'body_ar' => $bodyAr,
            'body_en' => $bodyEn,
            'payload_json' => json_encode(['recipient_fingerprint' => $fingerprint], JSON_THROW_ON_ERROR),
            'delivery_status' => 'PENDING',
            'attempt_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    /**
     * Process committed notifications via secure SMTP only. Claim each
     * attempt before I/O; an interrupted/ambiguous send is never marked SENT.
     */
    public function deliverPending(): int
    {
        if (! SecureAccountMail::configured()) {
            return 0;
        }

        $ids = DB::table('notifications')->where('event_type', self::EVENT)->where('channel', 'EMAIL')
            ->whereIn('delivery_status', ['PENDING', 'FAILED'])->where('attempt_count', '<', self::MAX_ATTEMPTS)
            ->where(function ($query): void {
                $query->where('attempt_count', 0)->orWhere('updated_at', '<=', now('UTC')->subMinutes(10));
            })->orderBy('id')->limit(20)->pluck('id');

        $sent = 0;
        foreach ($ids as $id) {
            $row = DB::transaction(function () use ($id): ?object {
                $row = DB::table('notifications')->where('id', $id)->lockForUpdate()->first();
                if (! $row || ! in_array($row->delivery_status, ['PENDING', 'FAILED'], true)
                    || (int) $row->attempt_count >= self::MAX_ATTEMPTS
                    || ((int) $row->attempt_count > 0 && $row->updated_at > now('UTC')->subMinutes(10)->format('Y-m-d H:i:s'))) {
                    return null;
                }

                DB::table('notifications')->where('id', $id)->update([
                    'delivery_status' => 'FAILED',
                    'attempt_count' => (int) $row->attempt_count + 1,
                    'last_error' => 'DELIVERY_UNCONFIRMED',
                    'updated_at' => now('UTC'),
                ]);

                return $row;
            }, 3);
            if ($row === null) {
                continue;
            }

            $customer = User::query()->find((int) $row->user_id);
            $payload = json_decode((string) $row->payload_json, true);
            $fingerprint = $customer ? $this->recipientFingerprint($customer) : null;
            $attempt = (int) $row->attempt_count + 1;
            $update = DB::table('notifications')->where('id', $id)->where('attempt_count', $attempt);
            if ($customer === null || $fingerprint === null || ! is_array($payload) || ! is_string($payload['recipient_fingerprint'] ?? null)
                || ! hash_equals($fingerprint, $payload['recipient_fingerprint'])) {
                $update->update(['attempt_count' => self::MAX_ATTEMPTS, 'last_error' => 'VERIFIED_RECIPIENT_CHANGED', 'updated_at' => now('UTC')]);

                continue;
            }

            try {
                $delivery = Mail::mailer('smtp')->to((string) $customer->email)->send(new CustomerAccountStatusMail(
                    (string) $row->body_ar,
                    (string) $row->body_en,
                    (string) $row->created_at,
                ));
                if ($delivery === null) {
                    $update->update(['last_error' => 'SMTP_DELIVERY_NOT_CONFIRMED', 'updated_at' => now('UTC')]);

                    continue;
                }
            } catch (Throwable) {
                $update->update(['last_error' => 'SMTP_DELIVERY_FAILED', 'updated_at' => now('UTC')]);

                continue;
            }

            $update->update(['delivery_status' => 'SENT', 'last_error' => null, 'sent_at_utc' => now('UTC'), 'updated_at' => now('UTC')]);
            $sent++;
        }

        return $sent;
    }

    /**
     * Redacted operational health snapshot for customer status email delivery.
     *
     * @return array{smtp_configured: bool, pending: int, failed_retryable: int, failed_exhausted: int, sent: int}
     */
    public function healthSummary(): array
    {
        $base = DB::table('notifications')
            ->where('event_type', self::EVENT)
            ->where('channel', 'EMAIL');

        return [
            'smtp_configured' => SecureAccountMail::configured(),
            'pending' => (clone $base)->where('delivery_status', 'PENDING')->count(),
            'failed_retryable' => (clone $base)->where('delivery_status', 'FAILED')->where('attempt_count', '<', self::MAX_ATTEMPTS)->count(),
            'failed_exhausted' => (clone $base)->where('delivery_status', 'FAILED')->where('attempt_count', '>=', self::MAX_ATTEMPTS)->count(),
            'sent' => (clone $base)->where('delivery_status', 'SENT')->count(),
        ];
    }
}
