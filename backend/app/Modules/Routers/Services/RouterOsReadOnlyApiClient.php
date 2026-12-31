<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Routers\Contracts\RouterOsReadOnlyApiSession;
use DomainException;
use SensitiveParameter;
use Throwable;

/**
 * API-SSL only; the caller authorizes the destination and per-device pin.
 * No raw device replies, credentials, shell commands or TLS bypass.
 */
class RouterOsReadOnlyApiClient
{
    public function connect(string $ip, string $fingerprint, string $username, #[SensitiveParameter] string $password): RouterOsReadOnlyApiSession
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
            || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $username) !== 1
            || $password === '' || strlen($password) > 256) {
            throw new DomainException('HOTSPOT_MANAGEMENT_CONFIG_INVALID: Invalid API-SSL identity configuration.');
        }

        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $ip,
            // Self-signed device certificates are allowed only when the exact
            // enrolled fingerprint and certificate IP identity both match.
            'allow_self_signed' => true,
            'peer_fingerprint' => ['sha256' => $fingerprint],
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'disable_compression' => true,
        ]]);

        $socket = @stream_socket_client('tls://'.$ip.':8729', $errorCode, $errorMessage, 5.0, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new DomainException('HOTSPOT_MANAGEMENT_UNREACHABLE: API-SSL connection or verified device certificate failed.');
        }

        try {
            return new RouterOsReadOnlyApiConnection($socket, $username, $password);
        } catch (Throwable $e) {
            if (is_resource($socket)) {
                fclose($socket);
            }
            throw $e;
        }
    }
}
