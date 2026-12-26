<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AuditLogController
{
    /** @var list<string> */
    private const COLUMNS = [
        'id', 'correlation_id', 'actor_user_id', 'actor_role', 'partner_id',
        'action', 'target_type', 'target_id', 'reason_code', 'created_at_utc',
    ];

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['super_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator required.', 403, [], $request);
        }

        $validated = $request->validate([
            'action' => ['sometimes', 'string', 'max:128'],
            'partner_id' => ['sometimes', 'integer', 'min:1'],
            'actor_user_id' => ['sometimes', 'integer', 'min:1'],
            'target_type' => ['sometimes', 'string', 'max:128'],
            'target_id' => ['sometimes', 'string', 'max:64'],
            'correlation_id' => ['sometimes', 'string', 'max:64'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('audit_logs')->select(self::COLUMNS);
        foreach (['action', 'partner_id', 'actor_user_id', 'target_type', 'target_id', 'correlation_id'] as $column) {
            if (isset($validated[$column])) {
                $query->where($column, $validated[$column]);
            }
        }
        if (isset($validated['date_from'], $validated['date_to']) && $validated['date_from'] > $validated['date_to']) {
            throw ValidationException::withMessages(['date_to' => 'End date must not precede start date.']);
        }
        if (isset($validated['date_from'])) {
            $query->where('created_at_utc', '>=', $validated['date_from'].' 00:00:00');
        }
        if (isset($validated['date_to'])) {
            $query->where('created_at_utc', '<=', $validated['date_to'].' 23:59:59');
        }
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 25);
        $result = $query->orderByDesc('id')->simplePaginate($perPage, self::COLUMNS, 'page', $page);

        return ApiResponse::ok([
            'events' => array_map(fn (object $row): array => $this->summary($row), $result->items()),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $result->hasMorePages() && $page < 10000],
        ], 200, $request);
    }

    public function show(Request $request, string $eventId): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['super_admin'])) {
            return ApiResponse::error('FORBIDDEN', 'Super administrator required.', 403, [], $request);
        }

        $row = DB::table('audit_logs')->select([...self::COLUMNS, 'metadata_redacted_json'])->where('id', $eventId)->first();
        if ($row === null) {
            return ApiResponse::error('AUDIT_EVENT_NOT_FOUND', 'Audit event not found.', 404, [], $request);
        }
        $metadata = json_decode((string) $row->metadata_redacted_json, true);
        $safe = is_array($metadata) ? SecretRedactor::redact($metadata) : [];
        array_walk_recursive($safe, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = SecretRedactor::redactText($value);
            }
        });

        return ApiResponse::ok(['event' => [...$this->summary($row), 'metadata' => (object) $safe]], 200, $request);
    }

    /** @return array<string, mixed> */
    private function summary(object $row): array
    {
        // Never expose IP addresses or unredacted metadata.
        return [
            'id' => (int) $row->id,
            'correlation_id' => SecretRedactor::redactText($row->correlation_id),
            'actor_user_id' => $row->actor_user_id !== null ? (int) $row->actor_user_id : null,
            'actor_role' => SecretRedactor::redactText($row->actor_role),
            'partner_id' => $row->partner_id !== null ? (int) $row->partner_id : null,
            'action' => SecretRedactor::redactText($row->action),
            'target_type' => SecretRedactor::redactText($row->target_type),
            'target_id' => SecretRedactor::redactText($row->target_id),
            'reason_code' => SecretRedactor::redactText($row->reason_code),
            'created_at_utc' => Carbon::parse($row->created_at_utc, 'UTC')->toIso8601String(),
        ];
    }
}
