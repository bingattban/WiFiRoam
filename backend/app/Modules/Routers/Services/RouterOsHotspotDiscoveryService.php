<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use DomainException;

/**
 * RouterOS HotSpot Discovery Validator, Compatibility Evaluator & Separate-Key Baseline Crypto (LP-01, LP-03, LP-06).
 *
 * Guarantees:
 * - Zero fictional defaults: never fabricates RouterOS version, storage path, compatibility, or sample HTML.
 * - Strict router-local HotSpot storage path validation (blocks traversal, absolute paths, shell/CLI metacharacters).
 * - Strict RouterOS v6/v7 version parsing and generation-matching compatibility qualification.
 * - Complete original file enumeration + per-file SHA-256 + canonical manifest SHA-256 verification.
 * - Separate recovery-key AES-256-GCM authenticated encryption for immutable ORIGINAL_BASELINE snapshots.
 */
final class RouterOsHotspotDiscoveryService
{
    public const MIN_ROUTEROS_V6_VERSION = '6.48.6';

    public const MIN_ROUTEROS_V7_VERSION = '7.12.0';

    public const MAX_BASELINE_FILES = 200;

    public const MAX_SINGLE_FILE_BYTES = 2_097_152; // 2 MiB

    // Raw bytes before JSON/base64/encryption expansion; keeps the synchronous
    // snapshot below ordinary MariaDB packet and PHP memory boundaries.
    public const MAX_BASELINE_TOTAL_BYTES = 4_194_304; // 4 MiB

    public const BINARY_SNAPSHOT_SCHEMA = 3;

    public const ENVELOPE_FORMAT = 'WIFIROAM_BASELINE_AES256GCM_V1';

    /** @var list<string> */
    public const ALLOWED_LOCAL_AUTH_MODES = [
        'HOTSPOT_USERS',
        'USER_MANAGER',
        'LOCAL_RADIUS',
    ];

