<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use Illuminate\Support\Facades\DB;

final class NotificationService
{
    public function send(
        int $userId,
        string $eventType,
        string $titleAr,
        string $titleEn,
        string $bodyAr,
        string $bodyEn,
        ?int $partnerId = null,
        string $channel = 'IN_APP',
    ): int {
        $now = now('UTC');

        return DB::table('notifications')->insertGetId([
            'user_id' => $userId,
            'partner_id' => $partnerId,
            'channel' => $channel,
            'event_type' => $eventType,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'body_ar' => $bodyAr,
            'body_en' => $bodyEn,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
