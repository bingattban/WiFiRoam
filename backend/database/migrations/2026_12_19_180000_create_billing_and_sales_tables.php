<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tariff_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->decimal('rate_per_gb', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['partner_id', 'package_id', 'version_number'], 'uq_tariff_partner_package_ver');
        });

        Schema::create('commission_rule_versions', function (Blueprint $table): void {
            $table->id();
            $table->enum('scope_type', ['PLATFORM_FEE', 'AGENT_COMMISSION']);
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->decimal('rate_percent', 7, 4)->default(0);
            $table->decimal('fixed_amount', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps();
        });

        Schema::create('partner_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('accepted_usage_id')->unique()->constrained('accepted_usage_records')->restrictOnDelete();
            $table->foreignId('tariff_version_id')->constrained('tariff_versions')->restrictOnDelete();
            $table->foreignId('accounting_period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->unsignedBigInteger('billable_bytes');
            $table->decimal('gross_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->enum('status', ['CONFIRMED', 'ADJUSTED'])->default('CONFIRMED');
            $table->timestamps();

            $table->index(['partner_id', 'accounting_period_id']);
        });

        Schema::create('agents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->string('display_name', 150);
            $table->enum('status', ['ACTIVE', 'SUSPENDED'])->default('ACTIVE');
            $table->decimal('credit_limit', 18, 4)->nullable();
            $table->char('currency_code', 3)->default('YER');
            $table->timestamps();
        });

        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->restrictOnDelete();
            $table->foreignId('voucher_id')->unique()->constrained('vouchers')->restrictOnDelete();
            $table->decimal('gross_amount', 18, 4);
            $table->decimal('commission_amount', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('commission_rule_version_id')->nullable()->constrained('commission_rule_versions')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->dateTime('sold_at_utc', 6);
            $table->timestamps();
        });

        Schema::create('refund_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING');
            $table->string('reason_code', 64);
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_requests');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('partner_entitlements');
        Schema::dropIfExists('commission_rule_versions');
        Schema::dropIfExists('tariff_versions');
    }
};
