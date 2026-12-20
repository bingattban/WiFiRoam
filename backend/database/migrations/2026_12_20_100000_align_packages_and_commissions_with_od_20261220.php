<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_versions', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_versions', 'package_model')) {
                $table->string('package_model', 32)->default('DATA_ONLY')->after('version_number');
            }
            if (! Schema::hasColumn('package_versions', 'unlimited_speed')) {
                $table->boolean('unlimited_speed')->default(false)->after('rate_limit_down_kbps');
            }
            if (! Schema::hasColumn('package_versions', 'commercial_activation_approved')) {
                $table->boolean('commercial_activation_approved')->default(false)->after('is_open_plan');
            }
            if (! Schema::hasColumn('package_versions', 'max_financial_exposure')) {
                $table->decimal('max_financial_exposure', 18, 4)->nullable()->after('commercial_activation_approved');
            }
        });

        Schema::table('commission_rule_versions', function (Blueprint $table): void {
            if (! Schema::hasColumn('commission_rule_versions', 'partner_id')) {
                $table->unsignedBigInteger('partner_id')->nullable()->after('agent_id');
                $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
            }
            if (! Schema::hasColumn('commission_rule_versions', 'package_id')) {
                $table->unsignedBigInteger('package_id')->nullable()->after('partner_id');
                $table->foreign('package_id')->references('id')->on('packages')->nullOnDelete();
            }
            if (! Schema::hasColumn('commission_rule_versions', 'commission_basis')) {
                $table->string('commission_basis', 32)->default('CONFIRMED_USAGE')->after('scope_type');
            }
            if (! Schema::hasColumn('commission_rule_versions', 'liable_party')) {
                $table->string('liable_party', 32)->default('PLATFORM')->after('commission_basis');
            }
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_orders', 'external_source_reference')) {
                $table->string('external_source_reference', 128)->nullable()->unique()->after('sale_reference');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            if (Schema::hasColumn('sales_orders', 'external_source_reference')) {
                $table->dropUnique(['external_source_reference']);
                $table->dropColumn('external_source_reference');
            }
        });

        Schema::table('commission_rule_versions', function (Blueprint $table): void {
            if (Schema::hasColumn('commission_rule_versions', 'package_id')) {
                $table->dropForeign(['package_id']);
                $table->dropColumn('package_id');
            }
            if (Schema::hasColumn('commission_rule_versions', 'partner_id')) {
                $table->dropForeign(['partner_id']);
                $table->dropColumn('partner_id');
            }
            if (Schema::hasColumn('commission_rule_versions', 'liable_party')) {
                $table->dropColumn('liable_party');
            }
            if (Schema::hasColumn('commission_rule_versions', 'commission_basis')) {
                $table->dropColumn('commission_basis');
            }
        });

        Schema::table('package_versions', function (Blueprint $table): void {
            foreach (['max_financial_exposure', 'commercial_activation_approved', 'unlimited_speed', 'package_model'] as $col) {
                if (Schema::hasColumn('package_versions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
