<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Modules\Audit\Services\AuditLogger;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Typed system settings service separating financial-sensitive settings from presentation options (Step 08.2).
 * Provides unified typed access to fail-closed commercial policy defaults (ADR-009..ADR-012)
 * and the single authoritative backup policy contract (ADR-013 / Q23-Q28) without backend duplication.
 */
final class SystemSettingsService
{
    public const BACKUP_HARD_RETENTION_CAP = 20;

    public const BACKUP_DEFAULT_INTERVAL_HOURS = 6;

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
     * Typed fail-closed commercial policy defaults (ADR-009..ADR-012, Step 08.2 v1.4).
     *
     * @return array{
     *     default_currency: string,
     *     accounting_timezone: string,
     *     rounding_scale: int,
     *     yer_display_decimals: int,
     *     allow_direct_customer_checkout: bool,
     *     allow_customer_refunds: bool,
     *     allow_unused_balance_refunds: bool,
     *     recognize_expired_breakage_as_revenue: bool,
     *     time_only_and_open_plan_enabled: bool,
     *     promotional_campaigns_enabled: bool
     * }
     */
    public function commercialPolicyDefaults(): array
    {
        return [
            'default_currency' => $this->defaultCurrency(),
            'accounting_timezone' => $this->accountingTimezone(),
            'rounding_scale' => (int) config('wifi_roam.commercial_policy.rounding_scale', 4),
            'yer_display_decimals' => (int) config('wifi_roam.commercial_policy.yer_display_decimals', 2),
            'allow_direct_customer_checkout' => false,
            'allow_customer_refunds' => false,
            'allow_unused_balance_refunds' => false,
            'recognize_expired_breakage_as_revenue' => false,
            'time_only_and_open_plan_enabled' => $this->isFeatureEnabled('time_only_and_open_plan_enabled'),
            'promotional_campaigns_enabled' => $this->isFeatureEnabled('promotional_campaigns_enabled'),
        ];
    }

    /**
     * Single typed backup policy contract shared across UI and runner (ADR-013 / Q23-Q28, Step 08.2 v1.4).
     * Exposes provider ID and connection reference only — never passwords or plaintext OAuth tokens.
     *
     * @return array{
     *     provider: string,
     *     interval_hours: int,
     *     max_retained_copies: int,
     *     hard_retention_cap: int,
     *     binlog_shipping_interval_minutes: int,
     *     naming_timezone: string,
     *     rpo_target_minutes: int,
     *     rto_target_minutes: int,
     *     encryption_key_ref: string,
     *     provider_connection_status: string,
     *     provider_account_ref: ?string
     * }
     */
    public function backupPolicyContract(): array
    {
        $policy = DB::table('backup_policies')->orderBy('id')->first();
        $connection = DB::table('backup_provider_connections')
            ->where('provider', (string) config('wifi_roam.backup_policy.provider', 'google_drive'))
            ->orderByDesc('id')
            ->first();

        $intervalHours = $policy !== null
            ? max(1, min(24, (int) $policy->interval_hours))
            : max(1, min(24, (int) config('wifi_roam.backup_policy.interval_hours', self::BACKUP_DEFAULT_INTERVAL_HOURS)));

        $maxRetained = $policy !== null
            ? max(1, min(self::BACKUP_HARD_RETENTION_CAP, (int) $policy->max_retained_copies))
            : max(1, min(self::BACKUP_HARD_RETENTION_CAP, (int) config('wifi_roam.backup_policy.max_retained_copies', self::BACKUP_HARD_RETENTION_CAP)));

        $binlogMinutes = $policy !== null
            ? max(1, min(15, (int) $policy->binlog_shipping_interval_minutes))
            : max(1, min(15, (int) config('wifi_roam.backup_policy.binlog_shipping_interval_minutes', 15)));

        return [
            'provider' => (string) ($policy->provider ?? config('wifi_roam.backup_policy.provider', 'google_drive')),
            'interval_hours' => $intervalHours,
            'max_retained_copies' => $maxRetained,
            'hard_retention_cap' => self::BACKUP_HARD_RETENTION_CAP,
            'binlog_shipping_interval_minutes' => $binlogMinutes,
            'naming_timezone' => (string) ($policy->naming_timezone ?? config('wifi_roam.backup_policy.naming_timezone', 'Asia/Aden')),
            'rpo_target_minutes' => (int) config('wifi_roam.backup_policy.rpo_target_minutes', 15),
            'rto_target_minutes' => (int) config('wifi_roam.backup_policy.rto_target_minutes', 60),
            'encryption_key_ref' => (string) ($policy->encryption_key_ref ?? config('wifi_roam.backup_policy.encryption_key_ref', 'external-owner-vault:key-v1')),
            'provider_connection_status' => $connection !== null ? (string) $connection->status : 'DISCONNECTED',
            'provider_account_ref' => ($connection !== null && $connection->account_email_masked !== null)
                ? (string) $connection->account_email_masked
                : null,
        ];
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
