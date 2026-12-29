<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Narrow-scope Google Drive OAuth 2.0 adapter for ADR-013 optional external backups.
 *
 * Strictly enforces:
 * - OAuth 2.0 Authorization Code flow (never captures Google account passwords)
 * - Narrow scope: https://www.googleapis.com/auth/drive.file
 * - Unknown quota returned as null when provider is unconfigured or unreachable
 * - Token revocation on disconnect NEVER deletes stored backup files
 */
final class GoogleDriveOAuthAdapter
{
    public function isConfigured(): bool
    {
        $clientId = trim((string) config('wifi_roam.backup_policy.google_oauth.client_id', ''));
        $clientSecret = trim((string) config('wifi_roam.backup_policy.google_oauth.client_secret', ''));
        $redirectUri = trim((string) config('wifi_roam.backup_policy.google_oauth.redirect_uri', ''));

        return $clientId !== '' && $clientSecret !== '' && $redirectUri !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function buildAuthorizationUrl(string $state): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_NOT_CONFIGURED');
        }

        $authEndpoint = (string) config('wifi_roam.backup_policy.google_oauth.auth_endpoint', 'https://accounts.google.com/o/oauth2/v2/auth');
        $scope = trim((string) config('wifi_roam.backup_policy.google_oauth.scope', 'https://www.googleapis.com/auth/drive.file'));
        if ($scope !== 'https://www.googleapis.com/auth/drive.file') {
            throw new RuntimeException('GOOGLE_DRIVE_SCOPE_MUST_BE_NARROW_DRIVE_FILE');
        }

        $params = [
            'client_id' => (string) config('wifi_roam.backup_policy.google_oauth.client_id'),
            'redirect_uri' => (string) config('wifi_roam.backup_policy.google_oauth.redirect_uri'),
            'response_type' => 'code',
            'scope' => $scope,
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state,
        ];

