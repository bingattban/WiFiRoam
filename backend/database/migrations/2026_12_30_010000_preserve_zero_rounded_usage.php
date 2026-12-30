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
        // A zero-rounded accepted usage event is a durable rating record, not a
        // financial journal. No existing journal or entitlement is rewritten.
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->dropForeign(['journal_entry_id']);
        });
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_entry_id')->nullable()->change();
            $table->foreign('journal_entry_id')->references('id')->on('journal_entries')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE partner_entitlements ADD CONSTRAINT chk_entitlement_zero_without_journal CHECK (journal_entry_id IS NOT NULL OR (gross_amount = 0 AND platform_commission_amount = 0 AND net_partner_amount IS NOT NULL AND net_partner_amount = 0))');
    }

    public function down(): void
    {
        if (DB::table('partner_entitlements')->whereNull('journal_entry_id')->exists()) {
            throw new RuntimeException('Zero-rounded usage history exists; use verified recovery or a forward migration instead.');
        }

        DB::statement('ALTER TABLE partner_entitlements DROP CONSTRAINT chk_entitlement_zero_without_journal');
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->dropForeign(['journal_entry_id']);
        });
        Schema::table('partner_entitlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_entry_id')->nullable(false)->change();
            $table->foreign('journal_entry_id')->references('id')->on('journal_entries')->restrictOnDelete();
        });
    }
};
