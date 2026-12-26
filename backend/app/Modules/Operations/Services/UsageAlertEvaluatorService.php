<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Phase 22.2: Configurable usage threshold & expiration alerts.
 * Evaluates trusted voucher quota & expiry measurements (never raw Interim packets)
 * with deterministic deduplication keys so alerts never spam across repeated Interim updates.
 */
final class UsageAlertEvaluatorService
{
    /** @var list<string> */
    public const ALLOWED_RULE_TYPES = [
        'QUOTA_DATA_PERCENT',
        'QUOTA_TIME_PERCENT',
        'EXPIRY_HOURS_BEFORE',
    ];

    /** @var list<string> */
    public const TERMINAL_VOUCHER_STATUSES = [
        'CANCELLED',
        'EXHAUSTED',
        'EXPIRED',
        'REVOKED',
        'VOIDED',
    ];

    /** @var list<array{rule_type: string, threshold_value: int}> */
    public const DEFAULT_THRESHOLDS = [
        ['rule_type' => 'QUOTA_DATA_PERCENT', 'threshold_value' => 80],
        ['rule_type' => 'QUOTA_DATA_PERCENT', 'threshold_value' => 95],
        ['rule_type' => 'QUOTA_TIME_PERCENT', 'threshold_value' => 80],
        ['rule_type' => 'EXPIRY_HOURS_BEFORE', 'threshold_value' => 24],
    ];

    public function __construct(
        private readonly NotificationDispatchService $dispatcher,
    ) {}

    /**
     * List active user rules plus fallback defaults.
     *
     * @return array{
     *     user_rules: list<object>,
     *     default_thresholds: list<array{rule_type: string, threshold_value: int}>
     * }
     */
    public function getRulesForUser(User $user): array
    {
        $userRules = DB::table('notification_alert_rules')
            ->where('user_id', $user->id)
            ->orderBy('rule_type')
            ->orderBy('threshold_value')
            ->get()
            ->map(fn (object $r): object => $this->formatRule($r))
            ->all();

        return [
            'user_rules' => $userRules,
            'default_thresholds' => self::DEFAULT_THRESHOLDS,
        ];
    }

