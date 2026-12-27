<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

final class AccountPhoneIdentity
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $value = preg_replace('/[\s()\-]+/u', '', $value) ?? '';
        if (preg_match('/\A7[0-9]{8}\z/', $value) === 1) {
            $value = '+967'.$value;
        } elseif (preg_match('/\A9677[0-9]{8}\z/', $value) === 1) {
            $value = '+'.$value;
        } elseif (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        return preg_match('/\A\+[1-9][0-9]{7,14}\z/', $value) === 1 ? $value : null;
    }

    public static function requireValid(?string $value): string
    {
        return self::normalize($value) ?? throw new DomainException('INVALID_PHONE: Provide a valid Yemeni mobile or international phone number.');
    }

    /**
     * Called inside the account transaction, with the user row locked or newly created.
     * A unique registry key serializes claims across all roles.
     */
    public static function assign(int $userId, string $phone, bool $reviewed = false): void
    {
        $prior = DB::table('users')->where('id', $userId)->value('phone_normalized');
        DB::table('account_phone_claims')->insertOrIgnore(['phone' => $phone, 'user_id' => $userId]);
        $claim = DB::table('account_phone_claims')->where('phone', $phone)->lockForUpdate()->first();
        if ($claim === null) {
            throw new DomainException('PHONE_UNAVAILABLE: Use another phone number.');
        }
        if ($claim->user_id === null) {
            // Never assign a reserved legacy number to a different account, or while
            // more than one legacy account still references it.
            if (! $reviewed || $prior !== $phone || DB::table('users')->where('phone_normalized', $phone)
                ->where('id', '!=', $userId)->lockForUpdate()->first(['id']) !== null) {
                throw new DomainException('PHONE_UNAVAILABLE: Use another phone number.');
            }
            DB::table('account_phone_claims')->where('phone', $phone)->update(['user_id' => $userId]);
        } elseif ((int) $claim->user_id !== $userId) {
            throw new DomainException('PHONE_UNAVAILABLE: Use another phone number.');
        }

        DB::table('users')->where('id', $userId)->update(['phone_normalized' => $phone]);
        if ($prior !== null && $prior !== $phone) {
            $old = DB::table('account_phone_claims')->where('phone', $prior)->lockForUpdate()->first();
            if ($old !== null && ($old->user_id === null || (int) $old->user_id === $userId)) {
                $remaining = DB::table('users')->where('phone_normalized', $prior)->lockForUpdate()->first(['id']);
                if ($remaining === null) {
                    DB::table('account_phone_claims')->where('phone', $prior)->delete();
                } else {
                    DB::table('account_phone_claims')->where('phone', $prior)->update(['user_id' => null]);
                }
            }
        }
    }

    /**
     * Migration-only: preserve every raw phone and account, reserve duplicate
     * canonical numbers without electing an owner.
     */
    public static function backfillLegacy(): void
    {
        DB::table('customer_profiles')->whereNotNull('phone')->chunkById(500, function ($profiles): void {
            foreach ($profiles as $profile) {
                $phone = self::normalize((string) $profile->phone);
                if ($phone === null) {
                    continue;
                }
                $userId = (int) $profile->user_id;
                DB::table('users')->where('id', $userId)->update(['phone_normalized' => $phone]);
                DB::table('account_phone_claims')->insertOrIgnore(['phone' => $phone, 'user_id' => $userId]);
                $owner = DB::table('account_phone_claims')->where('phone', $phone)->value('user_id');
                if ($owner !== null && (int) $owner !== $userId) {
                    DB::table('account_phone_claims')->where('phone', $phone)->update(['user_id' => null]);
                }
            }
        });
    }

    public static function status(?string $raw, ?string $canonical, ?int $owner, int $userId): string
    {
        if ($canonical === null) {
            return $raw === null || trim($raw) === '' ? 'MISSING' : 'INVALID';
        }

        return $owner === $userId ? 'RECORDED' : 'REVIEW_REQUIRED';
    }
}