        return [
            'authorization_url' => $authEndpoint.'?'.http_build_query($params),
            'scope' => $params['scope'],
        ];
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_in: int}
     */
    public function exchangeCode(string $code): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_NOT_CONFIGURED');
        }

        $tokenEndpoint = (string) config('wifi_roam.backup_policy.google_oauth.token_endpoint', 'https://oauth2.googleapis.com/token');
        $response = Http::asForm()->timeout(15)->post($tokenEndpoint, [
            'code' => $code,
            'client_id' => (string) config('wifi_roam.backup_policy.google_oauth.client_id'),
            'client_secret' => (string) config('wifi_roam.backup_policy.google_oauth.client_secret'),
            'redirect_uri' => (string) config('wifi_roam.backup_policy.google_oauth.redirect_uri'),
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_TOKEN_EXCHANGE_FAILED');
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_EMPTY_ACCESS_TOKEN');
        }
        $accessToken = (string) ($json['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_EMPTY_ACCESS_TOKEN');
        }

        $refreshToken = isset($json['refresh_token']) && is_string($json['refresh_token'])
            ? $json['refresh_token']
            : null;
        $expiresIn = isset($json['expires_in']) ? max(60, (int) $json['expires_in']) : 3600;

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $expiresIn,
        ];
    }

    /** @return array{access_token: string, expires_in: int} */
    public function refreshAccessToken(string $refreshToken): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_NOT_CONFIGURED');
        }

        $response = Http::asForm()->timeout(15)->post((string) config('wifi_roam.backup_policy.google_oauth.token_endpoint'), [
            'client_id' => (string) config('wifi_roam.backup_policy.google_oauth.client_id'),
            'client_secret' => (string) config('wifi_roam.backup_policy.google_oauth.client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('GOOGLE_DRIVE_OAUTH_REFRESH_FAILED');
        }

        return ['access_token' => $token, 'expires_in' => max(60, (int) $response->json('expires_in', 3600))];
    }

    /** Return independently observed metadata, never a guessed object identity. */
    public function getOwnedFile(string $accessToken, string $fileId): ?array
    {
        $base = rtrim((string) config('wifi_roam.backup_policy.google_oauth.drive_api_base'), '/');
        $response = Http::withToken($accessToken)->timeout(15)->get($base.'/files/'.rawurlencode($fileId), [
            'fields' => 'id,name,parents,ownedByMe,trashed,sha256Checksum',
        ]);
        $data = $response->json();

        return $response->successful() && is_array($data) && ($data['ownedByMe'] ?? false) === true
            && ($data['trashed'] ?? true) === false ? $data : null;
    }

    /**
     * Query Google Drive storage quota & account identity.
     * Returns null when unavailable so callers display "unknown" rather than fabricating space.
     *
     * @return array{used_bytes: ?int, available_bytes: ?int, account_email: ?string, account_id: ?string}|null
     */
    public function fetchQuotaAndAccount(string $accessToken): ?array
    {
        $base = rtrim((string) config('wifi_roam.backup_policy.google_oauth.drive_api_base', 'https://www.googleapis.com/drive/v3'), '/');
        try {
            $response = Http::withToken($accessToken)
                ->timeout(10)
                ->get($base.'/about', ['fields' => 'storageQuota,user']);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        $quota = is_array($json['storageQuota'] ?? null) ? $json['storageQuota'] : [];
        $limit = isset($quota['limit']) && is_numeric($quota['limit']) ? (int) $quota['limit'] : null;
        $usage = isset($quota['usage']) && is_numeric($quota['usage']) ? (int) $quota['usage'] : null;
        $available = ($limit !== null && $usage !== null) ? max(0, $limit - $usage) : null;

        $email = is_array($json['user'] ?? null) && is_string($json['user']['emailAddress'] ?? null)
            ? $json['user']['emailAddress']
            : null;

        return [
            'used_bytes' => $usage,
            'available_bytes' => $available,
            'account_email' => $email,
            'account_id' => is_string($json['user']['permissionId'] ?? null) ? $json['user']['permissionId'] : null,
        ];
    }

    /**
     * Upload an already-encrypted backup artifact to Google Drive and verify its identity.
     *
     * @return array{file_id: string, sha256: ?string, size_bytes: int}
     */
    public function uploadEncryptedBackup(
        string $accessToken,
        string $localPath,
        string $filename,
        ?string $folderId = null
    ): array {
        if (! is_file($localPath) || ! is_readable($localPath)) {
            throw new RuntimeException('LOCAL_BACKUP_FILE_UNREADABLE');
        }

        $contents = file_get_contents($localPath);
        if ($contents === false) {
            throw new RuntimeException('LOCAL_BACKUP_FILE_READ_FAILED');
        }

        $uploadBase = rtrim((string) config('wifi_roam.backup_policy.google_oauth.drive_upload_base', 'https://www.googleapis.com/upload/drive/v3'), '/');
        $metadata = ['name' => $filename];
        if ($folderId !== null && trim($folderId) !== '') {
            $metadata['parents'] = [trim($folderId)];
        }

        $boundary = 'wifi_roam_'.bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\n"
            ."Content-Type: application/json; charset=UTF-8\r\n\r\n"
            .json_encode($metadata, JSON_THROW_ON_ERROR)."\r\n"
            ."--{$boundary}\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n"
            .$contents."\r\n"
            ."--{$boundary}--";

        $response = Http::withToken($accessToken)
            ->timeout(60)
            ->withHeaders(['Content-Type' => "multipart/related; boundary={$boundary}"])
            ->withBody($body, "multipart/related; boundary={$boundary}")
            ->post($uploadBase.'/files?uploadType=multipart&fields=id,name,sha256Checksum,size');

        if (! $response->successful()) {
            $errBody = strtolower($response->body());
            if ($response->status() === 401) {
                throw new RuntimeException('GOOGLE_DRIVE_UNAUTHORIZED_TOKEN');
            }
            if ($response->status() === 403 && (str_contains($errBody, 'storagequotaexceeded') || str_contains($errBody, 'quotaexceeded'))) {
                throw new RuntimeException('GOOGLE_DRIVE_QUOTA_EXCEEDED');
            }
            throw new RuntimeException('GOOGLE_DRIVE_UPLOAD_FAILED');
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('GOOGLE_DRIVE_UPLOAD_MISSING_FILE_ID');
        }
        $fileId = (string) ($json['id'] ?? '');
        if ($fileId === '') {
            throw new RuntimeException('GOOGLE_DRIVE_UPLOAD_MISSING_FILE_ID');
        }

        return [
            'file_id' => $fileId,
            'sha256' => isset($json['sha256Checksum']) && is_string($json['sha256Checksum'])
                ? strtolower($json['sha256Checksum'])
                : null,
            'size_bytes' => isset($json['size']) && is_numeric($json['size'])
                ? (int) $json['size']
                : strlen($contents),
        ];
    }

    /**
     * Download an already-encrypted backup or companion artifact from Google Drive into a protected
     * local staging path (0600) and verify its SHA-256 digest against expected metadata (File 017 / ADR-013).
     *
     * @return array{local_path: string, sha256: string, size_bytes: int}
     */
    public function downloadEncryptedFile(
        string $accessToken,
        string $fileId,
        string $destinationPath,
        ?string $expectedSha256 = null,
    ): array {
        $base = rtrim((string) config('wifi_roam.backup_policy.google_oauth.drive_api_base', 'https://www.googleapis.com/drive/v3'), '/');
        $response = Http::withToken($accessToken)
            ->timeout(120)
            ->get($base.'/files/'.rawurlencode($fileId), ['alt' => 'media']);

        if (! $response->successful()) {
            if ($response->status() === 401) {
                throw new RuntimeException('GOOGLE_DRIVE_UNAUTHORIZED_TOKEN');
            }
            if ($response->status() === 404) {
                throw new RuntimeException('GOOGLE_DRIVE_FILE_NOT_FOUND');
            }
            throw new RuntimeException('GOOGLE_DRIVE_DOWNLOAD_FAILED');
        }

        $bytes = $response->body();
        if ($bytes === '') {
            throw new RuntimeException('GOOGLE_DRIVE_DOWNLOAD_EMPTY');
        }

        $actualSha256 = hash('sha256', $bytes);
        if ($expectedSha256 !== null && trim($expectedSha256) !== '' && ! hash_equals(strtolower(trim($expectedSha256)), $actualSha256)) {
            throw new RuntimeException('GOOGLE_DRIVE_RETRIEVAL_CORRUPT_CHECKSUM');
        }

        $dir = dirname($destinationPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $tmpPath = $destinationPath.'.part.'.bin2hex(random_bytes(6));
        if (file_put_contents($tmpPath, $bytes) === false) {
            @unlink($tmpPath);
            throw new RuntimeException('GOOGLE_DRIVE_RETRIEVAL_WRITE_FAILED');
        }
        @chmod($tmpPath, 0600);
        if (! @rename($tmpPath, $destinationPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('GOOGLE_DRIVE_RETRIEVAL_RENAME_FAILED');
        }

        return [
            'local_path' => $destinationPath,
            'sha256' => $actualSha256,
            'size_bytes' => strlen($bytes),
        ];
    }

    /**
     * Delete a pruned excess snapshot from Google Drive (ONLY invoked AFTER a newer replacement is verified).
     */
    public function deleteFile(string $accessToken, string $fileId): bool
    {
        $base = rtrim((string) config('wifi_roam.backup_policy.google_oauth.drive_api_base', 'https://www.googleapis.com/drive/v3'), '/');
        try {
            $response = Http::withToken($accessToken)->timeout(15)->delete($base.'/files/'.rawurlencode($fileId));

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Revoke OAuth token without deleting any stored backup files.
     */
    public function revokeToken(string $token): bool
    {
        $revokeEndpoint = (string) config('wifi_roam.backup_policy.google_oauth.revoke_endpoint', 'https://oauth2.googleapis.com/revoke');
        try {
            $response = Http::asForm()->timeout(10)->post($revokeEndpoint, ['token' => $token]);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function maskEmail(?string $email): ?string
    {
        if ($email === null || trim($email) === '' || ! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', trim($email), 2);
        $prefix = substr($local, 0, min(2, strlen($local)));

        return $prefix.'***@'.$domain;
    }
}
