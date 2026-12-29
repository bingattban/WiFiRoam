-- Wi-Fi Roam | تجوال واي فاي — Phase 07.9 Disposable FreeRADIUS PoC Schema
-- Supports infra/poc-radius-07-9/run_poc.sh and poc_rest_server.php (non-production synthetic fixtures only).

DROP TABLE IF EXISTS poc_accounting_observations;
DROP TABLE IF EXISTS poc_reservations;
DROP TABLE IF EXISTS poc_vouchers;

CREATE TABLE poc_vouchers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL UNIQUE,
    credential_mode ENUM('CODE_ONLY', 'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS') NOT NULL,
    password_plain VARCHAR(128) NULL,
    total_bytes_granted BIGINT UNSIGNED NOT NULL,
    confirmed_bytes_consumed BIGINT UNSIGNED NOT NULL DEFAULT 0,
    activated_at_utc DATETIME(6) NULL,
    status ENUM('SOLD', 'ACTIVE', 'EXHAUSTED', 'SUSPENDED') NOT NULL DEFAULT 'SOLD',
    created_at_utc DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poc_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    voucher_id BIGINT UNSIGNED NOT NULL,
    nas_id VARCHAR(64) NOT NULL,
    acct_session_id VARCHAR(128) NOT NULL,
    state ENUM('ACTIVE', 'RELEASED_VERIFIED', 'UNCERTAIN') NOT NULL DEFAULT 'ACTIVE',
    last_accepted_octets BIGINT UNSIGNED NOT NULL DEFAULT 0,
    active_guard_voucher_id BIGINT UNSIGNED AS (IF(state IN ('ACTIVE', 'UNCERTAIN'), voucher_id, NULL)) STORED,
    created_at_utc DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_poc_reservations_single_active (active_guard_voucher_id),
    CONSTRAINT fk_poc_reservations_voucher FOREIGN KEY (voucher_id) REFERENCES poc_vouchers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poc_accounting_observations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    dedup_hash CHAR(64) NOT NULL UNIQUE,
    voucher_id BIGINT UNSIGNED NOT NULL,
    nas_id VARCHAR(64) NOT NULL,
    acct_session_id VARCHAR(128) NOT NULL,
    status_type VARCHAR(32) NOT NULL,
    reported_octets BIGINT UNSIGNED NOT NULL,
    accepted_delta_bytes BIGINT UNSIGNED NOT NULL,
    received_at_utc DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_poc_acct_voucher FOREIGN KEY (voucher_id) REFERENCES poc_vouchers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Synthetic PoC fixtures (10 GB = 10,000,000,000 decimal bytes per A19)
INSERT INTO poc_vouchers (username, credential_mode, password_plain, total_bytes_granted, confirmed_bytes_consumed, activated_at_utc, status)
VALUES
    ('CODEONLY10G', 'CODE_ONLY', NULL, 10000000000, 0, NULL, 'SOLD'),
    ('EQUAL10G', 'EQUAL_CREDENTIALS', 'EQUAL10G', 10000000000, 0, NULL, 'SOLD'),
    ('DIST10G', 'DISTINCT_CREDENTIALS', 'Secr3tPass!', 10000000000, 0, NULL, 'SOLD');
