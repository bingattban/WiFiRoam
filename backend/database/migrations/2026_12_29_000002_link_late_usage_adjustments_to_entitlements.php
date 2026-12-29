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
        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
        });
        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreignId('linked_entitlement_id')->nullable()->unique()->constrained('partner_entitlements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('statement_adjustments')->whereNotNull('linked_entitlement_id')->orWhereNull('created_by_user_id')->exists()) {
            throw new RuntimeException('Late usage history exists; use a verified recovery or forward migration instead.');
        }

        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->dropForeign(['linked_entitlement_id']);
            $table->dropUnique(['linked_entitlement_id']);
            $table->dropColumn('linked_entitlement_id');
            $table->dropForeign(['created_by_user_id']);
        });
        Schema::table('statement_adjustments', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable(false)->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }
};
