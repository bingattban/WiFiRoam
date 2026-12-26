<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->date('payment_date')->nullable()->after('payment_reference');
            $table->string('provider_name', 128)->nullable()->after('payment_date');
            $table->string('provider_account_masked', 64)->nullable()->after('provider_name');
            $table->boolean('evidence_required')->default(false)->after('provider_account_masked');
            $table->unsignedInteger('evidence_count')->default(0)->after('evidence_required');
            $table->string('decision', 24)->nullable()->after('status');
            $table->text('rejection_reason')->nullable()->after('review_notes');
            $table->string('financial_transaction_reference', 128)->nullable()->after('rejection_reason');
            $table->boolean('receipt_verified_by_admin')->default(false)->after('financial_transaction_reference');
            $table->foreignId('under_review_by_user_id')
                ->nullable()
                ->after('reviewed_by_user_id')
                ->constrained('users', 'id', 'cwrr_under_review_by_fk')
                ->restrictOnDelete();
            $table->dateTime('under_review_at_utc', 6)->nullable()->after('under_review_by_user_id');
            $table->dateTime('cancelled_at_utc', 6)->nullable()->after('reviewed_at_utc');
        });

        Schema::create('customer_wallet_recharge_evidences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recharge_request_id')
                ->constrained('customer_wallet_recharge_requests', 'id', 'cwre_request_fk')
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->constrained('users', 'id', 'cwre_user_fk')
                ->restrictOnDelete();
            $table->char('storage_uuid', 36)->unique('cwre_storage_uuid_uniq');
            $table->string('storage_disk', 64)->default('recharge_evidence');
            $table->string('storage_path', 255)->unique('cwre_storage_path_uniq');
            $table->string('original_filename_sanitized', 160);
            $table->string('detected_mime_type', 64);
            $table->string('file_extension', 16);
            $table->unsignedBigInteger('file_size_bytes');
            $table->char('sha256_checksum', 64)->index('idx_cwre_sha256');
            $table->string('malware_scan_status', 32)->default('SKIPPED_UNAVAILABLE');
            $table->string('malware_scan_engine', 64)->nullable();
            $table->dateTime('malware_scanned_at_utc', 6)->nullable();
            $table->boolean('is_locked')->default(false);
            $table->dateTime('locked_at_utc', 6)->nullable();
            $table->foreignId('uploaded_by_user_id')
                ->constrained('users', 'id', 'cwre_uploaded_by_fk')
                ->restrictOnDelete();
            $table->dateTime('deleted_at_utc', 6)->nullable();
            $table->foreignId('deleted_by_user_id')
                ->nullable()
                ->constrained('users', 'id', 'cwre_deleted_by_fk')
                ->restrictOnDelete();
            $table->timestamps();

            $table->index(['recharge_request_id', 'deleted_at_utc'], 'idx_cwre_req_active');
            $table->index(['user_id', 'created_at'], 'idx_cwre_user_created');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE customer_wallet_recharge_evidences ADD CONSTRAINT chk_cwre_positive_size CHECK (file_size_bytes > 0)'
            );
        }

        Schema::create('customer_wallet_recharge_state_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recharge_request_id')
                ->constrained('customer_wallet_recharge_requests', 'id', 'cwrsh_request_fk')
                ->restrictOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->foreignId('actor_user_id')
                ->constrained('users', 'id', 'cwrsh_actor_fk')
                ->restrictOnDelete();
            $table->string('actor_role', 64)->nullable();
            $table->text('reason')->nullable();
            $table->longText('metadata_json')->nullable();
            $table->dateTime('transitioned_at_utc', 6);

            $table->index(['recharge_request_id', 'transitioned_at_utc'], 'idx_cwrsh_req_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_wallet_recharge_state_history');
        Schema::dropIfExists('customer_wallet_recharge_evidences');

        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->dropForeign('cwrr_under_review_by_fk');
            $table->dropColumn([
                'payment_date',
                'provider_name',
                'provider_account_masked',
                'evidence_required',
                'evidence_count',
                'decision',
                'rejection_reason',
                'financial_transaction_reference',
                'receipt_verified_by_admin',
                'under_review_by_user_id',
                'under_review_at_utc',
                'cancelled_at_utc',
            ]);
        });
    }
};
