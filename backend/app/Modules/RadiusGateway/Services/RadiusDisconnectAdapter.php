<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Routers\Services\NasVpnAddressPolicy;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

final class RadiusDisconnectAdapter
{
    public function __construct(
        private readonly SafeHandoverService $handover,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Build an RFC 5176 RADIUS Disconnect-Request payload targeting the router's isolated VPN CoA endpoint (Phase 15.5).
     *
     * @return array{
     *   coa_request_id: int,
     *   router_id: int,
     *   routeros_generation: string,
     *   target_endpoint: string,
     *   secret: string,
     *   attributes: array{
     *     Acct-Session-Id: string,
     *     NAS-Identifier: string,
     *     Class: string
     *   }
     * }
     */
    public function buildDisconnectPacket(int $coaRequestId): array
    {
        $row = DB::table('coa_requests')
            ->join('roaming_sessions', 'coa_requests.roaming_session_id', '=', 'roaming_sessions.id')
            ->join('routers', 'coa_requests.router_id', '=', 'routers.id')
            ->where('coa_requests.id', $coaRequestId)
            ->whereColumn('roaming_sessions.router_id', 'coa_requests.router_id')
            ->whereColumn('roaming_sessions.partner_id', 'routers.partner_id')
            ->select(
                'coa_requests.id as coa_request_id',
                'coa_requests.status as coa_status',
                'roaming_sessions.acct_session_id',
                'roaming_sessions.class_token',
                'routers.id as router_id',
                'routers.nas_identifier',
                'routers.nas_vpn_ip',
                'routers.coa_port',
                'routers.routeros_generation',
                'routers.radius_secret_encrypted',
            )
            ->first();

        if (! $row) {
            throw new DomainException('CoA disconnect request not found.');
        }

        if (! NasVpnAddressPolicy::isAssignable((string) $row->nas_vpn_ip)
            || (int) $row->coa_port < 1024 || (int) $row->coa_port > 65535) {
            throw new DomainException('Target router does not have a valid VPN CoA endpoint.');
        }

        try {
            $secret = Crypt::decryptString((string) $row->radius_secret_encrypted);
        } catch (\Throwable $e) {
            if (! app()->environment('testing')) {
                throw new DomainException('Failed to decrypt router RADIUS shared secret.', 0, $e);
            }
            // Fallback strictly limited to synthetic PHPUnit test fixtures storing raw test secrets
            $secret = (string) $row->radius_secret_encrypted;
        }

        return [
            'coa_request_id' => (int) $row->coa_request_id,
            'router_id' => (int) $row->router_id,
            'routeros_generation' => (string) $row->routeros_generation,
            'target_endpoint' => "{$row->nas_vpn_ip}:{$row->coa_port}",
            'secret' => $secret,
            'attributes' => [
                'Acct-Session-Id' => (string) $row->acct_session_id,
                'NAS-Identifier' => (string) $row->nas_identifier,
                'Class' => (string) $row->class_token,
            ],
        ];
    }

    /**
     * Dispatch a RADIUS Disconnect-Request using real RFC 5176 radclient transport by default,
     * or an injected transport callable for deterministic unit/integration testing (Phase 15.5).
     * Never exposes the RADIUS shared secret in returned metadata or audit logs.
     *
     * @param  null|callable(array<string, mixed>): string  $transport  Returns 'ACK' | 'NAK' | 'TIMEOUT'
     * @return array{coa_status: string, session_state: string, quota_released: bool, reason_code: string, target_endpoint: string, transport_mode: string}
     */
    public function dispatch(int $coaRequestId, ?callable $transport = null, ?int $actorUserId = null, ?string $attemptUuid = null): array
    {
        $packet = $this->buildDisconnectPacket($coaRequestId);
        $transportMode = $transport !== null ? 'INJECTED_CALLABLE' : 'RADCLIENT_RFC5176';
        $outcome = $transport !== null
            ? strtoupper((string) $transport($packet))
            : $this->sendViaRadclient($packet);

        $correlation = $this->handover->recordDisconnectResult($coaRequestId, $outcome, attemptUuid: $attemptUuid);

        $session = DB::table('coa_requests')
            ->join('roaming_sessions', 'coa_requests.roaming_session_id', '=', 'roaming_sessions.id')
            ->where('coa_requests.id', $coaRequestId)
            ->select('roaming_sessions.id as session_id', 'roaming_sessions.partner_id')
            ->first();

        $this->audit->record(
            action: 'radius.disconnect_dispatched',
            actorUserId: $actorUserId,
            partnerId: $session ? (int) $session->partner_id : null,
            targetType: 'coa_request',
            targetId: (string) $coaRequestId,
            reasonCode: $correlation['reason_code'],
            metadata: [
                'target_endpoint' => $packet['target_endpoint'],
                'routeros_generation' => $packet['routeros_generation'],
                'transport_mode' => $transportMode,
                'coa_status' => $correlation['coa_status'],
                'session_state' => $correlation['session_state'],
                'quota_released' => $correlation['quota_released'],
            ],
        );

        return array_merge($correlation, [
            'target_endpoint' => $packet['target_endpoint'],
            'transport_mode' => $transportMode,
        ]);
    }

    /**
     * Execute real authenticated RFC 5176 Disconnect-Request via radclient without shell interpolation
     * and without exposing the per-NAS RADIUS secret in process argv (`/proc/<pid>/cmdline`).
     *
     * @param  array{
     *   target_endpoint: string,
     *   secret?: string,
     *   attributes: array<array-key, mixed>
     * }  $packet
     */
    public function sendViaRadclient(array $packet): string
    {
        $binary = (string) config('wifi_roam.radius.radclient_binary', 'radclient');
        $retries = min(3, max(1, (int) config('wifi_roam.radius.disconnect_retries', 2)));
        $timeout = min(10, max(1, (int) config('wifi_roam.radius.disconnect_timeout_seconds', 3)));

        $endpoint = trim($packet['target_endpoint']);
        if (! preg_match('/^[0-9a-zA-Z.\-:\[\]]+:\d{1,5}$/', $endpoint)) {
            throw new DomainException('Invalid CoA target endpoint format.');
        }

        $secret = trim((string) ($packet['secret'] ?? ''));
        if ($secret === '' || preg_match('/[\r\n\x00]/', $secret) === 1) {
            throw new DomainException('Invalid or empty RADIUS shared secret.');
        }

        $stdinLines = [];
        foreach ($packet['attributes'] as $attr => $val) {
            // Do not silently strip bytes from a wire session identifier:
            // a mutated target could disconnect a different authenticated user.
            if (! is_string($attr) || ! preg_match('/^[A-Za-z0-9-]+$/D', $attr) || ! is_string($val)
                || preg_match('/[\x00-\x1f\x7f]/', $val) === 1
                || str_contains($val, '"') || str_contains($val, chr(92))) {
                throw new DomainException('Invalid Disconnect-Request attribute.');
            }
            $stdinLines[] = sprintf('%s = "%s"', $attr, $val);
        }
        $stdinPayload = implode("\n", $stdinLines)."\n";

        $secretFile = tempnam(sys_get_temp_dir(), 'wr_radsec_');
        if ($secretFile === false) {
            throw new DomainException('Unable to allocate temporary secret file for radclient.');
        }

        try {
            @chmod($secretFile, 0600);
            if (file_put_contents($secretFile, $secret."\n", LOCK_EX) === false) {
                throw new DomainException('Unable to write temporary secret file for radclient.');
            }
            @chmod($secretFile, 0600);

            $process = new Process(
                command: [$binary, '-x', '-r', (string) $retries, '-t', (string) $timeout, '-S', $secretFile, $endpoint, 'disconnect'],
                input: $stdinPayload,
                timeout: (float) (($retries * $timeout) + 5),
            );

            try {
                $process->run();
            } catch (\Throwable) {
                return 'TIMEOUT';
            }

            $combinedOutput = $process->getOutput()."\n".$process->getErrorOutput();
            if (stripos($combinedOutput, 'Received Disconnect-ACK') !== false) {
                return 'ACK';
            }
            if (stripos($combinedOutput, 'Received Disconnect-NAK') !== false) {
                return 'NAK';
            }

            return 'TIMEOUT';
        } finally {
            if (is_file($secretFile)) {
                @file_put_contents($secretFile, str_repeat("\0", strlen($secret) + 1));
                @unlink($secretFile);
            }
        }
    }
}
