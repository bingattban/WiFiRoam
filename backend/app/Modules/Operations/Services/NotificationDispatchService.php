<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Customers\Services\CustomerStatusEmailService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Phase 22.1: Wi-Fi Roam Notifications dispatch service.
 * Maps system, voucher, quota, expiry, financial, and operational events to authorized recipients
 * with idempotent deduplication, delivery state tracking (PENDING/SENT/FAILED), safe retry,
 * and strict privacy redaction (zero secrets/credentials persisted).
 */
final class NotificationDispatchService
{
    /** @var list<string> */
    public const ALLOWED_CATEGORIES = [
        'SYSTEM',
        'VOUCHER',
        'QUOTA',
        'EXPIRY',
        'FINANCIAL',
        'OPERATIONAL',
    ];

    /** @var list<string> */
    public const ALLOWED_CHANNELS = [
        'IN_APP',
        'EMAIL',
        'WEBHOOK',
    ];

    private const SENSITIVE_KEY_PATTERN = '/(password|secret|verifier|token|pin|credential|mfa|auth_key|shared_secret|private_key)/i';

    public function __construct(
        private readonly ScopedQueryFilterService $filterService,
    ) {}

    /**
     * Dispatch a notification to a single authorized recipient with idempotency & privacy redaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     notification_id: int,
     *     user_id: int,
     *     channel: string,
     *     category: string,
     *     event_type: string,
     *     delivery_status: string,
     *     attempt_count: int,
     *     deduplicated: bool,
     *     last_error: string|null
     * }
     */
    public function dispatch(
        int $recipientUserId,
        string $category,
        string $eventType,
        string $titleAr,
        string $titleEn,
        string $bodyAr,
        string $bodyEn,
        string $dedupKey,
        string $channel = 'IN_APP',
        ?int $partnerId = null,
        array $payload = [],
        ?callable $deliveryHandler = null,
    ): array {
        if (strtoupper(trim($eventType)) === CustomerStatusEmailService::EVENT
            || str_starts_with(strtolower(trim($dedupKey)), CustomerStatusEmailService::DEDUP_PREFIX)) {
            throw new InvalidArgumentException('Customer status email is reserved for the account lifecycle.');
        }

        $normalizedCategory = strtoupper(trim($category));
        $normalizedChannel = strtoupper(trim($channel));

        if (! in_array($normalizedCategory, self::ALLOWED_CATEGORIES, true)) {
            throw new InvalidArgumentException("Unsupported notification category: {$category}");
        }
        if (! in_array($normalizedChannel, self::ALLOWED_CHANNELS, true)) {
            throw new InvalidArgumentException("Unsupported notification channel: {$channel}");
        }
        if (trim($dedupKey) === '') {
            throw new InvalidArgumentException('dedup_key must be non-empty for retry-safe delivery.');
        }

        $safePayload = $this->sanitizePayload($payload);
        $safeTitleAr = $this->redactInlineSecrets($titleAr);
        $safeTitleEn = $this->redactInlineSecrets($titleEn);
        $safeBodyAr = $this->redactInlineSecrets($bodyAr);
        $safeBodyEn = $this->redactInlineSecrets($bodyEn);

        $existing = DB::table('notifications')
            ->where('user_id', $recipientUserId)
            ->where('channel', $normalizedChannel)
            ->where('dedup_key', $dedupKey)
            ->first();

        if ($existing !== null) {
            if ($existing->event_type === CustomerStatusEmailService::EVENT) {
                throw new InvalidArgumentException('Customer status email is reserved for the account lifecycle.');
            }

            if ((string) $existing->delivery_status === 'SENT') {
                return [
                    'notification_id' => (int) $existing->id,
                    'user_id' => $recipientUserId,
                    'channel' => $normalizedChannel,
                    'category' => (string) $existing->category,
                    'event_type' => (string) $existing->event_type,
                    'delivery_status' => 'SENT',
                    'attempt_count' => (int) $existing->attempt_count,
                    'deduplicated' => true,
                    'last_error' => null,
                ];
            }

            // Existing PENDING or FAILED row — retry safely in place without duplicating.
            return $this->attemptDelivery(
                notificationId: (int) $existing->id,
                recipientUserId: $recipientUserId,
                channel: $normalizedChannel,
                category: (string) $existing->category,
                eventType: (string) $existing->event_type,
                currentAttempts: (int) $existing->attempt_count,
                deliveryHandler: $deliveryHandler,
            );
        }

        $nowUtc = Carbon::now('UTC');
        $notificationId = (int) DB::table('notifications')->insertGetId([
            'user_id' => $recipientUserId,
            'partner_id' => $partnerId,
            'channel' => $normalizedChannel,
            'category' => $normalizedCategory,
            'event_type' => $eventType,
            'dedup_key' => $dedupKey,
            'title_ar' => mb_substr($safeTitleAr, 0, 200),
            'title_en' => mb_substr($safeTitleEn, 0, 200),
            'body_ar' => $safeBodyAr,
            'body_en' => $safeBodyEn,
            'delivery_status' => 'PENDING',
            'attempt_count' => 0,
            'last_error' => null,
            'sent_at_utc' => null,
            'payload_json' => $safePayload === [] ? null : json_encode($safePayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'read_at_utc' => null,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        return $this->attemptDelivery(
            notificationId: $notificationId,
            recipientUserId: $recipientUserId,
            channel: $normalizedChannel,
            category: $normalizedCategory,
            eventType: $eventType,
            currentAttempts: 0,
            deliveryHandler: $deliveryHandler,
        );
    }

    /**
     * Retry a FAILED or PENDING notification safely in place.
     *
     * @return array{
     *     notification_id: int,
     *     user_id: int,
     *     channel: string,
     *     category: string,
     *     event_type: string,
     *     delivery_status: string,
     *     attempt_count: int,
     *     deduplicated: bool,
     *     last_error: string|null
     * }|null
     */
    public function retry(int $notificationId, ?callable $deliveryHandler = null): ?array
    {
        $row = DB::table('notifications')->where('id', $notificationId)->first();
        if ($row === null || $row->event_type === CustomerStatusEmailService::EVENT) {
            return null;
        }

        if ((string) $row->delivery_status === 'SENT') {
            return [
                'notification_id' => (int) $row->id,
                'user_id' => (int) $row->user_id,
                'channel' => (string) $row->channel,
                'category' => (string) $row->category,
                'event_type' => (string) $row->event_type,
                'delivery_status' => 'SENT',
                'attempt_count' => (int) $row->attempt_count,
                'deduplicated' => true,
                'last_error' => null,
            ];
        }

        return $this->attemptDelivery(
            notificationId: (int) $row->id,
            recipientUserId: (int) $row->user_id,
            channel: (string) $row->channel,
            category: (string) $row->category,
            eventType: (string) $row->event_type,
            currentAttempts: (int) $row->attempt_count,
            deliveryHandler: $deliveryHandler,
        );
    }

    /**
     * List notifications strictly scoped to the authenticated user (zero cross-user leakage).
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     notifications: list<object>,
     *     unread_count: int,
     *     pagination: array{page: int, per_page: int, total: int, total_pages: int}
     * }
     */
    public function listForUser(User $user, array $input): array
    {
        $resolved = $this->filterService->resolveUserFilters(
            input: $input,
            allowedSortMap: [
                'id' => 'notifications.id',
                'created_at' => 'notifications.created_at',
                'category' => 'notifications.category',
                'delivery_status' => 'notifications.delivery_status',
            ],
            defaultSortKey: 'id',
            defaultSortDir: 'desc',
        );

        $query = DB::table('notifications')->where('user_id', $user->id);
        if ($user->portalLayer() === 'PARTNER_READ_ONLY') {
            $query->where(static fn ($q) => $q->whereNull('partner_id')->orWhereIn('partner_id', $user->authorizedPartnerIds()));
        }
        $unreadQuery = clone $query;

        if (isset($input['category']) && is_string($input['category']) && trim($input['category']) !== '') {
            $query->where('category', strtoupper(trim($input['category'])));
        }

        if (isset($input['delivery_status']) && is_string($input['delivery_status']) && trim($input['delivery_status']) !== '') {
            $query->where('delivery_status', strtoupper(trim($input['delivery_status'])));
        }

        if (filter_var($input['unread_only'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNull('read_at_utc');
        }

        $this->filterService->applyDateRange($query, 'notifications.created_at', $resolved['date_from_utc'], $resolved['date_to_utc']);
        $this->filterService->applySearch($query, $resolved['search'], [
            'notifications.title_ar',
            'notifications.title_en',
            'notifications.body_ar',
            'notifications.body_en',
            'notifications.event_type',
        ]);

        $paged = $this->filterService->paginate(
            query: $query,
            sortColumn: $resolved['sort_column'],
            sortDir: $resolved['sort_dir'],
            page: $resolved['page'],
            perPage: $resolved['per_page'],
        );

        $unreadCount = (int) $unreadQuery
            ->whereNull('read_at_utc')
            ->count();

        return [
            'notifications' => $paged['items'],
            'unread_count' => $unreadCount,
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * Recursively remove/redact sensitive credential keys from notification metadata.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sanitizePayload(array $payload): array
    {
        $sanitized = [];
        foreach ($payload as $key => $value) {
            if (preg_match(self::SENSITIVE_KEY_PATTERN, (string) $key) === 1) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizePayload($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->redactInlineSecrets($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function redactInlineSecrets(string $text): string
    {
        return (string) preg_replace(
            '/(password|secret|token|verifier|pin)\s*[:=]\s*\S+/i',
            '$1=[REDACTED]',
            $text,
        );
    }

    /**
     * @return array{
     *     notification_id: int,
     *     user_id: int,
     *     channel: string,
     *     category: string,
     *     event_type: string,
     *     delivery_status: string,
     *     attempt_count: int,
     *     deduplicated: bool,
     *     last_error: string|null
     * }
     */
    private function attemptDelivery(
        int $notificationId,
        int $recipientUserId,
        string $channel,
        string $category,
        string $eventType,
        int $currentAttempts,
        ?callable $deliveryHandler,
    ): array {
        $nextAttempt = $currentAttempts + 1;
        $nowUtc = Carbon::now('UTC');

        try {
            if ($deliveryHandler !== null) {
                $deliveryHandler($notificationId, $recipientUserId, $channel);
            } elseif ($channel !== 'IN_APP') {
                /** @var list<string> $approvedExternal */
                $approvedExternal = config('wifi_roam.notifications.approved_external_channels', []);
                if (! in_array($channel, $approvedExternal, true)) {
                    throw new \RuntimeException("External notification channel {$channel} is not enabled/approved.");
                }

                throw new \RuntimeException('External notification transport is not configured.');
            }

            DB::table('notifications')
                ->where('id', $notificationId)
                ->update([
                    'delivery_status' => 'SENT',
                    'attempt_count' => $nextAttempt,
                    'last_error' => null,
                    'sent_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'updated_at' => $nowUtc,
                ]);

            return [
                'notification_id' => $notificationId,
                'user_id' => $recipientUserId,
                'channel' => $channel,
                'category' => $category,
                'event_type' => $eventType,
                'delivery_status' => 'SENT',
                'attempt_count' => $nextAttempt,
                'deduplicated' => false,
                'last_error' => null,
            ];
        } catch (Throwable $e) {
            $safeError = mb_substr($this->redactInlineSecrets($e->getMessage()), 0, 500);

            DB::table('notifications')
                ->where('id', $notificationId)
                ->update([
                    'delivery_status' => 'FAILED',
                    'attempt_count' => $nextAttempt,
                    'last_error' => $safeError,
                    'updated_at' => $nowUtc,
                ]);

            return [
                'notification_id' => $notificationId,
                'user_id' => $recipientUserId,
                'channel' => $channel,
                'category' => $category,
                'event_type' => $eventType,
                'delivery_status' => 'FAILED',
                'attempt_count' => $nextAttempt,
                'deduplicated' => false,
                'last_error' => $safeError,
            ];
        }
    }
}