    /**
     * Create or update a configurable notification alert rule for a user.
     * Additional external channels (email/webhook) are only enabled when approved in platform config.
     */
    public function upsertRule(
        User $user,
        string $ruleType,
        int $thresholdValue,
        bool $inAppEnabled = true,
        bool $emailEnabled = false,
        bool $webhookEnabled = false,
        bool $isActive = true,
    ): object {
        $normalizedType = strtoupper(trim($ruleType));
        if (! in_array($normalizedType, self::ALLOWED_RULE_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported alert rule type: {$ruleType}");
        }

        if (in_array($normalizedType, ['QUOTA_DATA_PERCENT', 'QUOTA_TIME_PERCENT'], true)) {
            if ($thresholdValue < 1 || $thresholdValue > 100) {
                throw new InvalidArgumentException('Quota percentage threshold must be between 1 and 100.');
            }
        } elseif ($thresholdValue < 1 || $thresholdValue > 720) {
            throw new InvalidArgumentException('Expiry warning threshold must be between 1 and 720 hours.');
        }

        /** @var list<string> $approvedExternal */
        $approvedExternal = config('wifi_roam.notifications.approved_external_channels', []);
        $effectiveEmail = $emailEnabled && in_array('EMAIL', $approvedExternal, true);
        $effectiveWebhook = $webhookEnabled && in_array('WEBHOOK', $approvedExternal, true);

        $partnerIds = $user->authorizedPartnerIds();
        $partnerId = $partnerIds !== [] ? $partnerIds[0] : null;
        $nowUtc = Carbon::now('UTC');

        $existing = DB::table('notification_alert_rules')
            ->where('user_id', $user->id)
            ->where('rule_type', $normalizedType)
            ->where('threshold_value', $thresholdValue)
            ->first();

        if ($existing !== null) {
            DB::table('notification_alert_rules')
                ->where('id', $existing->id)
                ->update([
                    'in_app_enabled' => $inAppEnabled,
                    'email_enabled' => $effectiveEmail,
                    'webhook_enabled' => $effectiveWebhook,
                    'is_active' => $isActive,
                    'updated_at' => $nowUtc,
                ]);

            return $this->formatRule((object) DB::table('notification_alert_rules')->where('id', $existing->id)->first());
        }

        $ruleId = (int) DB::table('notification_alert_rules')->insertGetId([
            'user_id' => $user->id,
            'partner_id' => $partnerId,
            'rule_type' => $normalizedType,
            'threshold_value' => $thresholdValue,
            'in_app_enabled' => $inAppEnabled,
            'email_enabled' => $effectiveEmail,
            'webhook_enabled' => $effectiveWebhook,
            'is_active' => $isActive,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        return $this->formatRule((object) DB::table('notification_alert_rules')->where('id', $ruleId)->first());
    }

    /**
     * Evaluate trusted voucher quota & expiry state and dispatch deduplicated alerts.
     * Reads strictly from `vouchers` + `voucher_quotas` (never raw Interim packets)
     * and suppresses alerts for terminal voucher statuses.
     *
     * @return array{
     *     voucher_id: int,
     *     evaluated_recipient_user_id: int|null,
     *     triggered_count: int,
     *     deduplicated_count: int,
     *     dispatches: list<array<string, mixed>>
     * }
     */
    public function evaluateVoucher(int $voucherId, ?Carbon $asOfUtc = null): array
    {
        $nowUtc = $asOfUtc?->copy()->utc() ?? Carbon::now('UTC');

        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();
        if (
            $voucher === null
            || in_array(strtoupper((string) $voucher->status), self::TERMINAL_VOUCHER_STATUSES, true)
        ) {
            return [
                'voucher_id' => $voucherId,
                'evaluated_recipient_user_id' => null,
                'triggered_count' => 0,
                'deduplicated_count' => 0,
                'dispatches' => [],
            ];
        }

        $link = DB::table('voucher_customer_links')->where('voucher_id', $voucherId)->first();
        if ($link === null) {
            return [
                'voucher_id' => $voucherId,
                'evaluated_recipient_user_id' => null,
                'triggered_count' => 0,
                'deduplicated_count' => 0,
                'dispatches' => [],
            ];
        }

        $recipientUserId = (int) $link->customer_user_id;
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();

        $rules = DB::table('notification_alert_rules')
            ->where('user_id', $recipientUserId)
            ->where('is_active', true)
            ->get()
            ->map(static fn (object $r): array => [
                'rule_type' => (string) $r->rule_type,
                'threshold_value' => (int) $r->threshold_value,
                'in_app_enabled' => (bool) $r->in_app_enabled,
                'email_enabled' => (bool) $r->email_enabled,
                'webhook_enabled' => (bool) $r->webhook_enabled,
            ])
            ->all();

        if ($rules === []) {
            $rules = array_map(static fn (array $d): array => [
                'rule_type' => $d['rule_type'],
                'threshold_value' => $d['threshold_value'],
                'in_app_enabled' => true,
                'email_enabled' => false,
                'webhook_enabled' => false,
            ], self::DEFAULT_THRESHOLDS);
        }

        $dataPercentUsed = 0.0;
        $timePercentUsed = 0.0;

        if ($quota !== null) {
            $totalBytes = (int) $quota->total_bytes_granted;
            $confirmedBytes = (int) $quota->confirmed_bytes_consumed;
            if ($totalBytes > 0) {
                $dataPercentUsed = ($confirmedBytes / $totalBytes) * 100.0;
            }

            $totalSeconds = (int) $quota->total_seconds_granted;
            $confirmedSeconds = (int) $quota->confirmed_seconds_consumed;
            if ($totalSeconds > 0) {
                $timePercentUsed = ($confirmedSeconds / $totalSeconds) * 100.0;
            }
        }

        $hoursToExpiry = null;
        if ($voucher->expires_at_utc !== null) {
            $expiresAt = Carbon::parse((string) $voucher->expires_at_utc, 'UTC');
            $minutesDiff = $nowUtc->diffInMinutes($expiresAt, false);
            $hoursToExpiry = $minutesDiff / 60.0;
        }

        $dispatches = [];
        $triggeredCount = 0;
        $deduplicatedCount = 0;

        foreach ($rules as $rule) {
            $type = $rule['rule_type'];
            $threshold = $rule['threshold_value'];
            $channels = $this->resolveRuleChannels($rule);

            if ($channels === []) {
                continue;
            }

            $crossed = false;
            $category = 'QUOTA';
            $eventType = '';
            $dedupKey = '';
            $titleAr = '';
            $titleEn = '';
            $bodyAr = '';
            $bodyEn = '';
            $payload = ['voucher_uuid' => (string) $voucher->uuid, 'threshold' => $threshold];

            if ($type === 'QUOTA_DATA_PERCENT' && $quota !== null && (int) $quota->total_bytes_granted > 0 && $dataPercentUsed >= $threshold) {
                $crossed = true;
                $category = 'QUOTA';
                $eventType = 'voucher.quota_data_threshold';
                $dedupKey = "quota:data:v{$voucherId}:t{$threshold}";
                $pctRounded = (int) floor($dataPercentUsed);
                $titleAr = "تنبيه استهلاك البيانات ({$threshold}%)";
                $titleEn = "Data Usage Alert ({$threshold}%)";
                $bodyAr = "تجاوزت القسيمة المرتبطة بك نسبة {$pctRounded}% من رصيد البيانات المعتمد.";
                $bodyEn = "Your linked voucher has reached {$pctRounded}% of its confirmed data allowance.";
                $payload['used_percent'] = round($dataPercentUsed, 2);
            } elseif ($type === 'QUOTA_TIME_PERCENT' && $quota !== null && (int) $quota->total_seconds_granted > 0 && $timePercentUsed >= $threshold) {
                $crossed = true;
                $category = 'QUOTA';
                $eventType = 'voucher.quota_time_threshold';
                $dedupKey = "quota:time:v{$voucherId}:t{$threshold}";
                $pctRounded = (int) floor($timePercentUsed);
                $titleAr = "تنبيه استهلاك الوقت ({$threshold}%)";
                $titleEn = "Time Usage Alert ({$threshold}%)";
                $bodyAr = "تجاوزت القسيمة المرتبطة بك نسبة {$pctRounded}% من رصيد الوقت المعتمد.";
                $bodyEn = "Your linked voucher has reached {$pctRounded}% of its confirmed time allowance.";
                $payload['used_percent'] = round($timePercentUsed, 2);
            } elseif ($type === 'EXPIRY_HOURS_BEFORE' && $hoursToExpiry !== null && $hoursToExpiry > 0 && $hoursToExpiry <= $threshold) {
                $crossed = true;
                $category = 'EXPIRY';
                $eventType = 'voucher.expiry_warning';
                $dedupKey = "expiry:hours:v{$voucherId}:h{$threshold}";
                $hoursRounded = (int) ceil($hoursToExpiry);
                $titleAr = 'تنبيه قرب انتهاء الصلاحية';
                $titleEn = 'Voucher Expiry Warning';
                $bodyAr = "ستنتهي صلاحية قسيمتك خلال {$hoursRounded} ساعة تقريباً.";
                $bodyEn = "Your linked voucher will expire in approximately {$hoursRounded} hour(s).";
                $payload['hours_remaining'] = round($hoursToExpiry, 2);
            }

            if (! $crossed) {
                continue;
            }

            foreach ($channels as $channel) {
                $res = $this->dispatcher->dispatch(
                    recipientUserId: $recipientUserId,
                    category: $category,
                    eventType: $eventType,
                    titleAr: $titleAr,
                    titleEn: $titleEn,
                    bodyAr: $bodyAr,
                    bodyEn: $bodyEn,
                    dedupKey: $dedupKey,
                    channel: $channel,
                    partnerId: null,
                    payload: $payload,
                );

                $dispatches[] = $res;
                if ($res['deduplicated']) {
                    $deduplicatedCount++;
                } else {
                    $triggeredCount++;
                }
            }
        }

        return [
            'voucher_id' => $voucherId,
            'evaluated_recipient_user_id' => $recipientUserId,
            'triggered_count' => $triggeredCount,
            'deduplicated_count' => $deduplicatedCount,
            'dispatches' => $dispatches,
        ];
    }

    /**
     * @param  array{in_app_enabled: bool, email_enabled: bool, webhook_enabled: bool}  $rule
     * @return list<string>
     */
    private function resolveRuleChannels(array $rule): array
    {
        /** @var list<string> $approvedExternal */
        $approvedExternal = config('wifi_roam.notifications.approved_external_channels', []);
        $channels = [];
        if ($rule['in_app_enabled']) {
            $channels[] = 'IN_APP';
        }
        if ($rule['email_enabled'] && in_array('EMAIL', $approvedExternal, true)) {
            $channels[] = 'EMAIL';
        }
        if ($rule['webhook_enabled'] && in_array('WEBHOOK', $approvedExternal, true)) {
            $channels[] = 'WEBHOOK';
        }

        return $channels;
    }

    private function formatRule(object $row): object
    {
        return (object) [
            'id' => (int) $row->id,
            'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'partner_id' => $row->partner_id !== null ? (int) $row->partner_id : null,
            'rule_type' => (string) $row->rule_type,
            'threshold_value' => (int) $row->threshold_value,
            'in_app_enabled' => (bool) $row->in_app_enabled,
            'email_enabled' => (bool) $row->email_enabled,
            'webhook_enabled' => (bool) $row->webhook_enabled,
            'is_active' => (bool) $row->is_active,
        ];
    }
}
