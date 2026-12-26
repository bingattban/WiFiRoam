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
        Schema::create('customer_purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_number', 48)->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained('customer_wallets')->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->foreignId('package_version_id')->constrained('package_versions')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price_amount', 18, 4);
            $table->decimal('total_price_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->string('operation_scope', 64)->default('CUSTOMER_CARD_PURCHASE');
            $table->string('idempotency_key', 128);
            $table->char('request_fingerprint', 64);
            $table->string('status', 24)->default('COMPLETED')->index();
            $table->decimal('wallet_balance_before', 18, 4);
            $table->decimal('wallet_balance_after', 18, 4);
            $table->foreignId('wallet_transaction_id')->unique('cpo_wallet_tx_uniq')->constrained('customer_wallet_transactions', 'id', 'cpo_wallet_tx_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique('cpo_je_uniq')->constrained('journal_entries', 'id', 'cpo_je_fk')->restrictOnDelete();
            $table->dateTime('purchased_at_utc', 6);
            $table->timestamps();

            $table->unique(['user_id', 'operation_scope', 'idempotency_key'], 'uniq_cpo_user_scope_idem');
            $table->index(['user_id', 'purchased_at_utc'], 'idx_cpo_user_purchased');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE customer_purchase_orders ADD CONSTRAINT chk_cpo_positive_qty CHECK (quantity >= 1)'
            );
            DB::statement(
                'ALTER TABLE customer_purchase_orders ADD CONSTRAINT chk_cpo_positive_unit CHECK (unit_price_amount > 0)'
            );
            DB::statement(
                'ALTER TABLE customer_purchase_orders ADD CONSTRAINT chk_cpo_positive_total CHECK (total_price_amount > 0)'
            );
            DB::statement(
                "ALTER TABLE customer_purchase_orders ADD CONSTRAINT chk_cpo_yer_only CHECK (currency_code = 'YER')"
            );
            DB::statement(
                'ALTER TABLE customer_purchase_orders ADD CONSTRAINT chk_cpo_non_negative_after CHECK (wallet_balance_after >= 0)'
            );
        }

        // Extend customer_card_purchases as order items (1 row per allocated card)
        Schema::table('customer_card_purchases', function (Blueprint $table): void {
            $table->foreignId('purchase_order_id')
                ->nullable()
                ->after('id')
                ->constrained('customer_purchase_orders', 'id', 'ccp_purchase_order_fk')
                ->restrictOnDelete();
            $table->unsignedInteger('line_number')
                ->default(1)
                ->after('purchase_order_id');

            // Add non-unique indexes BEFORE dropping unique indexes that back FKs in MariaDB
            $table->index('wallet_transaction_id', 'idx_ccp_wallet_tx');
            $table->index('journal_entry_id', 'idx_ccp_journal_entry');
            $table->index('idempotency_key', 'idx_ccp_idempotency_key');
            $table->index(['purchase_order_id', 'line_number'], 'idx_ccp_order_line');
        });

        Schema::table('customer_card_purchases', function (Blueprint $table): void {
            $table->dropUnique('customer_card_purchases_wallet_transaction_id_unique');
            $table->dropUnique('customer_card_purchases_journal_entry_id_unique');
            $table->dropUnique('customer_card_purchases_idempotency_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_card_purchases', function (Blueprint $table): void {
            $table->unique('wallet_transaction_id', 'customer_card_purchases_wallet_transaction_id_unique');
            $table->unique('journal_entry_id', 'customer_card_purchases_journal_entry_id_unique');
            $table->unique('idempotency_key', 'customer_card_purchases_idempotency_key_unique');
        });

        Schema::table('customer_card_purchases', function (Blueprint $table): void {
            $table->dropForeign('ccp_purchase_order_fk');
            $table->dropIndex('idx_ccp_order_line');
            $table->dropIndex('idx_ccp_idempotency_key');
            $table->dropIndex('idx_ccp_journal_entry');
            $table->dropIndex('idx_ccp_wallet_tx');
            $table->dropColumn(['purchase_order_id', 'line_number']);
        });

        Schema::dropIfExists('customer_purchase_orders');
    }
};
