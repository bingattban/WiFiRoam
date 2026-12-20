<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_policies', function (Blueprint $table): void {
            $table->id();
            $table->boolean('auto_enabled')->default(true);
            $table->unsignedSmallInteger('interval_hours')->default(6);
            $table->unsignedSmallInteger('max_retained_snapshots')->default(20);
            $table->string('naming_timezone', 64)->default('Asia/Aden');
            $table->unsignedSmallInteger('binlog_shipping_interval_minutes')->default(15);
            $table->string('encryption_cipher', 64)->default('aes-256-cbc-pbkdf2');
            $table->string('independent_key_ref', 191)->nullable();
            $table->unsignedSmallInteger('rpo_target_minutes')->default(15);
            $table->unsignedSmallInteger('rto_target_minutes')->default(60);
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('updated_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('backup_provider_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32)->unique()->default('google_drive');
            $table->string('status', 32)->default('DISCONNECTED'); // DISCONNECTED | PENDING_OAUTH | CONNECTED | DEGRADED | REVOKED
            $table->char('oauth_state_hash', 64)->nullable();
            $table->timestamp('oauth_state_expires_at_utc')->nullable();
            $table->string('account_email_masked', 191)->nullable();
            $table->string('folder_id', 191)->nullable();
            $table->text('encrypted_access_token')->nullable();
            $table->text('encrypted_refresh_token')->nullable();
            $table->timestamp('token_expires_at_utc')->nullable();
            $table->unsignedBigInteger('quota_used_bytes')->nullable();
            $table->unsignedBigInteger('quota_available_bytes')->nullable();
            $table->timestamp('quota_observed_at_utc')->nullable();
            $table->string('last_error', 512)->nullable();
            $table->unsignedBigInteger('connected_by_user_id')->nullable();
            $table->timestamp('connected_at_utc')->nullable();
            $table->timestamp('disconnected_at_utc')->nullable();
            $table->timestamps();

            $table->foreign('connected_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('backup_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('snapshot_uuid')->unique();
            $table->string('scope', 32)->default('FULL_DATABASE');
            $table->string('filename', 255);
            $table->string('local_path', 512)->nullable();
            $table->char('local_sha256', 64)->nullable();
            $table->string('local_status', 32)->default('PENDING'); // PENDING | VERIFIED | FAILED
            $table->timestamp('local_verified_at_utc')->nullable();
            $table->string('external_provider', 32)->nullable();
            $table->string('external_file_id', 191)->nullable();
            $table->char('external_sha256', 64)->nullable();
            $table->string('external_status', 32)->default('NOT_CONFIGURED'); // NOT_CONFIGURED | PENDING | VERIFIED | FAILED | DEGRADED
            $table->timestamp('external_verified_at_utc')->nullable();
            $table->string('encryption_cipher', 64)->default('aes-256-cbc-pbkdf2');
            $table->string('key_ref', 191)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->boolean('is_retained')->default(true);
            $table->timestamp('pruned_at_utc')->nullable();
            $table->string('trigger_source', 32)->default('MANUAL'); // MANUAL | SCHEDULED
            $table->unsignedBigInteger('initiated_by_user_id')->nullable();
            $table->string('failure_reason', 512)->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();

            $table->index(['is_retained', 'local_status', 'created_at'], 'bs_retained_local_idx');
            $table->foreign('initiated_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('backup_binlog_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->uuid('checkpoint_uuid')->unique();
            $table->string('binlog_file', 128);
            $table->unsignedBigInteger('binlog_position');
            $table->string('gtid_position', 255)->nullable();
            $table->string('local_path', 512)->nullable();
            $table->char('sha256', 64);
            $table->string('external_status', 32)->default('LOCAL_ONLY'); // LOCAL_ONLY | VERIFIED | FAILED
            $table->string('external_ref', 191)->nullable();
            $table->boolean('chain_valid')->default(true);
            $table->timestamp('shipped_at_utc');
            $table->timestamp('verified_at_utc')->nullable();
            $table->timestamps();

            $table->index(['binlog_file', 'binlog_position'], 'bbc_file_pos_idx');
        });

        Schema::create('backup_recovery_drills', function (Blueprint $table): void {
            $table->id();
            $table->uuid('drill_uuid')->unique();
            $table->unsignedBigInteger('backup_snapshot_id')->nullable();
            $table->string('environment_type', 32)->default('ISOLATED_LOCAL'); // ISOLATED_LOCAL | EXTERNAL_DRIVE
            $table->string('status', 32)->default('RUNNING'); // RUNNING | PASSED | FAILED
            $table->unsignedInteger('measured_rpo_seconds')->nullable();
            $table->unsignedInteger('measured_rto_seconds')->nullable();
            $table->boolean('reconciliation_passed')->default(false);
            $table->json('evidence_json')->nullable();
            $table->unsignedBigInteger('executed_by_user_id')->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();

            $table->foreign('backup_snapshot_id')->references('id')->on('backup_snapshots')->nullOnDelete();
            $table->foreign('executed_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_recovery_drills');
        Schema::dropIfExists('backup_binlog_checkpoints');
        Schema::dropIfExists('backup_snapshots');
        Schema::dropIfExists('backup_provider_connections');
        Schema::dropIfExists('backup_policies');
    }
};
