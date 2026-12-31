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
        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->foreignId('network_id')->nullable()->constrained('networks')->restrictOnDelete();
            $table->unsignedBigInteger('network_scope_key')->storedAs('COALESCE(network_id, 0)');
            $table->unique(['network_scope_key', 'partner_id', 'package_id', 'version_number'], 'uq_tariff_network_partner_package_ver');
            $table->index(['partner_id', 'package_id', 'network_id', 'approval_status', 'effective_from_utc'], 'ix_tariff_effective_scope');
            $table->dropUnique('uq_tariff_partner_package_ver');
        });
        Schema::table('commission_rule_versions', function (Blueprint $table): void {
            $table->foreignId('network_id')->nullable()->constrained('networks')->restrictOnDelete();
            $table->index(['scope_type', 'currency_code', 'partner_id', 'package_id', 'network_id', 'effective_from_utc'], 'ix_commission_effective_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('tariff_versions')->whereNotNull('network_id')->exists()
            || DB::table('commission_rule_versions')->whereNotNull('network_id')->exists()) {
            throw new RuntimeException('Network-specific billing history exists; use verified recovery or a forward migration instead.');
        }
        Schema::table('commission_rule_versions', function (Blueprint $table): void {
            $table->dropIndex('ix_commission_effective_scope');
            $table->dropConstrainedForeignId('network_id');
        });
        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->unique(['partner_id', 'package_id', 'version_number'], 'uq_tariff_partner_package_ver');
            $table->dropUnique('uq_tariff_network_partner_package_ver');
            $table->dropColumn('network_scope_key');
            $table->dropIndex('ix_tariff_effective_scope');
            $table->dropConstrainedForeignId('network_id');
        });
    }
};
