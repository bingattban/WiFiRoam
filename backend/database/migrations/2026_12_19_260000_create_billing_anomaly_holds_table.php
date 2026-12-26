<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->string('status', 32)->default('CONFIRMED')->change();
        });

        Schema::create('billing_anomaly_holds', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 140)->unique();
            $table->foreignId('partner_entitlement_id')->constrained('partner_entitlements')->restrictOnDelete();
            $table->foreignId('accepted_usage_id')->constrained('accepted_usage_records')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->string('classification', 48); // COUNTER_INCONSISTENCY, SESSION_ANOMALY, BUDGET_EXPOSURE, DISCREPANCY_REVIEW
            $table->string('status', 32)->default('ACTIVE_HOLD'); // ACTIVE_HOLD, RELEASED, CORRECTED
            $table->decimal('held_gross_amount', 18, 4);
            $table->decimal('held_net_partner_amount', 18, 4);
            $table->char('currency_code', 3)->default('YER');
            $table->string('reason_code', 64);
            $table->text('neutral_summary');
            $table->json('evidence_snapshot_json');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->foreignId('correction_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps();

            $table->index(['partner_id', 'status'], 'idx_billing_anomaly_holds_partner_status');
            $table->index(['partner_entitlement_id', 'status'], 'idx_billing_anomaly_holds_entitlement_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_anomaly_holds');
    }
};
