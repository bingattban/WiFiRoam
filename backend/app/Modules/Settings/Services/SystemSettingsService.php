<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Modules\Audit\Services\AuditLogger;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Typed system settings service separating financial-sensitive settings from presentation options (Step 08.2).
 */
final class SystemSettingsService
{
    /** @var list<string> */
    private const FINANCIAL_SENSITIVE_KEYS = [
        'default_currency',
        'accounting_timezone',
        'time_only_and_open_plan_enabled',
        'promotional_campaigns_enabled',
    ];

    /** @var list<string> */
    private const PRESENTATION_KEYS = [
        'default_locale',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function defaultCurrency(): string
    {
        $raw = $this->readDecoded('default_currency');

        return is_string($raw) && preg_match('/^[A-Z]{3}$/', $raw)
            ? $raw
            : (string) config('wifi_roam.default_currency', 'YER');
    }

    public function accountingTimezone(): string
    {
        $raw = $this->readDecoded('accounting_timezone');

        return is_string($raw) && in_array($raw, DateTimeZone::listIdentifiers(), true)
            ? $raw
            : (string) config('wifi_roam.accounting_timezone', 'Asia/Aden');
    }

    public function defaultLocale(): string
    {
        $raw = $this->readDecoded('default_locale');

        return is_string($raw) && in_array($raw, ['ar', 'en'], true) ? $raw : 'ar';
    }

    public function isFeatureEnabled(string $key): bool
    {
        $raw = $this->readDecoded($key);

        return is_bool($raw) ? $raw : false;
    }

    public function isFinancialSensitive(string $key): bool
    {
        return in_array($key, self::FINANCIAL_SENSITIVE_KEYS, true);
    }

    /**
     * Update a validated setting with explicit authority separation and append-only audit trail.
     */
    public function updateSetting(
        string $key,
        mixed $value,
        int $actorUserId,
        string $actorRole,
        string $reasonCode,
    ): void {
        if (! in_array($key, [...self::FINANCIAL_SENSITIVE_KEYS, ...self::PRESENTATION_KEYS], true)) {
            throw new InvalidArgumentException("Unknown system setting key: {$key}");
        }

        if ($this->isFinancialSensitive($key) && ! in_array($actorRole, ['super_admin', 'finance_admin'], true)) {
            throw new InvalidArgumentException("Role {$actorRole} is not authorized to modify financial-sensitive setting {$key}.");
        }

        $this->validateValue($key, $value);

        $before = $this->readDecoded($key);
        $now = now('UTC');

        DB::table('system_settings')->updateOrInsert(
            ['key' => $key],
            [
                'value_json' => json_encode($value, JSON_THROW_ON_ERROR),
                'updated_by_user_id' => $actorUserId,
                'updated_at_utc' => $now,
            ]
        );

        $this->audit->record(
            action: 'settings.updated',
            actorUserId: $actorUserId,
            actorRole: $actorRole,
            targetType: 'system_setting',
            targetId: $key,
            reasonCode: $reasonCode,
            metadata: ['before' => $before, 'after' => $value, 'financial_sensitive' => $this->isFinancialSensitive($key)],
        );
    }

    private function validateValue(string $key, mixed $value): void
    {
        match ($key) {
            'default_currency' => is_string($value) && preg_match('/^[A-Z]{3}$/', $value)
                ? null
                : throw new InvalidArgumentException('default_currency must be a 3-letter uppercase ISO-4217 code.'),
            'accounting_timezone' => is_string($value) && in_array($value, DateTimeZone::listIdentifiers(), true)
                ? null
                : throw new InvalidArgumentException('accounting_timezone must be a valid IANA timezone identifier.'),
            'default_locale' => is_string($value) && in_array($value, ['ar', 'en'], true)
                ? null
                : throw new InvalidArgumentException('default_locale must be "ar" or "en".'),
            'time_only_and_open_plan_enabled', 'promotional_campaigns_enabled' => is_bool($value)
                ? null
                : throw new InvalidArgumentException("{$key} must be a boolean."),
            default => throw new InvalidArgumentException("Unsupported setting key: {$key}"),
        };
    }

    private function readDecoded(string $key): mixed
    {
        $row = DB::table('system_settings')->where('key', $key)->value('value_json');
        if (! is_string($row)) {
            return null;
        }

        return json_decode($row, true);
    }
}
