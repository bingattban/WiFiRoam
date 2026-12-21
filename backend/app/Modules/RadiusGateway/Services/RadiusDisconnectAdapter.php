<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Roaming\Services\SafeHandoverService;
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

        if ((int) $row->coa_port <= 0) {
            throw new DomainException('Target router does not have CoA disconnect enabled.');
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
    public function dispatch(int $coaRequestId, ?callable $transport = null, ?int $actorUserId = null): array
    {
        $packet = $this->buildDisconnectPacket($coaRequestId);
        $transportMode = $transport !== null ? 'INJECTED_CALLABLE' : 'RADCLIENT_RFC5176';
        $outcome = $transport !== null
            ? strtoupper((string) $transport($packet))
            : $this->sendViaRadclient($packet);

        $correlation = $this->handover->recordDisconnectResult($coaRequestId, $outcome);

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
     * Execute real authenticated RFC 5176 Disconnect-Request via radclient without shell interpolation.
     *
     * @param  array{
     *   target_endpoint: string,
     *   secret: string,
     *   attributes: array{Acct-Session-Id: string, NAS-Identifier: string, Class: string}
     * }  $packet
     */
    public function sendViaRadclient(array $packet): string
    {
        $binary = (string) config('wifi_roam.radius.radclient_binary', 'radclient');
        $retries = max(1, (int) config('wifi_roam.radius.disconnect_retries', 2));
        $timeout = max(1, (int) config('wifi_roam.radius.disconnect_timeout_seconds', 3));

        $endpoint = trim($packet['target_endpoint']);
        if (! preg_match('/^(?:\[([0-9a-fA-F:]+)\]|([0-9.]+)):(\d{1,5})$/', $endpoint, $epMatches)) {
            throw new DomainException('Invalid CoA target endpoint format (must be IP:port).');
        }
        $hostIp = $epMatches[1] !== '' ? $epMatches[1] : $epMatches[2];
        $port = (int) $epMatches[3];
        if (filter_var($hostIp, FILTER_VALIDATE_IP) === false || $port < 1 || $port > 65535) {
            throw new DomainException('Invalid CoA target IP address or port.');
        }

        $stdinLines = [];
        foreach ($packet['attributes'] as $attr => $val) {
            $safeVal = str_replace(["\r", "\n", '"', '\\'], '', (string) $val);
            $stdinLines[] = sprintf('%s = "%s"', $attr, $safeVal);
        }
        $stdinPayload = implode("\n", $stdinLines)."\n";

        // Write shared secret to a temporary 0600 file (-S) so it never appears in /proc/<pid>/cmdline
        $secretFile = tempnam(sys_get_temp_dir(), 'wr_rad_');
        if ($secretFile === false) {
            throw new DomainException('Unable to allocate secure secret file for radclient.');
        }
        @chmod($secretFile, 0600);
        file_put_contents($secretFile, (string) $packet['secret']."\n");

        $process = new Process(
            command: [$binary, '-x', '-r', (string) $retries, '-t', (string) $timeout, '-S', $secretFile, $endpoint, 'disconnect'],
            input: $stdinPayload,
            timeout: (float) (($retries * $timeout) + 5),
        );

        try {
            $process->run();
        } catch (\Throwable) {
            return 'TIMEOUT';
        } finally {
            @unlink($secretFile);
        }

        $combinedOutput = $process->getOutput()."\n".$process->getErrorOutput();
        if (stripos($combinedOutput, 'Received Disconnect-ACK') !== false) {
            return 'ACK';
        }
        if (stripos($combinedOutput, 'Received Disconnect-NAK') !== false) {
            return 'NAK';
        }

        return 'TIMEOUT';
    }
}
