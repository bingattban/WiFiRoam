<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SystemUpdateRun extends Model
{
    protected $table = 'system_update_runs';

    /** @var list<string> */
    protected $fillable = [
        'run_uuid',
        'operation_type',
        'status',
        'from_version',
        'target_version',
        'release_tag',
        'artifact_sha256',
        'provenance_issuer',
        'backup_manifest_ref',
        'backup_sha256',
        'backup_encrypted',
        'backup_verified',
        'pre_update_pending_outbox_count',
        'post_update_health_passed',
        'schema_compatible',
        'initiated_by_user_id',
        'failure_code',
        'failure_summary',
        'redacted_audit_json',
        'started_at_utc',
        'completed_at_utc',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'backup_encrypted' => 'boolean',
            'backup_verified' => 'boolean',
            'post_update_health_passed' => 'boolean',
            'schema_compatible' => 'boolean',
            'redacted_audit_json' => 'array',
            'started_at_utc' => 'datetime',
            'completed_at_utc' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }
}
