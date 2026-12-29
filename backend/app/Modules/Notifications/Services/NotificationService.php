<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
        ?string $dedupKey = null,
    ): int {
        $now = now('UTC');
        $normalizedChannel = strtoupper(trim($channel));
        $normalizedDedupKey = $dedupKey !== null && trim($dedupKey) !== '' ? trim($dedupKey) : null;
        $hasDedupColumn = Schema::hasColumn('notifications', 'dedup_key');

        if ($normalizedDedupKey !== null && $hasDedupColumn) {
            $existingId = DB::table('notifications')
                ->where('user_id', $userId)
                ->where('channel', $normalizedChannel)
                ->where('dedup_key', $normalizedDedupKey)
                ->value('id');

            if ($existingId !== null) {
                return (int) $existingId;
            }
        }

        $row = [
            'user_id' => $userId,
            'partner_id' => $partnerId,
            'channel' => $normalizedChannel,
            'event_type' => $eventType,
            'title_ar' => mb_substr(SecretRedactor::redactText($titleAr), 0, 200),
            'title_en' => mb_substr(SecretRedactor::redactText($titleEn), 0, 200),
            'body_ar' => SecretRedactor::redactText($bodyAr),
            'body_en' => SecretRedactor::redactText($bodyEn),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($hasDedupColumn && $normalizedDedupKey !== null) {
            $row['dedup_key'] = $normalizedDedupKey;
        }
        if (Schema::hasColumn('notifications', 'category')) {
            $row['category'] = 'OPERATIONAL';
        }
        if (Schema::hasColumn('notifications', 'delivery_status')) {
            $row['delivery_status'] = 'SENT';
            $row['attempt_count'] = 1;
            $row['sent_at_utc'] = $now;
        }

        return (int) DB::table('notifications')->insertGetId($row);
    }
}
