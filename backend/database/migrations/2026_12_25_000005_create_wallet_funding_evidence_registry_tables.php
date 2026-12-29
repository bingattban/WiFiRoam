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
        Schema::create('wallet_funding_evidence_registry', function (Blueprint $table): void {
            $table->id();
            $table->char('funding_identity_hash', 64)->unique('wfer_identity_hash_uniq');
            $table->string('payment_method', 32);
            $table->string('provider_namespace', 128);
            $table->string('receiving_account_normalized', 64);
            $table->string('external_reference_raw', 128);
            $table->string('external_reference_normalized', 128);
            $table->string('internal_receipt_id', 64)->nullable()->unique('wfer_internal_receipt_uniq');
            $table->date('payment_date')->nullable();
            $table->decimal('amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->string('status', 24)->default('RESERVED')->index('idx_wfer_status'); // RESERVED | CONSUMED | REVERSED
            $table->string('source_type', 48)->default('RECHARGE_REQUEST'); // RECHARGE_REQUEST | ADMIN_DIRECT_FUNDING
            $table->foreignId('recharge_request_id')
                ->nullable()
                ->unique('wfer_recharge_request_uniq')
                ->constrained('customer_wallet_recharge_requests', 'id', 'wfer_recharge_req_fk')
                ->restrictOnDelete();
            $table->foreignId('customer_user_id')
                ->constrained('users', 'id', 'wfer_customer_fk')
                ->restrictOnDelete();
            $table->foreignId('wallet_id')
                ->constrained('customer_wallets', 'id', 'wfer_wallet_fk')
                ->restrictOnDelete();
            $table->foreignId('wallet_transaction_id')
                ->nullable()
                ->unique('wfer_wallet_tx_uniq')
                ->constrained('customer_wallet_transactions', 'id', 'wfer_wallet_tx_fk')
                ->restrictOnDelete();
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->unique('wfer_journal_entry_uniq')
                ->constrained('journal_entries', 'id', 'wfer_je_fk')
                ->restrictOnDelete();
            $table->foreignId('verified_by_user_id')
                ->constrained('users', 'id', 'wfer_verified_by_fk')
                ->restrictOnDelete();
            $table->dateTime('verified_at_utc', 6);
            $table->foreignId('reversed_by_user_id')
                ->nullable()
                ->constrained('users', 'id', 'wfer_reversed_by_fk')
                ->restrictOnDelete();
            $table->dateTime('reversed_at_utc', 6)->nullable();
            $table->text('reversal_reason')->nullable();
            $table->string('reversal_idempotency_key', 128)->nullable()->unique('wfer_reversal_idem_uniq');
            $table->foreignId('reversal_wallet_transaction_id')
                ->nullable()
                ->unique('wfer_rev_wallet_tx_uniq')
                ->constrained('customer_wallet_transactions', 'id', 'wfer_rev_wallet_tx_fk')
                ->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')
                ->nullable()
                ->unique('wfer_rev_je_uniq')
                ->constrained('journal_entries', 'id', 'wfer_rev_je_fk')
                ->restrictOnDelete();
            $table->longText('metadata_json')->nullable();
            $table->timestamps();

            $table->index(
                ['payment_method', 'provider_namespace', 'external_reference_normalized'],
                'idx_wfer_method_provider_ref'
            );
            $table->index(['customer_user_id', 'status'], 'idx_wfer_customer_status');
            $table->index(['status', 'created_at'], 'idx_wfer_status_created');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE wallet_funding_evidence_registry ADD CONSTRAINT chk_wfer_positive_amount CHECK (amount > 0)'
            );
        }

        Schema::create('wallet_funding_duplicate_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('flag_type', 48)->index('idx_wfdf_type');
            $table->string('severity', 16)->default('HIGH'); // WARNING | HIGH | CRITICAL
            $table->string('status', 24)->default('OPEN')->index('idx_wfdf_status'); // OPEN | REVIEWED_DISMISSED | CONFIRMED_DUPLICATE
            $table->foreignId('recharge_request_id')
                ->nullable()
                ->constrained('customer_wallet_recharge_requests', 'id', 'wfdf_req_fk')
                ->restrictOnDelete();
            $table->foreignId('conflicting_recharge_request_id')
                ->nullable()
                ->constrained('customer_wallet_recharge_requests', 'id', 'wfdf_conflict_req_fk')
                ->restrictOnDelete();
            $table->foreignId('conflicting_registry_id')
                ->nullable()
                ->constrained('wallet_funding_evidence_registry', 'id', 'wfdf_conflict_reg_fk')
                ->restrictOnDelete();
            $table->foreignId('customer_user_id')
                ->constrained('users', 'id', 'wfdf_customer_fk')
                ->restrictOnDelete();
            $table->foreignId('conflicting_customer_user_id')
                ->nullable()
                ->constrained('users', 'id', 'wfdf_conflict_cust_fk')
                ->restrictOnDelete();
            $table->char('evidence_uuid', 36)->nullable();
            $table->char('sha256_checksum', 64)->nullable()->index('idx_wfdf_sha256');
            $table->char('funding_identity_hash', 64)->nullable()->index('idx_wfdf_identity_hash');
            $table->longText('details_json')->nullable();
            $table->foreignId('reviewed_by_user_id')
                ->nullable()
                ->constrained('users', 'id', 'wfdf_reviewed_by_fk')
                ->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->index(['recharge_request_id', 'status'], 'idx_wfdf_req_status');
            $table->index(['customer_user_id', 'status'], 'idx_wfdf_cust_status');
        });

        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->string('normalized_provider_namespace', 128)->nullable()->after('provider_account_masked');
            $table->string('normalized_payment_reference', 128)->nullable()->after('normalized_provider_namespace');
            $table->char('funding_identity_hash', 64)->nullable()->after('normalized_payment_reference')->index('idx_cwrr_funding_identity');
            $table->string('internal_receipt_id', 64)->nullable()->after('funding_identity_hash')->unique('cwrr_internal_receipt_uniq');
            $table->unsignedInteger('duplicate_flag_count')->default(0)->after('evidence_count');
            $table->boolean('has_suspicious_evidence')->default(false)->after('duplicate_flag_count');
            $table->foreignId('funding_registry_id')
                ->nullable()
                ->after('journal_entry_id')
                ->constrained('wallet_funding_evidence_registry', 'id', 'cwrr_funding_reg_fk')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->dropForeign('cwrr_funding_reg_fk');
            $table->dropUnique('cwrr_internal_receipt_uniq');
            $table->dropIndex('idx_cwrr_funding_identity');
            $table->dropColumn([
                'normalized_provider_namespace',
                'normalized_payment_reference',
                'funding_identity_hash',
                'internal_receipt_id',
                'duplicate_flag_count',
                'has_suspicious_evidence',
                'funding_registry_id',
            ]);
        });

        Schema::dropIfExists('wallet_funding_duplicate_flags');
        Schema::dropIfExists('wallet_funding_evidence_registry');
    }
};
