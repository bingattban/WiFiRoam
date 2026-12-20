<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_update_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run_uuid')->unique();
            $table->enum('operation_type', ['UPDATE', 'IMAGE_ROLLBACK', 'SCHEMA_RECOVERY']);
            $table->enum('status', [
                'PENDING',
                'PREFLIGHT_FAILED',
                'LOCKED_CONFLICT',
                'BLOCKED_SAFETY',
                'RUNNING',
                'SUCCEEDED',
                'FAILED',
                'ROLLED_BACK',
            ])->default('PENDING');
            $table->string('from_version', 32);
            $table->string('target_version', 32);
            $table->string('release_tag', 64);
            $table->char('artifact_sha256', 64)->nullable();
            $table->string('provenance_issuer', 160)->nullable();
            $table->string('backup_manifest_ref', 255)->nullable();
            $table->char('backup_sha256', 64)->nullable();
            $table->boolean('backup_encrypted')->default(false);
            $table->boolean('backup_verified')->default(false);
            $table->unsignedInteger('pre_update_pending_outbox_count')->default(0);
            $table->boolean('post_update_health_passed')->default(false);
            $table->boolean('schema_compatible')->default(true);
            $table->foreignId('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_summary')->nullable();
            $table->json('redacted_audit_json');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['operation_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_update_runs');
    }
};
