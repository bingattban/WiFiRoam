<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Customers\Services\CustomerStatusEmailService;
use App\Modules\Operations\Services\AuthoritativeReportService;
use App\Modules\Operations\Services\NotificationDispatchService;
use App\Modules\Operations\Services\UsageAlertEvaluatorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class NotificationsReportsController extends Controller
{
    public function __construct(
        private readonly NotificationDispatchService $dispatcher,
        private readonly UsageAlertEvaluatorService $alertEvaluator,
        private readonly AuthoritativeReportService $reports,
        private readonly AuditLogger $audit,
    ) {}

    public function listAlertRules(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::ok($this->alertEvaluator->getRulesForUser($user), 200, $request);
    }

    public function upsertAlertRule(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'rule_type' => ['required', 'in:QUOTA_DATA_PERCENT,QUOTA_TIME_PERCENT,EXPIRY_HOURS_BEFORE'],
            'threshold_value' => ['required', 'integer', 'min:1', 'max:720'],
            'in_app_enabled' => ['sometimes', 'boolean'],
            'email_enabled' => ['sometimes', 'boolean'],
            'webhook_enabled' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $rule = $this->alertEvaluator->upsertRule(
                user: $user,
                ruleType: (string) $validated['rule_type'],
                thresholdValue: (int) $validated['threshold_value'],
                inAppEnabled: (bool) ($validated['in_app_enabled'] ?? true),
                emailEnabled: (bool) ($validated['email_enabled'] ?? false),
                webhookEnabled: (bool) ($validated['webhook_enabled'] ?? false),
                isActive: (bool) ($validated['is_active'] ?? true),
            );
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('INVALID_ALERT_RULE', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['rule' => $rule], 200, $request);
    }

    public function adminDispatchNotification(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops', 'finance_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Administrative role required to dispatch notifications.', 403, [], $request);
        }

        $validated = $request->validate([
            'recipient_user_id' => ['required', 'integer', 'exists:users,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'channel' => ['sometimes', 'in:IN_APP,EMAIL,WEBHOOK'],
            'category' => ['required', 'in:SYSTEM,VOUCHER,QUOTA,EXPIRY,FINANCIAL,OPERATIONAL'],
            'event_type' => ['required', 'string', 'max:64'],
            'dedup_key' => ['required', 'string', 'max:191'],
            'title_ar' => ['required', 'string', 'max:200'],
            'title_en' => ['required', 'string', 'max:200'],
            'body_ar' => ['required', 'string', 'max:2000'],
            'body_en' => ['required', 'string', 'max:2000'],
            'payload' => ['sometimes', 'array'],
        ]);

        if (strtoupper(trim((string) $validated['event_type'])) === CustomerStatusEmailService::EVENT
            || str_starts_with(strtolower(trim((string) $validated['dedup_key'])), CustomerStatusEmailService::DEDUP_PREFIX)) {
            return ApiResponse::error('RESERVED_NOTIFICATION_EVENT', 'Customer status email is managed by the account lifecycle.', 422, [], $request);
        }

        $result = $this->dispatcher->dispatch(
            recipientUserId: (int) $validated['recipient_user_id'],
            category: (string) $validated['category'],
            eventType: (string) $validated['event_type'],
            titleAr: (string) $validated['title_ar'],
            titleEn: (string) $validated['title_en'],
            bodyAr: (string) $validated['body_ar'],
            bodyEn: (string) $validated['body_en'],
            dedupKey: (string) $validated['dedup_key'],
            channel: (string) ($validated['channel'] ?? 'IN_APP'),
            partnerId: isset($validated['partner_id']) ? (int) $validated['partner_id'] : null,
            payload: is_array($validated['payload'] ?? null) ? $validated['payload'] : [],
        );

        $this->audit->record(
            action: 'notifications.dispatch',
            actorUserId: (int) $actor->id,
            partnerId: isset($validated['partner_id']) ? (int) $validated['partner_id'] : null,
            targetType: 'notification',
            targetId: (string) $result['notification_id'],
            reasonCode: (string) $validated['event_type'],
            metadata: [
                'category' => $result['category'],
                'delivery_status' => $result['delivery_status'],
                'deduplicated' => $result['deduplicated'],
            ],
        );

        return ApiResponse::ok($result, $result['deduplicated'] ? 200 : 201, $request);
    }

    public function adminRetryNotification(Request $request, int $notificationId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops', 'finance_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Administrative role required to retry notifications.', 403, [], $request);
        }

        $result = $this->dispatcher->retry($notificationId);
        if ($result === null) {
            return ApiResponse::error('NOT_FOUND', 'Notification not found.', 404, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function adminEvaluateVoucherAlerts(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            return ApiResponse::error('FORBIDDEN', 'Operations administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'voucher_id' => ['required', 'integer', 'exists:vouchers,id'],
            'as_of_utc' => ['nullable', 'date'],
        ]);

        $asOf = isset($validated['as_of_utc']) ? Carbon::parse((string) $validated['as_of_utc'], 'UTC') : null;
        $result = $this->alertEvaluator->evaluateVoucher((int) $validated['voucher_id'], $asOf);

        return ApiResponse::ok($result, 200, $request);
    }

    public function showReport(Request $request, string $reportType): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $report = $this->reports->generate($user, $reportType, $request->query());
        } catch (AuthorizationException $e) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', $e->getMessage(), 403, [], $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('UNSUPPORTED_REPORT_TYPE', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($report, 200, $request);
    }
}
