<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->string('pricing_basis', 32)->default('PER_GB')->after('version_number'); // PER_GB | TIME_ONLY_APPROVED
            $table->decimal('rate_per_hour', 18, 4)->nullable()->after('rate_per_gb');
            $table->string('approval_status', 24)->default('APPROVED')->after('approved_by_user_id'); // DRAFT | APPROVED
            $table->index(['approval_status', 'effective_from_utc']);
        });

        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->foreignId('network_id')->nullable()->after('partner_id')->constrained('networks')->restrictOnDelete();
            $table->unsignedBigInteger('voucher_id')->nullable()->after('accepted_usage_id')->index();
            $table->unsignedInteger('billable_seconds')->default(0)->after('billable_bytes');
            $table->decimal('platform_commission_amount', 18, 4)->default(0)->after('gross_amount');
            $table->decimal('net_partner_amount', 18, 4)->nullable()->after('platform_commission_amount');
            $table->foreignId('commission_rule_version_id')->nullable()->after('tariff_version_id')->constrained('commission_rule_versions')->restrictOnDelete();
            $table->json('calculation_snapshot_json')->nullable()->after('currency_code');
            $table->index(['voucher_id', 'partner_id', 'tariff_version_id'], 'idx_entitlement_cumulative_key');
        });
    }

    public function down(): void
    {
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->dropIndex('idx_entitlement_cumulative_key');
            $table->dropForeign(['commission_rule_version_id']);
            $table->dropForeign(['network_id']);
            $table->dropColumn([
                'network_id',
                'voucher_id',
                'billable_seconds',
                'platform_commission_amount',
                'net_partner_amount',
                'commission_rule_version_id',
                'calculation_snapshot_json',
            ]);
        });

        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->dropIndex(['approval_status', 'effective_from_utc']);
            $table->dropColumn(['pricing_basis', 'rate_per_hour', 'approval_status']);
        });
    }
};
