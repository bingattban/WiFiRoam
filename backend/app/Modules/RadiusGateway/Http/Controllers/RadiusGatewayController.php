<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Http\Controllers;

use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class RadiusGatewayController
{
    public function __construct(
        private readonly QuotaRoamingEngine $roaming,
        private readonly UsageAccountingEngine $accounting,
        private readonly SafeHandoverService $handover,
    ) {}

    public function authorize(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedGatewayCall($request)) {
            return response()->json(['Reply-Message' => 'Unauthorized internal gateway call'], 401);
        }

        try {
            $result = $this->roaming->authorize(
                nasIdentifier: (string) $request->input('nas_id', ''),
                username: (string) $request->input('username', ''),
                password: (string) $request->input('password', ''),
                acctSessionId: (string) $request->input('acct_session_id', 's-'.bin2hex(random_bytes(4))),
                callingStationId: $request->input('calling_station_id') ? (string) $request->input('calling_station_id') : null,
                nasSourceIp: $request->input('nas_src_ip') ? (string) $request->input('nas_src_ip') : null,
            );
        } catch (Throwable) {
            return response()->json(['Reply-Message' => 'AUTHORITATIVE_DECISION_UNAVAILABLE'], 503);
        }

        if ($result['decision'] !== 'ACCEPT') {
            return response()->json(['Reply-Message' => $result['reason_code']], 401);
        }

        $attrs = $result['reply_attributes'];

        $payload = [
            'control:Auth-Type' => 'Accept',
            'reply:Session-Timeout' => $attrs['Session-Timeout'],
            'reply:Acct-Interim-Interval' => $attrs['Acct-Interim-Interval'],
            'reply:Mikrotik-Total-Limit' => $attrs['Mikrotik-Total-Limit'],
            'reply:Mikrotik-Total-Limit-Gigawords' => $attrs['Mikrotik-Total-Limit-Gigawords'],
            'reply:Class' => $attrs['Class'],
        ];

        if (isset($attrs['Mikrotik-Rate-Limit'])) {
            $payload['reply:Mikrotik-Rate-Limit'] = $attrs['Mikrotik-Rate-Limit'];
        }

        return response()->json($payload, 200);
    }

    public function accounting(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedGatewayCall($request)) {
            return response()->json(['error' => 'Unauthorized internal gateway call'], 401);
        }

        $result = $this->accounting->ingest(
            nasIdentifier: (string) $request->input('nas_id', ''),
            acctSessionId: (string) $request->input('acct_session_id', ''),
            statusType: (string) $request->input('status_type', ''),
            inputOctets: (int) $request->input('in_octets', 0),
            inputGigawords: (int) $request->input('in_gigawords', 0),
            outputOctets: (int) $request->input('out_octets', 0),
            outputGigawords: (int) $request->input('out_gigawords', 0),
            sessionTimeSeconds: (int) $request->input('session_time', 0),
            classToken: $request->input('class_token') ? (string) $request->input('class_token') : null,
            terminateCause: $request->input('terminate_cause') ? (string) $request->input('terminate_cause') : null,
            eventTimestampUtc: $request->input('event_timestamp_utc') ? (string) $request->input('event_timestamp_utc') : null,
            nasSourceIp: $request->input('nas_src_ip') ? (string) $request->input('nas_src_ip') : null,
        );

        $statusCode = ($result['anomaly_flag'] ?? null) === 'MALFORMED_PACKET' ? 422 : 200;

        return response()->json($result, $statusCode);
    }

    public function disconnectResult(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedGatewayCall($request)) {
            return response()->json(['error' => 'Unauthorized internal gateway call'], 401);
        }

        $validated = $request->validate([
            'coa_request_id' => ['required', 'integer', 'min:1'],
            'outcome' => ['required', 'string', 'in:ACK,NAK,TIMEOUT'],
            'reason_code' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $this->handover->recordDisconnectResult(
            coaRequestId: (int) $validated['coa_request_id'],
            outcome: (string) $validated['outcome'],
            reasonCode: isset($validated['reason_code']) ? (string) $validated['reason_code'] : null,
        );

        return response()->json($result, 200);
    }

    private function isAuthorizedGatewayCall(Request $request): bool
    {
        $expected = (string) config('wifi_roam.radius_internal_token', '');
        $provided = (string) $request->header('X-Radius-Internal-Token', '');

        return $expected !== '' && hash_equals($expected, $provided);
    }
}
