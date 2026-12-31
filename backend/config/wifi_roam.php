<?php

return [
    'brand_en' => 'Wi-Fi Roam',
    'brand_ar' => 'تجوال واي فاي',
    'default_currency' => env('WIFI_ROAM_DEFAULT_CURRENCY', 'YER'),
    'accounting_timezone' => env('WIFI_ROAM_ACCOUNTING_TIMEZONE', 'Asia/Aden'),
    'decimal_gb_bytes' => 1_000_000_000,
    'radius_internal_token' => env('RADIUS_REST_INTERNAL_TOKEN', ''),
    'metrics_scrape_token' => env('WIFI_ROAM_METRICS_SCRAPE_TOKEN', ''),
    'backup_status_path' => env('WIFI_ROAM_BACKUP_STATUS_PATH', storage_path('app/backup_status.json')),
    'enforce_privileged_mfa' => (bool) env('WIFI_ROAM_ENFORCE_PRIVILEGED_MFA', false),
    'require_ledger_backed_funding' => (bool) env('WIFI_ROAM_REQUIRE_LEDGER_BACKED_FUNDING', false),
    // Staged identity rollout (OD-20261227 / R-004): wired to env, default false until External Qualification (live SMTP + legal terms + owner approval).
    'require_username_transition' => (bool) env('WIFI_ROAM_REQUIRE_USERNAME_TRANSITION', false),
    'require_identity_readiness' => (bool) env('WIFI_ROAM_REQUIRE_IDENTITY_READINESS', false),
    'login_throttle' => [
        'pair_threshold' => max(1, (int) env('WIFI_ROAM_LOGIN_THROTTLE_PAIR_THRESHOLD', 5)),
        'identifier_threshold' => max(1, (int) env('WIFI_ROAM_LOGIN_THROTTLE_ID_THRESHOLD', 10)),
        'ip_threshold' => max(1, (int) env('WIFI_ROAM_LOGIN_THROTTLE_IP_THRESHOLD', 30)),
        'decay_seconds' => max(60, (int) env('WIFI_ROAM_LOGIN_THROTTLE_DECAY_SECONDS', 900)),
        'base_backoff_seconds' => max(1, (int) env('WIFI_ROAM_LOGIN_THROTTLE_BASE_BACKOFF_SECONDS', 5)),
        'max_pair_backoff_seconds' => max(5, (int) env('WIFI_ROAM_LOGIN_THROTTLE_MAX_PAIR_BACKOFF', 300)),
        'max_identifier_backoff_seconds' => max(5, (int) env('WIFI_ROAM_LOGIN_THROTTLE_MAX_ID_BACKOFF', 300)),
        'max_ip_backoff_seconds' => max(5, (int) env('WIFI_ROAM_LOGIN_THROTTLE_MAX_IP_BACKOFF', 120)),
    ],
    'password_recovery_ttl_minutes' => (int) env('WIFI_ROAM_PASSWORD_RECOVERY_TTL_MINUTES', 60),
    'vpn' => [
        // Externally provisioned host collector credential; never commit a value.
        'observer_hmac_secret' => env('WIFI_ROAM_VPN_OBSERVER_HMAC_SECRET', ''),
        'reconciler_state_file' => env('WIFI_ROAM_VPN_RECONCILER_STATE_FILE', ''),
    ],
    'radius' => [
        'require_pap_only' => (bool) env('WIFI_ROAM_RADIUS_REQUIRE_PAP_ONLY', false),
        'reconciler_state_file' => env('WIFI_ROAM_RADIUS_RECONCILER_STATE_FILE', ''),
        'interim_update_seconds' => (int) env('WIFI_ROAM_INTERIM_UPDATE_SECONDS', 300), // OD-20261220 [N]: 300s (5 minutes)
        'radclient_binary' => env('WIFI_ROAM_RADCLIENT_BIN', 'radclient'),
        'disconnect_timeout_seconds' => (int) env('WIFI_ROAM_DISCONNECT_TIMEOUT_SECONDS', 3),
        'disconnect_retries' => (int) env('WIFI_ROAM_DISCONNECT_RETRIES', 2),
        'require_nas_source_ip' => (bool) env('WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP', false),
        // Mandatory in production independently of this lab opt-in.
        'require_admitted_tunnel' => (bool) env('WIFI_ROAM_RADIUS_REQUIRE_ADMITTED_TUNNEL', false),
        'clients_d_dir' => env('WIFI_ROAM_FREERADIUS_CLIENTS_DIR', storage_path('app/freeradius/clients.d')),
        'clients_backup_dir' => env('WIFI_ROAM_FREERADIUS_CLIENTS_BACKUP_DIR', storage_path('app/freeradius/backups')),
        'freeradius_binary' => env('WIFI_ROAM_FREERADIUS_BIN', 'freeradius'),
        'freeradius_config_dir' => env('WIFI_ROAM_FREERADIUS_CONF_DIR', '/etc/raddb'),
    ],
    'exports' => [
        'use_chromium_pdf' => (bool) env('WIFI_ROAM_USE_CHROMIUM_PDF', true),
        'chromium_binary' => env('WIFI_ROAM_CHROMIUM_BIN', ''),
    ],
    'monitoring' => [
        'queue_backlog_warn_threshold' => (int) env('WIFI_ROAM_QUEUE_WARN_THRESHOLD', 50),
        'queue_oldest_job_warn_seconds' => (int) env('WIFI_ROAM_QUEUE_AGE_WARN_SECONDS', 300),
        'backup_max_age_hours' => (int) env('WIFI_ROAM_BACKUP_MAX_AGE_HOURS', 8),
        'disk_usage_warn_percent' => (float) env('WIFI_ROAM_DISK_WARN_PERCENT', 85.0),
    ],
    'updater' => [
        'current_version' => env('WIFI_ROAM_VERSION', '1.0.0-alpha.1'),
        'trusted_provenance_issuers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WIFI_ROAM_UPDATER_TRUSTED_ISSUERS', 'https://github.com/bingattban/WiFiRoam,github-actions-release'))
        ))),
        'trusted_release_dir' => env('WIFI_ROAM_UPDATER_RELEASE_DIR', storage_path('app/releases')),
        'require_disk_artifact_verification' => (bool) env('WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT', false),
        'allow_major_jump' => (bool) env('WIFI_ROAM_UPDATER_ALLOW_MAJOR_JUMP', false),
        'lock_ttl_seconds' => (int) env('WIFI_ROAM_UPDATER_LOCK_TTL_SECONDS', 900),
        'require_encrypted_backup' => true,
    ],
    // OD-20261221: deliberately source-controlled; not an environment or UI toggle.
    'release_access' => [
        'agent_sales_enabled' => false,
        'customer_accounts_enabled' => true,
    ],
    'commercial_policy' => [
        'rounding_scale' => 4, // ADR-009: DECIMAL(18,4) internal precision
        'yer_display_decimals' => 2, // ADR-009: exactly 2 decimal places in YER display with English digits
        'require_per_partner_tariff' => true, // ADR-009: no hardcoded commercial rates
        'require_per_partner_platform_commission' => true, // ADR-010: configurable per package/network
        'allow_direct_customer_checkout' => false, // ADR-010 / v1.4: no external payment gateway checkout
        'allow_customer_wallet_purchase' => true, // Internal wallet-only internet card purchasing
        'customer_purchase_min_quantity' => max(1, (int) env('WIFI_ROAM_CUSTOMER_PURCHASE_MIN_QTY', 1)),
        'customer_purchase_max_quantity' => max(1, (int) env('WIFI_ROAM_CUSTOMER_PURCHASE_MAX_QTY', 20)),
        'customer_purchase_allow_partial_fulfillment' => false, // Owner-locked: full-quantity atomic orders only
        'customer_purchase_tx_max_attempts' => max(1, min(5, (int) env('WIFI_ROAM_CUSTOMER_PURCHASE_TX_ATTEMPTS', 3))),
        'allow_external_payment_gateways' => false, // External payment gateways remain prohibited
        'allow_customer_refunds' => false, // ADR-011: no ordinary customer refund for unused or partly used cards
        'allow_unused_balance_refunds' => false, // ADR-011: usage-only ceiling, no unused-balance refund
        'recognize_expired_breakage_as_revenue' => false, // ADR-011: expired unused balance is not platform revenue
    ],
    'backup_policy' => [
        'provider' => env('WIFI_ROAM_BACKUP_PROVIDER', 'google_drive'), // ADR-013
        'interval_hours' => (int) env('WIFI_ROAM_BACKUP_INTERVAL_HOURS', 6),
        'max_retained_copies' => min(20, max(1, (int) env('BACKUP_MAX_RETAIN_COUNT', 20))),
        'naming_timezone' => env('BACKUP_TZ', 'Asia/Aden'),
        'binlog_shipping_interval_minutes' => min(15, max(1, (int) env('WIFI_ROAM_BINLOG_INTERVAL_MINUTES', 15))),
        'require_binlog_coordinates' => (bool) env('BACKUP_REQUIRE_BINLOG_COORDINATES', false),
        'dump_username' => env('DB_BACKUP_USERNAME', ''),
        'dump_password' => env('DB_BACKUP_PASSWORD', ''),
        'rpo_target_minutes' => 15,
        'rto_target_minutes' => 60,
        'local_backup_dir' => env('WIFI_ROAM_LOCAL_BACKUP_DIR', storage_path('app/backups/db')),
        'binlog_archive_dir' => env('WIFI_ROAM_BINLOG_ARCHIVE_DIR', storage_path('app/backups/binlog')),
        'private_evidence_dir' => env('WIFI_ROAM_RECHARGE_EVIDENCE_DIR', storage_path('app/private/wallet_recharge_evidence')),
        'include_wallet_recharge_evidence' => true,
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
    'wallet_recharge_evidence' => [
        'disk' => env('WIFI_ROAM_RECHARGE_EVIDENCE_DISK', 'recharge_evidence'),
        'max_file_size_bytes' => max(65_536, min(5_242_880, (int) env('WIFI_ROAM_RECHARGE_EVIDENCE_MAX_BYTES', 5_242_880))),
        'max_attachments_per_request' => max(1, min(10, (int) env('WIFI_ROAM_RECHARGE_EVIDENCE_MAX_FILES', 5))),
        'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
        'evidence_required_methods' => ['BANK_TRANSFER', 'REMITTANCE', 'ELECTRONIC_WALLET'],
        'malware_scanner_enabled' => (bool) env('WIFI_ROAM_MALWARE_SCANNER_ENABLED', env('APP_ENV') === 'production'),
        'malware_scanner_binary' => env('WIFI_ROAM_MALWARE_SCANNER_BIN', 'clamscan'),
        'malware_scanner_fail_closed' => (bool) env('WIFI_ROAM_MALWARE_SCANNER_FAIL_CLOSED', true),
    ],
    'wallet_funding_deduplication' => [
        'cash_receipt_prefix' => env('WIFI_ROAM_CASH_RECEIPT_PREFIX', 'CASH'),
        'provider_aliases' => [],
        'strip_leading_zeros_providers' => ['KURAIMI', 'CAC_BANK'],
    ],
    'hotspot_management' => [
        // Enable only after per-device enrollment and VPN-only egress qualification.
        'discovery_enabled' => (bool) env('WIFI_ROAM_HOTSPOT_DISCOVERY_ENABLED', false),
        'credential_dir' => env('WIFI_ROAM_HOTSPOT_CREDENTIAL_DIR', ''),
        // Live HotSpot deployment stays OFF until Steps 013, 014, and Step 027 hardware qualification pass.
        'deployment_enabled' => (bool) env('WIFI_ROAM_HOTSPOT_DEPLOYMENT_ENABLED', false),
        'deployment_field_qualified' => (bool) env('WIFI_ROAM_HOTSPOT_DEPLOYMENT_FIELD_QUALIFIED', false),
        'deployment_credential_dir' => env('WIFI_ROAM_HOTSPOT_DEPLOYMENT_CREDENTIAL_DIR', ''),
        'max_batch_profiles' => max(1, min(100, (int) env('WIFI_ROAM_HOTSPOT_MAX_BATCH_PROFILES', 25))),
        'max_concurrent_deployments' => 1,
    ],
    'feature_flags' => [
        'time_only_and_open_plan_enabled' => (bool) env('WIFI_ROAM_OPEN_PLAN_ENABLED', false), // ADR-012: deferred by default
        'promotional_campaigns_enabled' => (bool) env('WIFI_ROAM_PROMO_ENABLED', false),
    ],
];
