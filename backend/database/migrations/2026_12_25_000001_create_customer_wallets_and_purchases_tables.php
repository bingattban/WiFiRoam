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
        Schema::create('customer_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('phone', 32)->nullable()->index();
            $table->string('address', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->char('currency_code', 3)->default('YER');
            $table->decimal('balance', 18, 4)->default(0);
            $table->string('status', 24)->default('ACTIVE')->index(); // ACTIVE | FROZEN
            $table->foreignId('ledger_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->timestamps();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE customer_wallets ADD CONSTRAINT chk_customer_wallet_non_negative CHECK (balance >= 0)'
            );
        }

        Schema::create('customer_wallet_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_id')->constrained('customer_wallets')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 128)->unique();
            $table->string('transaction_type', 32)->index(); // ADMIN_FUNDING | RECHARGE_APPROVAL | CARD_PURCHASE | REVERSAL
            $table->enum('direction', ['CREDIT', 'DEBIT']);
            $table->decimal('amount', 18, 4);
            $table->decimal('balance_before', 18, 4);
            $table->decimal('balance_after', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->string('reference_type', 64);
            $table->string('reference_id', 64);
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);

            $table->index(['user_id', 'created_at']);
            $table->index(['wallet_id', 'id']);
            $table->index(['reference_type', 'reference_id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE customer_wallet_transactions ADD CONSTRAINT chk_cwt_positive_amount CHECK (amount > 0)'
            );
            DB::statement(
                'ALTER TABLE customer_wallet_transactions ADD CONSTRAINT chk_cwt_non_negative_after CHECK (balance_after >= 0)'
            );
        }

        Schema::create('customer_wallet_recharge_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained('customer_wallets')->restrictOnDelete();
            $table->decimal('requested_amount', 18, 4);
            $table->decimal('approved_amount', 18, 4)->nullable();
            $table->char('currency_code', 3)->default('YER');
            $table->string('payment_method', 64)->default('BANK_TRANSFER');
            $table->string('payment_reference', 128);
            $table->text('customer_notes')->nullable();
            $table->string('status', 24)->default('PENDING')->index(); // PENDING | APPROVED | REJECTED
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users', 'id', 'cwrr_reviewed_by_fk')->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('wallet_transaction_id')->nullable()->unique('cwrr_wallet_tx_uniq')->constrained('customer_wallet_transactions', 'id', 'cwrr_wallet_tx_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique('cwrr_je_uniq')->constrained('journal_entries', 'id', 'cwrr_je_fk')->restrictOnDelete();
            $table->string('approval_idempotency_key', 128)->nullable()->unique('cwrr_approval_idem_uniq');
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE customer_wallet_recharge_requests ADD CONSTRAINT chk_cwrr_positive_requested CHECK (requested_amount > 0)'
            );
        }

        Schema::create('customer_card_purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained('customer_wallets')->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->foreignId('package_version_id')->constrained('package_versions')->restrictOnDelete();
            $table->foreignId('voucher_id')->unique()->constrained('vouchers')->restrictOnDelete();
            $table->string('idempotency_key', 128)->unique();
            $table->decimal('price_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->string('status', 24)->default('COMPLETED')->index();
            $table->foreignId('wallet_transaction_id')->unique()->constrained('customer_wallet_transactions')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->dateTime('purchased_at_utc', 6);
            $table->timestamps();

            $table->index(['user_id', 'purchased_at_utc']);
        });

        Schema::create('customer_account_modification_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('requested_name', 120)->nullable();
            $table->string('requested_email', 191)->nullable();
            $table->string('requested_phone', 32)->nullable();
            $table->string('requested_address', 255)->nullable();
            $table->text('reason');
            $table->string('status', 24)->default('PENDING')->index(); // PENDING | APPROVED | REJECTED
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users', 'id', 'camr_reviewed_by_fk')->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_account_modification_requests');
        Schema::dropIfExists('customer_card_purchases');
        Schema::dropIfExists('customer_wallet_recharge_requests');
        Schema::dropIfExists('customer_wallet_transactions');
        Schema::dropIfExists('customer_wallets');
        Schema::dropIfExists('customer_profiles');
    }
};
