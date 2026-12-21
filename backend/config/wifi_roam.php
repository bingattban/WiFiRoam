<?php

return [
    'brand_en' => 'Wi-Fi Roam',
    'brand_ar' => 'تجوال واي فاي',
    'default_currency' => env('WIFI_ROAM_DEFAULT_CURRENCY', 'YER'),
    'accounting_timezone' => env('WIFI_ROAM_ACCOUNTING_TIMEZONE', 'Asia/Aden'),
    'decimal_gb_bytes' => 1_000_000_000,
    'radius_internal_token' => env('RADIUS_REST_INTERNAL_TOKEN', ''),
    'radius_internal_token_previous' => env('RADIUS_REST_INTERNAL_TOKEN_PREVIOUS', ''),
    'metrics_scrape_token' => env('WIFI_ROAM_METRICS_SCRAPE_TOKEN', ''),
    'backup_status_path' => env('WIFI_ROAM_BACKUP_STATUS_PATH', storage_path('app/backup_status.json')),
    'enforce_privileged_mfa' => (bool) env('WIFI_ROAM_ENFORCE_PRIVILEGED_MFA', true),
    'require_ledger_backed_funding' => (bool) env('WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING', true),
    'password_recovery_ttl_minutes' => (int) env('WIFI_ROAM_PASSWORD_RECOVERY_TTL_MINUTES', 60),
    'radius' => [
        'interim_update_seconds' => (int) env('WIFI_ROAM_INTERIM_UPDATE_SECONDS', 300), // OD-20261220 [N]: 300s (5 minutes)
        'radclient_binary' => env('WIFI_ROAM_RADCLIENT_BIN', 'radclient'),
        'disconnect_timeout_seconds' => (int) env('WIFI_ROAM_DISCONNECT_TIMEOUT_SECONDS', 3),
        'disconnect_retries' => (int) env('WIFI_ROAM_DISCONNECT_RETRIES', 2),
    ],
    'monitoring' => [
        'queue_backlog_warn_threshold' => (int) env('WIFI_ROAM_QUEUE_WARN_THRESHOLD', 50),
        'queue_oldest_job_warn_seconds' => (int) env('WIFI_ROAM_QUEUE_AGE_WARN_SECONDS', 300),
        'backup_max_age_hours' => (int) env('WIFI_ROAM_BACKUP_MAX_AGE_HOURS', 8),
        'disk_usage_warn_percent' => (float) env('WIFI_ROAM_DISK_WARN_PERCENT', 85.0),
        'low_approved_stock_threshold' => max(1, (int) env('WIFI_ROAM_LOW_APPROVED_STOCK_THRESHOLD', 50)),
    ],
    'updater' => [
        'current_version' => env('WIFI_ROAM_VERSION', '1.0.0-alpha.1'),
        'trusted_provenance_issuers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WIFI_ROAM_UPDATER_TRUSTED_ISSUERS', 'https://github.com/bingattban/WiFiRoam,github-actions-release'))
        ))),
        'trusted_release_dir' => env('WIFI_ROAM_UPDATER_RELEASE_DIR', storage_path('app/releases')),
        'require_disk_artifact_verification' => (bool) env('WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT', true),
        'allow_major_jump' => (bool) env('WIFI_ROAM_UPDATER_ALLOW_MAJOR_JUMP', false),
        'lock_ttl_seconds' => (int) env('WIFI_ROAM_UPDATER_LOCK_TTL_SECONDS', 900),
        'require_encrypted_backup' => true,
    ],
    // OD-20261221: deliberately source-controlled; not an environment or UI toggle.
    'release_access' => [
        'agent_sales_enabled' => false,
        'customer_accounts_enabled' => false,
    ],
    'commercial_policy' => [
        'rounding_scale' => 4, // ADR-009: DECIMAL(18,4) internal precision
        'yer_display_decimals' => 2, // ADR-009: exactly 2 decimal places in YER display with English digits
        'require_per_partner_tariff' => true, // ADR-009: no hardcoded commercial rates
        'require_per_partner_platform_commission' => true, // ADR-010: configurable per package/network
        'allow_direct_customer_checkout' => false, // ADR-010 / v1.4: no direct customer purchase/checkout on server
        'allow_customer_refunds' => false, // ADR-011: no ordinary customer refund for unused or partly used cards
        'allow_unused_balance_refunds' => false, // ADR-011: usage-only ceiling, no unused-balance refund
        'recognize_expired_breakage_as_revenue' => false, // ADR-011: expired unused balance is not platform revenue
        'allow_deferred_package_models' => (bool) env('WIFI_ROAM_OPEN_PLAN_ENABLED', false), // ADR-012 canonical alias
    ],
    'backup_policy' => [
        'provider' => env('WIFI_ROAM_BACKUP_PROVIDER', 'google_drive'), // ADR-013
        'interval_hours' => (int) env('WIFI_ROAM_BACKUP_INTERVAL_HOURS', 6),
        'max_retained_copies' => min(20, max(1, (int) env('BACKUP_MAX_RETAIN_COUNT', 20))),
        'naming_timezone' => env('BACKUP_TZ', 'Asia/Aden'),
        'binlog_shipping_interval_minutes' => min(15, max(1, (int) env('WIFI_ROAM_BINLOG_INTERVAL_MINUTES', 15))),
        'require_binlog_coordinates' => (bool) env('BACKUP_REQUIRE_BINLOG_COORDINATES', false),
        'rpo_target_minutes' => 15,
        'rto_target_minutes' => 60,
        'local_backup_dir' => env('WIFI_ROAM_LOCAL_BACKUP_DIR', storage_path('app/backups/db')),
        'binlog_archive_dir' => env('WIFI_ROAM_BINLOG_ARCHIVE_DIR', storage_path('app/backups/binlog')),
        'encryption_key_file' => env('BACKUP_ENCRYPTION_KEY_FILE', ''),
        'encryption_key' => env('BACKUP_ENCRYPTION_KEY', ''),
        'encryption_key_ref' => env('WIFI_ROAM_BACKUP_KEY_REF', 'external-owner-vault:key-v1'),
        'google_oauth' => [
            'client_id' => env('GOOGLE_DRIVE_OAUTH_CLIENT_ID', ''),
            'client_secret' => env('GOOGLE_DRIVE_OAUTH_CLIENT_SECRET', ''),
            'redirect_uri' => env('GOOGLE_DRIVE_OAUTH_REDIRECT_URI', ''),
            'scope' => 'https://www.googleapis.com/auth/drive.file',
            'auth_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'revoke_endpoint' => 'https://oauth2.googleapis.com/revoke',
            'drive_api_base' => 'https://www.googleapis.com/drive/v3',
            'drive_upload_base' => 'https://www.googleapis.com/upload/drive/v3',
        ],
    ],
    'email_otp' => [
        'ttl_seconds' => (int) env('WIFI_ROAM_EMAIL_OTP_TTL_SECONDS', 300),
        'max_attempts' => (int) env('WIFI_ROAM_EMAIL_OTP_MAX_ATTEMPTS', 5),
        'resend_cooldown_seconds' => (int) env('WIFI_ROAM_EMAIL_OTP_RESEND_COOLDOWN_SECONDS', 60),
    ],
    'landing_theme' => [
        'theme_id' => env('WIFI_ROAM_LANDING_THEME_ID', 'emerald-network-v1'),
        'accent_color' => env('WIFI_ROAM_LANDING_ACCENT', '#0f766e'),
        'hero_from' => env('WIFI_ROAM_LANDING_HERO_FROM', '#064e3b'),
        'hero_to' => env('WIFI_ROAM_LANDING_HERO_TO', '#0f766e'),
    ],
    'feature_flags' => [
        'time_only_and_open_plan_enabled' => (bool) env('WIFI_ROAM_OPEN_PLAN_ENABLED', false), // ADR-012: deferred by default
        'promotional_campaigns_enabled' => (bool) env('WIFI_ROAM_PROMO_ENABLED', false),
    ],
];
