<?php

declare(strict_types=1);

namespace App\Modules\Audit\Services;

use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditLogger
{
    /**
     * Append a redacted immutable audit log entry (A42).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $action,
        ?int $actorUserId = null,
        ?string $actorRole = null,
        ?int $partnerId = null,
        ?string $targetType = null,
        ?string $targetId = null,
        ?string $reasonCode = null,
        array $metadata = [],
        ?Request $request = null,
    ): void {
        DB::table('audit_logs')->insert([
            'correlation_id' => $request?->attributes->get('correlation_id'),
            'actor_user_id' => $actorUserId,
            'actor_role' => $actorRole,
            'partner_id' => $partnerId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reason_code' => $reasonCode,
            'metadata_redacted_json' => json_encode(SecretRedactor::redact($metadata)),
            'ip_address' => $request?->ip(),
            'created_at_utc' => now('UTC'),
        ]);
    }
}
