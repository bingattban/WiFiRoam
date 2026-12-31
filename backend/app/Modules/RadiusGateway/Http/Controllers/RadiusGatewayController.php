<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Http\Controllers;

use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Routers\Services\DeviceAvailabilityService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RadiusGatewayController
{
    public function __construct(
        private readonly QuotaRoamingEngine $roaming,
        private readonly UsageAccountingEngine $accounting,
        private readonly SafeHandoverService $handover,
        private readonly DeviceAvailabilityService $availability,
    ) {}

    public function authorize(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedGatewayCall($request)) {
            return response()->json(['Reply-Message' => 'Unauthorized internal gateway call'], 401);
        }

        $nasSourceIp = $this->extractAndValidateNasSourceIp($request, $sourceIpError);
        if ($sourceIpError !== null) {
            return response()->json(['Reply-Message' => $sourceIpError], 401);
        }

        // Step 009: Defense-in-depth PAP-only wire auth policy; reject CHAP/MS-CHAP/EAP explicitly.
        $authMethod = $request->input('auth_method');
        $requirePapOnly = app()->environment('production') || (bool) config('wifi_roam.radius.require_pap_only', false);
        $authMethodInvalid = $authMethod === null
            ? $requirePapOnly
            : (! is_string($authMethod) || strtoupper(trim($authMethod)) !== 'PAP');

        if ($authMethodInvalid
            || $this->parseStrictBooleanFlag($request->input('chap_present'))
            || $this->parseStrictBooleanFlag($request->input('mschap_present'))
            || $this->parseStrictBooleanFlag($request->input('eap_present'))) {
            return response()->json(['Reply-Message' => 'UNSUPPORTED_AUTH_METHOD_PAP_ONLY'], 401);
        }

        $sessionId = $request->input('acct_session_id');
        $stationId = $request->input('calling_station_id');
        if (! is_string($sessionId) || ($stationId !== null && ! is_string($stationId))
            || ! is_string($request->input('nas_id', ''))
            || ! is_string($request->input('username', ''))
            || ($request->input('password') !== null && ! is_string($request->input('password')))) {
            return response()->json(['Reply-Message' => 'INVALID_SESSION_IDENTITY'], 401);
        }

        try {
            $result = $this->roaming->authorize(
                nasIdentifier: (string) $request->input('nas_id', ''),
                username: (string) $request->input('username', ''),
                password: (string) $request->input('password', ''),
                acctSessionId: $sessionId,
                callingStationId: $stationId === '' ? null : $stationId,
                nasSourceIp: $nasSourceIp,
            );
        } catch (Throwable) {
            return response()->json(['Reply-Message' => 'AUTHORITATIVE_DECISION_UNAVAILABLE'], 503);
        }

        if ($result['decision'] !== 'ACCEPT') {
            return response()->json(['Reply-Message' => $result['reason_code']], 401);
        }

        $this->observeRadiusContact($request, $nasSourceIp, 'RADIUS_AUTH');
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

        $nasSourceIp = $this->extractAndValidateNasSourceIp($request, $sourceIpError);
        if ($sourceIpError !== null) {
            return response()->json([
                'accepted' => false,
                'anomaly_flag' => $sourceIpError,
                'processing_status' => 'REJECTED_'.$sourceIpError,
            ], 422);
        }

        // Reject malformed attribute types before any cast or Class normalization.
        // An array Class must never downgrade correlation to NAS session ID alone.
        foreach (['nas_id', 'acct_session_id', 'status_type', 'class_token', 'terminate_cause', 'event_timestamp_utc'] as $field) {
            $raw = $request->input($field);
            if ($raw !== null && ! is_string($raw)) {
                return response()->json([
                    'accepted' => false,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => 'MALFORMED_PACKET',
                    'receipt_uuid' => null,
                    'processing_status' => 'REJECTED_MALFORMED',
                ], 422);
            }
        }

        // FreeRADIUS sends decimal strings; missing/empty not-present counters
        // are zero, but malformed supplied values must never be coerced to zero.
        $counters = [];
        foreach (['in_octets', 'in_gigawords', 'out_octets', 'out_gigawords', 'session_time'] as $field) {
            $raw = $request->input($field);
            if ($raw === null || $raw === '') {
                $counters[$field] = 0;

                continue;
            }

            if ((! is_int($raw) && (! is_string($raw) || ! ctype_digit($raw)))
                || (float) $raw < 0 || (float) $raw > 4_294_967_295) {
                return response()->json([
                    'accepted' => false,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => 'MALFORMED_PACKET',
                    'receipt_uuid' => null,
                    'processing_status' => 'REJECTED_MALFORMED',
                ], 422);
            }

            $counters[$field] = (int) $raw;
        }

        $wireTimestamp = $request->input('event_timestamp_epoch');
        $wireDelay = $request->input('acct_delay_time');
        foreach ([$wireTimestamp, $wireDelay] as $wireValue) {
            if ($wireValue !== null && $wireValue !== ''
                && ((! is_int($wireValue) && (! is_string($wireValue) || ! ctype_digit($wireValue)))
                    || (float) $wireValue < 0 || (float) $wireValue > 4_294_967_295)) {
                return response()->json([
                    'accepted' => false,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => 'MALFORMED_PACKET',
                    'receipt_uuid' => null,
                    'processing_status' => 'REJECTED_MALFORMED',
                ], 422);
            }
        }
        $eventTimestamp = $request->input('event_timestamp_utc') ? (string) $request->input('event_timestamp_utc') : null;
        if ($wireTimestamp !== null && $wireTimestamp !== '' && (int) $wireTimestamp > 0) {
            $eventTimestamp = Carbon::createFromTimestampUTC((int) $wireTimestamp)->toIso8601String();
        }

        $result = $this->accounting->ingest(
            nasIdentifier: (string) $request->input('nas_id', ''),
            acctSessionId: (string) $request->input('acct_session_id', ''),
            statusType: (string) $request->input('status_type', ''),
            inputOctets: $counters['in_octets'],
            inputGigawords: $counters['in_gigawords'],
            outputOctets: $counters['out_octets'],
            outputGigawords: $counters['out_gigawords'],
            sessionTimeSeconds: $counters['session_time'],
            classToken: $this->normalizeClassToken($request->input('class_token')),
            terminateCause: $request->input('terminate_cause') ? (string) $request->input('terminate_cause') : null,
            eventTimestampUtc: $eventTimestamp,
            nasSourceIp: $nasSourceIp,
            acctDelayTimeSeconds: $wireDelay === null || $wireDelay === '' ? null : (int) $wireDelay,
        );

        if ($result['accepted']) {
            $this->observeRadiusContact($request, $nasSourceIp, 'RADIUS_ACCT');
        }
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

    /**
     * Normalize RFC 2865 Class attribute echoed by FreeRADIUS rlm_rest (%{Class} expands octets as 0x... hex).
     */
    private function normalizeClassToken(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        if ($raw === '') {
            return null;
        }

        if (str_starts_with(strtolower($raw), '0x')) {
            $hex = substr($raw, 2);
            if ($hex !== '' && strlen($hex) % 2 === 0 && ctype_xdigit($hex)) {
                $decoded = hex2bin($hex);
                if (is_string($decoded) && $decoded !== '' && ctype_print($decoded)) {
                    return $decoded;
                }
            }
        }

        return $raw;
    }

    private function extractAndValidateNasSourceIp(Request $request, ?string &$errorCode): ?string
    {
        $errorCode = null;
        $raw = $request->input('nas_src_ip');
        if ($raw !== null && ! is_string($raw)) {
            $errorCode = 'INVALID_NAS_SOURCE_IP';

            return null;
        }
        $trimmed = is_string($raw) ? trim($raw) : '';

        if ($trimmed === '') {
            if ((bool) config('wifi_roam.radius.require_nas_source_ip', false) || app()->isProduction()) {
                $errorCode = 'NAS_SOURCE_IP_REQUIRED';
            }

            return null;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
            $errorCode = 'INVALID_NAS_SOURCE_IP';

            return null;
        }

        return $trimmed;
    }

    private function observeRadiusContact(Request $request, ?string $nasSourceIp, string $source): void
    {
        if ($nasSourceIp === null) {
            return;
        }
        try {
            $this->availability->recordRadiusContact((string) $request->input('nas_id', ''), $nasSourceIp, $source);
        } catch (Throwable) {
            // Telemetry cannot reverse a previously committed quota or accounting decision.
            Log::warning('Unable to record verified RADIUS contact.');
        }
    }

    private function isAuthorizedGatewayCall(Request $request): bool
    {
        $expected = (string) config('wifi_roam.radius_internal_token', '');
        $provided = (string) $request->header('X-Radius-Internal-Token', '');

        return $expected !== '' && hash_equals($expected, $provided);
    }

    /**
     * Parse boolean wire flags strictly; malformed values fail closed (true = reject).
     */
    private function parseStrictBooleanFlag(mixed $raw): bool
    {
        if ($raw === null || $raw === '') {
            return false;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (! is_int($raw) && ! is_string($raw)) {
            return true;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed === null ? true : $parsed;
    }
}
