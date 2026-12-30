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
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('billing_voucher_id')->nullable();
            $table->uuid('billing_lease_token')->nullable();
            $table->dateTime('billing_lease_until_utc', 6)->nullable();
            $table->index(['event_type', 'status', 'id'], 'ix_billing_outbox_pending');
            $table->index(['billing_voucher_id', 'event_type', 'status', 'id'], 'ix_billing_outbox_voucher_order');
        });

        // Derive the ordering scope from the authoritative accepted record, not
        // from arbitrary historic payload fields. Invalid legacy rows stay null.
        DB::statement("UPDATE outbox_events AS o JOIN accepted_usage_records AS u ON o.idempotency_key = CONCAT('usage:', u.id) SET o.billing_voucher_id = u.voucher_id WHERE o.event_type = 'usage.accepted.v1'");
    }

    public function down(): void
    {
        // The application/worker must be quiesced before rollback.
        if (DB::table('outbox_events')->whereNotNull('billing_lease_token')->where('billing_lease_until_utc', '>', now('UTC'))->exists()) {
            throw new RuntimeException('Active billing leases exist; quiesce workers before rollback.');
        }

        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex('ix_billing_outbox_pending');
            $table->dropIndex('ix_billing_outbox_voucher_order');
            $table->dropColumn(['billing_voucher_id', 'billing_lease_token', 'billing_lease_until_utc']);
        });
    }
};
