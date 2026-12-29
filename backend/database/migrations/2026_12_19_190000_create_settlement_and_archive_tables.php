<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_statements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('statement_uuid')->unique();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('accounting_period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->enum('lifecycle_status', ['OPEN', 'UNDER_REVIEW', 'RECONCILED', 'ARCHIVED'])->default('OPEN');
            $table->enum('payment_status', ['UNPAID', 'PARTIAL', 'PAID'])->default('UNPAID');
            $table->unsignedBigInteger('total_confirmed_bytes')->default(0);
            $table->decimal('gross_entitlement_amount', 18, 4)->default(0);
            $table->decimal('adjustments_amount', 18, 4)->default(0);
            $table->decimal('holds_amount', 18, 4)->default(0);
            $table->decimal('net_payable_amount', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('reconciled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('archived_at_utc', 6)->nullable();
            $table->timestamps();

            $table->unique(['partner_id', 'accounting_period_id'], 'uq_statement_partner_period');
        });

        Schema::create('payout_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('monthly_statement_id')->nullable()->constrained('monthly_statements')->restrictOnDelete();
            $table->string('reason_code', 64);
            $table->text('explanation_text');
            $table->decimal('held_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->enum('status', ['ACTIVE', 'RELEASED', 'CONFIRMED_FRAUD'])->default('ACTIVE');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('settlement_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('monthly_statement_id')->constrained('monthly_statements')->restrictOnDelete();
            $table->string('payment_reference', 128);
            $table->decimal('amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->dateTime('paid_at_utc', 6);
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('statement_archives', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('monthly_statement_id')->unique()->constrained('monthly_statements')->restrictOnDelete();
            $table->longText('snapshot_json');
            $table->char('snapshot_sha256', 64);
            $table->foreignId('archived_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('archived_at_utc', 6);
        });

        Schema::create('statement_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('origin_statement_id')->constrained('monthly_statements')->restrictOnDelete();
            $table->foreignId('target_open_period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->string('reason_code', 64);
            $table->decimal('delta_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at_utc', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_adjustments');
        Schema::dropIfExists('statement_archives');
        Schema::dropIfExists('settlement_payments');
        Schema::dropIfExists('payout_holds');
        Schema::dropIfExists('monthly_statements');
    }
};