    /**
     * Validate a router-local HotSpot storage directory path (e.g. "flash/hotspot", "hotspot", "disk1/hotspot/custom").
     * Rejects empty paths, leading slashes, Windows separators, traversal (".."), null bytes, control chars,
     * and RouterOS CLI/shell metacharacters.
     */
    public function validateRouterLocalStoragePath(string $rawPath): string
    {
        $path = trim($rawPath);
        if ($path === '') {
            throw new DomainException('UNSAFE_ROUTER_STORAGE_PATH: Observed persistent_storage_path is required and cannot be empty.');
        }

        if (
            str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || str_ends_with($path, '/')
            || str_contains($path, '//')
            || preg_match('/[\x00-\x1F\x7F;\|\$`"\'<>?*]/', $path) === 1
        ) {
            throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Storage path '{$path}' contains disallowed characters or absolute prefix.");
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Storage path '{$path}' contains path traversal or empty segment.");
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $segment) !== 1) {
                throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Invalid router-local path segment '{$segment}'.");
            }
        }

        if (strlen($path) > 191) {
            throw new DomainException('UNSAFE_ROUTER_STORAGE_PATH: Storage path exceeds 191 characters.');
        }

        return $path;
    }

    /**
     * Validate a relative file path inside the HotSpot directory (e.g. "login.html", "img/logo.png").
     */
    public function validateRelativeHotspotFilePath(string $rawFilePath): string
    {
        $path = trim($rawFilePath);
        if ($path === '') {
            throw new DomainException('UNSAFE_ROUTER_STORAGE_PATH: File path inside HotSpot directory cannot be empty.');
        }

        if (
            str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || str_ends_with($path, '/')
            || str_contains($path, '//')
            || preg_match('/[\x00-\x1F\x7F;\|\$`"\'<>?*]/', $path) === 1
        ) {
            throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Relative file path '{$path}' is unsafe.");
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Relative file path '{$path}' contains traversal.");
            }
            if (preg_match('/^[A-Za-z0-9._-]{1,128}$/', $segment) !== 1) {
                throw new DomainException("UNSAFE_ROUTER_STORAGE_PATH: Invalid file path segment '{$segment}'.");
            }
        }

        return $path;
    }

    /**
     * Evaluate RouterOS version & generation compatibility strictly from observed inventory.
     * Never defaults to QUALIFIED and never fabricates version numbers.
     *
     * @return array{
     *     status: 'QUALIFIED'|'UNQUALIFIED'|'UNSUPPORTED',
     *     observed_version: string,
     *     parsed_major: int|null,
     *     reason: string
     * }
     */
    public function evaluateVersionCompatibility(string $observedVersion, string $expectedGeneration): array
    {
        $version = trim($observedVersion);
        if ($version === '' || strtoupper($version) === 'UNKNOWN') {
            return [
                'status' => 'UNQUALIFIED',
                'observed_version' => 'UNKNOWN',
                'parsed_major' => null,
                'reason' => 'Observed RouterOS version is missing or unknown.',
            ];
        }

        if (preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?(?:[a-zA-Z0-9._-]*)?$/', $version, $matches) !== 1) {
            return [
                'status' => 'UNSUPPORTED',
                'observed_version' => $version,
                'parsed_major' => null,
                'reason' => "Observed RouterOS version '{$version}' is not a valid RouterOS version string.",
            ];
        }

        $major = (int) $matches[1];
        $minor = (int) $matches[2];
        $patch = isset($matches[3]) ? (int) $matches[3] : 0;
        $normalizedSemver = sprintf('%d.%d.%d', $major, $minor, $patch);
        $gen = strtoupper(trim($expectedGeneration));

        if ($major === 6) {
            if ($gen !== '' && $gen !== 'V6') {
                return [
                    'status' => 'UNSUPPORTED',
                    'observed_version' => $version,
                    'parsed_major' => 6,
                    'reason' => "Observed RouterOS v6 ({$version}) conflicts with registered router generation {$gen}.",
                ];
            }
            if (version_compare($normalizedSemver, self::MIN_ROUTEROS_V6_VERSION, '<')) {
                return [
                    'status' => 'UNSUPPORTED',
                    'observed_version' => $version,
                    'parsed_major' => 6,
                    'reason' => "Observed RouterOS {$version} is below minimum supported v6 LTS baseline ".self::MIN_ROUTEROS_V6_VERSION.'.',
                ];
            }

            return [
                'status' => 'QUALIFIED',
                'observed_version' => $version,
                'parsed_major' => 6,
                'reason' => 'Observed RouterOS v6 meets minimum supported LTS baseline.',
            ];
        }

        if ($major === 7) {
            if ($gen !== '' && $gen !== 'V7') {
                return [
                    'status' => 'UNSUPPORTED',
                    'observed_version' => $version,
                    'parsed_major' => 7,
                    'reason' => "Observed RouterOS v7 ({$version}) conflicts with registered router generation {$gen}.",
                ];
            }
            if (version_compare($normalizedSemver, self::MIN_ROUTEROS_V7_VERSION, '<')) {
                return [
                    'status' => 'UNSUPPORTED',
                    'observed_version' => $version,
                    'parsed_major' => 7,
                    'reason' => "Observed RouterOS {$version} is below minimum supported v7 baseline ".self::MIN_ROUTEROS_V7_VERSION.'.',
                ];
            }

            return [
                'status' => 'QUALIFIED',
                'observed_version' => $version,
                'parsed_major' => 7,
                'reason' => 'Observed RouterOS v7 meets minimum supported baseline.',
            ];
        }

        return [
            'status' => 'UNSUPPORTED',
            'observed_version' => $version,
            'parsed_major' => $major,
            'reason' => "Observed RouterOS major version {$major} is unsupported.",
        ];
    }

    /**
     * Reject known sample/placeholder HTML from ever being accepted as a real router ORIGINAL_BASELINE.
     */
    public function assertNotSampleHtml(string $html): void
    {
        if (preg_match('//u', $html) !== 1) {
            throw new DomainException('UNSUPPORTED_LOGIN_ENCODING: login.html must be valid UTF-8 for safe patching.');
        }
        $trimmed = trim($html);
        if ($trimmed === '') {
            throw new DomainException('MISSING_ORIGINAL_LOGIN_HTML: Original router login.html content is empty or absent.');
        }

        $sampleHash = hash('sha256', trim(LoginPageManagementService::DEFAULT_SAMPLE_ORIGINAL_HTML));
        if (hash_equals($sampleHash, hash('sha256', $trimmed))) {
            throw new DomainException('SAMPLE_HTML_REJECTED_AS_BASELINE: Built-in sample HTML cannot be accepted as a real router ORIGINAL_BASELINE.');
        }

        // Also reject normalized whitespace variant of the built-in sample HTML
        $normalizedSample = preg_replace('/\s+/', ' ', trim(LoginPageManagementService::DEFAULT_SAMPLE_ORIGINAL_HTML)) ?? '';
        $normalizedInput = preg_replace('/\s+/', ' ', $trimmed) ?? '';
        if ($normalizedSample !== '' && hash_equals(hash('sha256', $normalizedSample), hash('sha256', $normalizedInput))) {
            throw new DomainException('SAMPLE_HTML_REJECTED_AS_BASELINE: Built-in sample HTML cannot be accepted as a real router ORIGINAL_BASELINE.');
        }

        // Reject if login.html already contains Wi-Fi Roam managed markers (already modified, not original!)
        if (
            str_contains($trimmed, SafeHotspotPatchEngine::MARKER_START)
            || str_contains($trimmed, SafeHotspotPatchEngine::MARKER_END)
        ) {
            throw new DomainException('MODIFIED_BASELINE_REJECTED: Observed login.html already contains Wi-Fi Roam managed markers and cannot be recorded as an untouched ORIGINAL_BASELINE.');
        }
    }

    /**
     * Validate a complete observed read-only discovery payload and compute its canonical file manifest & SHA-256.
     *
     * @param  array<string, mixed>  $discovery
     * @return array{
     *     observed_router_identity: string,
     *     observed_routeros_version: string,
     *     observed_storage_path: string,
     *     local_auth_mode: string,
     *     observed_at_utc: string,
     *     transport_mode: string,
     *     login_html: string,
     *     files: list<array{path: string, content: string, sha256: string, size_bytes: int}>,
     *     manifest: list<array{path: string, sha256: string, size_bytes: int}>,
     *     manifest_sha256: string,
     *     compatibility: array{status: 'QUALIFIED'|'UNQUALIFIED'|'UNSUPPORTED', observed_version: string, parsed_major: int|null, reason: string}
     * }
     */
    public function validateObservedDiscovery(array $discovery, object $router): array
    {
        $observedIdentity = trim((string) ($discovery['observed_router_identity'] ?? ''));
        if ($observedIdentity === '') {
            throw new DomainException('MISSING_OBSERVED_IDENTITY: Authorized read-only discovery must include observed_router_identity.');
        }

        $observedVersion = trim((string) ($discovery['observed_routeros_version'] ?? ''));
        if ($observedVersion === '') {
            throw new DomainException('MISSING_OBSERVED_ROUTEROS_VERSION: Authorized read-only discovery must include observed_routeros_version.');
        }

        $storagePath = $this->validateRouterLocalStoragePath((string) ($discovery['observed_storage_path'] ?? ''));

        $localAuthMode = strtoupper(trim((string) ($discovery['local_auth_mode'] ?? '')));
        if (! in_array($localAuthMode, self::ALLOWED_LOCAL_AUTH_MODES, true)) {
            throw new DomainException("UNSUPPORTED_LOCAL_AUTH_MODE: Observed local_auth_mode '{$localAuthMode}' is missing or unsupported.");
        }

        if (($discovery['enumeration_complete'] ?? false) !== true) {
            throw new DomainException('INCOMPLETE_ORIGINAL_FILE_LISTING: Read-only discovery did not confirm complete original file enumeration (enumeration_complete must be true).');
        }

        $rawFiles = $discovery['files'] ?? null;
        if (! is_array($rawFiles) || $rawFiles === []) {
            throw new DomainException('INCOMPLETE_ORIGINAL_FILE_LISTING: Observed original file listing is missing or empty.');
        }

        if (count($rawFiles) > self::MAX_BASELINE_FILES) {
            throw new DomainException('BASELINE_FILE_LIMIT_EXCEEDED: Observed original file count exceeds maximum safe baseline limit.');
        }

        $normalizedFiles = [];
        $seenPaths = [];
        $loginHtml = null;
        $totalBytes = 0;

        foreach ($rawFiles as $index => $file) {
            if (! is_array($file)) {
                throw new DomainException("INCOMPLETE_ORIGINAL_FILE_LISTING: File entry at index {$index} is malformed.");
            }

            $relPath = $this->validateRelativeHotspotFilePath((string) ($file['path'] ?? ''));
            $lowerPath = strtolower($relPath);
            if (isset($seenPaths[$lowerPath])) {
                throw new DomainException("DUPLICATE_FILE_IN_MANIFEST: File '{$relPath}' appears more than once in discovery listing.");
            }
            $seenPaths[$lowerPath] = true;

            if (! array_key_exists('content', $file) || ! is_string($file['content'])) {
                throw new DomainException("INCOMPLETE_ORIGINAL_FILE_LISTING: File '{$relPath}' is missing retrieved content.");
            }

            $content = $file['content'];
            $sizeBytes = strlen($content);
            $totalBytes += $sizeBytes;
            if ($totalBytes > self::MAX_BASELINE_TOTAL_BYTES) {
                throw new DomainException('BASELINE_TOTAL_LIMIT_EXCEEDED: Complete original files exceed the safe snapshot byte limit.');
            }
            if ($sizeBytes > self::MAX_SINGLE_FILE_BYTES) {
                throw new DomainException("BASELINE_FILE_TOO_LARGE: File '{$relPath}' exceeds maximum safe size.");
            }

            $computedSha = hash('sha256', $content);
            $declaredSha = strtolower(trim((string) ($file['sha256'] ?? '')));
            if ($declaredSha === '' || preg_match('/^[a-f0-9]{64}$/', $declaredSha) !== 1) {
                throw new DomainException("BASELINE_HASH_MISMATCH: File '{$relPath}' is missing a valid 64-char SHA-256 digest.");
            }
            if (! hash_equals($computedSha, $declaredSha)) {
                throw new DomainException("BASELINE_HASH_MISMATCH: Computed SHA-256 for '{$relPath}' does not match declared digest.");
            }

            if (isset($file['size_bytes']) && (int) $file['size_bytes'] !== $sizeBytes) {
                throw new DomainException("BASELINE_HASH_MISMATCH: Declared size_bytes for '{$relPath}' does not match retrieved content length.");
            }

            $normalizedFiles[] = [
                'path' => $relPath,
                'content' => $content,
                'sha256' => $computedSha,
                'size_bytes' => $sizeBytes,
            ];

            if ($lowerPath === 'login.html') {
                $loginHtml = $content;
            }
        }

        if ($loginHtml === null) {
            throw new DomainException('MISSING_ORIGINAL_LOGIN_HTML: Complete original HotSpot file listing must contain login.html.');
        }

        $this->assertNotSampleHtml($loginHtml);

        usort($normalizedFiles, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $manifest = array_map(
            static fn (array $f): array => [
                'path' => $f['path'],
                'sha256' => $f['sha256'],
                'size_bytes' => $f['size_bytes'],
            ],
            $normalizedFiles
        );

        $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $manifestSha256 = hash('sha256', $manifestJson);

        if (isset($discovery['manifest_sha256']) && trim((string) $discovery['manifest_sha256']) !== '') {
            $declaredManifestSha = strtolower(trim((string) $discovery['manifest_sha256']));
            if (! hash_equals($manifestSha256, $declaredManifestSha)) {
                throw new DomainException('BASELINE_HASH_MISMATCH: Declared manifest_sha256 does not match canonical file manifest digest.');
            }
        }

        $compatibility = $this->evaluateVersionCompatibility(
            $observedVersion,
            (string) ($router->routeros_generation ?? '')
        );

        $observedAtUtc = trim((string) ($discovery['observed_at_utc'] ?? ''));
        if ($observedAtUtc === '') {
            $observedAtUtc = gmdate('c');
        }

        $transportMode = trim((string) ($discovery['transport_mode'] ?? 'OBSERVED_READ_ONLY_DISCOVERY'));
        if ($transportMode === '') {
            $transportMode = 'OBSERVED_READ_ONLY_DISCOVERY';
        }

        return [
            'observed_router_identity' => $observedIdentity,
            'observed_routeros_version' => $observedVersion,
            'observed_storage_path' => $storagePath,
            'local_auth_mode' => $localAuthMode,
            'observed_at_utc' => $observedAtUtc,
            'transport_mode' => $transportMode,
            'login_html' => $loginHtml,
            'files' => $normalizedFiles,
            'manifest' => $manifest,
            'manifest_sha256' => $manifestSha256,
            'compatibility' => $compatibility,
        ];
    }

    /**
     * Resolve the separate baseline recovery key material (independent of primary DB dump key / APP_KEY where configured).
     *
     * @return array{key_bytes: string, key_ref: string, isolation_mode: string}
     */
    public function resolveRecoveryKey(?array $overrideConfig = null): array
    {
        $cfg = $overrideConfig ?? [
            'encryption_key_file' => function_exists('config') ? (string) config('wifi_roam.backup_policy.encryption_key_file', '') : '',
            'encryption_key' => function_exists('config') ? (string) config('wifi_roam.backup_policy.encryption_key', '') : '',
            'encryption_key_ref' => function_exists('config') ? (string) config('wifi_roam.backup_policy.encryption_key_ref', 'external-owner-vault:key-v1') : 'external-owner-vault:key-v1',
            'app_key' => function_exists('config') ? (string) config('app.key', '') : '',
            'app_env' => function_exists('config') ? (string) config('app.env', 'production') : 'production',
        ];

        $keyRef = trim((string) ($cfg['encryption_key_ref'] ?? 'external-owner-vault:key-v1'));
        if ($keyRef === '') {
            $keyRef = 'external-owner-vault:key-v1';
        }

        $keyFile = trim((string) ($cfg['encryption_key_file'] ?? ''));
        if ($keyFile !== '') {
            if (! is_file($keyFile) || ! is_readable($keyFile)) {
                throw new DomainException("RECOVERY_KEY_UNAVAILABLE: Configured baseline recovery key file '{$keyFile}' is missing or unreadable.");
            }
            $rawSecret = trim((string) file_get_contents($keyFile));
            if ($rawSecret === '') {
                throw new DomainException("RECOVERY_KEY_UNAVAILABLE: Configured baseline recovery key file '{$keyFile}' is empty.");
            }

            return [
                'key_bytes' => hash('sha256', 'wifi-roam:hotspot-baseline-v1:'.$rawSecret, true),
                'key_ref' => $keyRef,
                'isolation_mode' => 'SEPARATE_EXTERNAL_KEY_FILE',
            ];
        }

        $envKey = trim((string) ($cfg['encryption_key'] ?? ''));
        if ($envKey !== '') {
            return [
                'key_bytes' => hash('sha256', 'wifi-roam:hotspot-baseline-v1:'.$envKey, true),
                'key_ref' => $keyRef,
                'isolation_mode' => 'SEPARATE_ENV_RECOVERY_KEY',
            ];
        }

        $appEnv = strtolower(trim((string) ($cfg['app_env'] ?? 'production')));
        if ($appEnv === 'production') {
            throw new DomainException('RECOVERY_KEY_UNAVAILABLE: Separate BACKUP_ENCRYPTION_KEY_FILE or BACKUP_ENCRYPTION_KEY is required in production for encrypted ORIGINAL_BASELINE storage.');
        }

        $appKey = (string) ($cfg['app_key'] ?? '');
        if ($appKey === '') {
            throw new DomainException('RECOVERY_KEY_UNAVAILABLE: No recovery key material available.');
        }

        return [
            'key_bytes' => hash_hmac('sha256', 'wifi-roam:hotspot-baseline-recovery-subkey-v1', $appKey, true),
            'key_ref' => $keyRef.'#derived-nonprod',
            'isolation_mode' => 'DERIVED_NONPROD_RECOVERY_SUBKEY',
        ];
    }

    /**
     * Encrypt a canonical baseline JSON payload using AES-256-GCM with AAD binding to profile/router/partner/kind.
     *
     * @return array{encrypted_payload: string, payload_sha256: string, key_ref: string, isolation_mode: string}
     */
    public function encryptBaselineEnvelope(
        string $canonicalPayloadJson,
        string $aadContext,
        ?array $overrideConfig = null,
    ): array {
        $key = $this->resolveRecoveryKey($overrideConfig);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $canonicalPayloadJson,
            'aes-256-gcm',
            $key['key_bytes'],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aadContext,
            16
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new DomainException('BASELINE_ENCRYPTION_FAILED: Unable to encrypt ORIGINAL_BASELINE payload with AES-256-GCM.');
        }

        $envelope = json_encode([
            'format' => self::ENVELOPE_FORMAT,
            'cipher' => 'aes-256-gcm',
            'key_ref' => $key['key_ref'],
            'isolation_mode' => $key['isolation_mode'],
            'aad' => $aadContext,
            'iv_b64' => base64_encode($iv),
            'tag_b64' => base64_encode($tag),
            'ciphertext_b64' => base64_encode($ciphertext),
        ], JSON_THROW_ON_ERROR);

        return [
            'encrypted_payload' => $envelope,
            'payload_sha256' => hash('sha256', $canonicalPayloadJson),
            'key_ref' => $key['key_ref'],
            'isolation_mode' => $key['isolation_mode'],
        ];
    }

    /**
     * Encode binary assets without replacing or transcoding any router bytes.
     * Key order is preserved so the pre-operation read-back remains exact.
     *
     * @param  list<array<string, mixed>>  $files
     * @return list<array<string, mixed>>
     */
    public function encodeSnapshotFiles(array $files): array
    {
        return array_map(static function (array $file): array {
            $encoded = [];
            foreach ($file as $key => $value) {
                if ($key === 'content') {
                    if (! is_string($value)) {
                        throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Snapshot file content must be bytes.');
                    }
                    $encoded['content_b64'] = base64_encode($value);
                } else {
                    $encoded[$key] = $value;
                }
            }

            return $encoded;
        }, $files);
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function decodeBinarySnapshot(array $payload): array
    {
        $files = $payload['files'] ?? null;
        if (! is_array($files) || ! array_is_list($files) || count($files) > self::MAX_BASELINE_FILES
            || ! is_string($payload['login_html_b64'] ?? null) || array_key_exists('login_html', $payload)) {
            throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Invalid binary snapshot structure.');
        }

        $payload['login_html'] = $this->decodeSnapshotBytes($payload['login_html_b64']);
        unset($payload['login_html_b64']);
        $totalBytes = 0;
        $decoded = [];
        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['content_b64'] ?? null) || array_key_exists('content', $file)) {
                throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Invalid binary snapshot file.');
            }
            $entry = [];
            foreach ($file as $key => $value) {
                if ($key === 'content_b64') {
                    $bytes = $this->decodeSnapshotBytes($value);
                    $totalBytes += strlen($bytes);
                    if ($totalBytes > self::MAX_BASELINE_TOTAL_BYTES) {
                        throw new DomainException('BASELINE_TOTAL_LIMIT_EXCEEDED: Binary snapshot exceeds the safe byte limit.');
                    }
                    $entry['content'] = $bytes;
                } else {
                    $entry[$key] = $value;
                }
            }
            $decoded[] = $entry;
        }
        $payload['files'] = $decoded;

        return $payload;
    }

    private function decodeSnapshotBytes(string $encoded): string
    {
        if (strlen($encoded) > 4 * (int) ceil(self::MAX_SINGLE_FILE_BYTES / 3)) {
            throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Encoded file exceeds the safe byte limit.');
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) > self::MAX_SINGLE_FILE_BYTES || base64_encode($bytes) !== $encoded) {
            throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Invalid canonical base64 file bytes.');
        }

        return $bytes;
    }

    /**
     * Decrypt and verify an AES-256-GCM baseline envelope against expected AAD and payload SHA-256.
     *
     * @return array<string, mixed>
     */
    public function decryptAndVerifyBaselineEnvelope(
        string $encryptedPayload,
        string $expectedPayloadSha256,
        string $expectedAadContext,
        ?array $overrideConfig = null,
    ): array {
        $envelope = json_decode($encryptedPayload, true);
        if (! is_array($envelope) || ($envelope['format'] ?? null) !== self::ENVELOPE_FORMAT) {
            throw new DomainException('CORRUPT_OR_UNSUPPORTED_BASELINE_ENVELOPE: Snapshot payload is not a valid AES-256-GCM baseline envelope.');
        }

        if (! isset($envelope['aad']) || ! hash_equals($expectedAadContext, (string) $envelope['aad'])) {
            throw new DomainException('BASELINE_SCOPE_MISMATCH: Snapshot AAD context does not match target profile/router/partner scope.');
        }

        $iv = base64_decode((string) ($envelope['iv_b64'] ?? ''), true);
        $tag = base64_decode((string) ($envelope['tag_b64'] ?? ''), true);
        $ciphertext = base64_decode((string) ($envelope['ciphertext_b64'] ?? ''), true);

        if ($iv === false || $tag === false || $ciphertext === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new DomainException('CORRUPT_BASELINE_ENVELOPE: Snapshot cryptographic parameters are invalid.');
        }

        $key = $this->resolveRecoveryKey($overrideConfig);
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $key['key_bytes'],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $expectedAadContext
        );

        if ($plaintext === false) {
            throw new DomainException('BASELINE_DECRYPTION_FAILED: Snapshot failed AES-256-GCM authentication or key verification.');
        }

        if (! hash_equals($expectedPayloadSha256, hash('sha256', $plaintext))) {
            throw new DomainException('BASELINE_HASH_MISMATCH: Decrypted snapshot payload does not match stored payload_sha256.');
        }

        $decoded = json_decode($plaintext, true);
        if (! is_array($decoded)) {
            throw new DomainException('CORRUPT_BASELINE_PAYLOAD: Decrypted snapshot payload is not valid JSON.');
        }

        if (($decoded['schema_version'] ?? null) === self::BINARY_SNAPSHOT_SCHEMA) {
            return $this->decodeBinarySnapshot($decoded);
        }

        // Immutable legacy snapshots retain their original envelope and hash.
        return $decoded;
    }
}
