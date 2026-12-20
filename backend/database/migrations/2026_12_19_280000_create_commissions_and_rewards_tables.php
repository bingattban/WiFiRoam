<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_commission_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->unique()->constrained('sales_orders')->restrictOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
            $table->foreignId('commission_rule_version_id')->nullable()->constrained('commission_rule_versions')->restrictOnDelete();
            $table->decimal('gross_sale_amount', 18, 4);
            $table->decimal('commission_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->enum('status', ['EARNED', 'PAID', 'REVERSED'])->default('EARNED');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payout_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamps();

            $table->index(['agent_id', 'status'], 'idx_agent_commissions_agent_status');
        });

        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->string('idempotency_key', 128)->nullable()->unique()->after('id');
            $table->enum('refund_type', ['FULL', 'PARTIAL'])->default('FULL')->after('voucher_id');
            $table->decimal('refunded_amount', 18, 4)->nullable()->after('refund_type');
        });

        Schema::create('promotional_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 160);
            $table->enum('campaign_type', ['FREE_VOUCHER', 'WELCOME_CREDIT', 'PROMO_CAMPAIGN', 'SPONSORED_ALLOWANCE']);
            $table->enum('sponsor_type', ['PLATFORM', 'PARTNER']);
            $table->foreignId('sponsor_partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->foreignId('promotional_budget_id')->constrained('promotional_budgets')->restrictOnDelete();
            $table->foreignId('package_version_id')->constrained('package_versions')->restrictOnDelete();
            $table->unsignedInteger('max_issuances');
            $table->unsignedInteger('issued_count')->default(0);
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->enum('status', ['ACTIVE', 'SUSPENDED', 'EXHAUSTED', 'ENDED'])->default('ACTIVE');
            $table->json('eligibility_rules_json')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('reward_issuances', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->foreignId('campaign_id')->constrained('promotional_campaigns')->restrictOnDelete();
            $table->foreignId('voucher_id')->unique()->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('promotional_budget_id')->constrained('promotional_budgets')->restrictOnDelete();
            $table->string('recipient_ref', 128)->nullable()->index();
            $table->decimal('funded_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('issued_at_utc', 6);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reward_issuances');
        Schema::dropIfExists('promotional_campaigns');

        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['idempotency_key', 'refund_type', 'refunded_amount']);
        });

        Schema::dropIfExists('agent_commission_records');
    }
};
