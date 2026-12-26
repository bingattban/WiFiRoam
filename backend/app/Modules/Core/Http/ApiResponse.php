<?php

declare(strict_types=1);

namespace App\Modules\Core\Http;

use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiResponse
{
    /**
     * @param  array<string, mixed>|object|null  $data
     */
    public static function ok(array|object|null $data, int $status = 200, ?Request $request = null): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'meta' => [
                'correlation_id' => $request?->attributes->get('correlation_id'),
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function error(
        string $code,
        string $message,
        int $status = 400,
        array $details = [],
        ?Request $request = null,
    ): JsonResponse {
        $safeMessage = SecretRedactor::redactText($message) ?? $message;

        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $safeMessage,
                'details' => $details,
                'correlation_id' => $request?->attributes->get('correlation_id'),
            ],
        ], $status);
    }
}
