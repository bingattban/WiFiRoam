<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 024 (Durable Outbox and Database Scalability):
 * Additive composite indexes supporting bounded worker polling for:
 * - CustomerStatusEmailService::deliverPending() on notifications
 * - SessionLifecycleRecoveryService::sweepExpiredAndStaleSessions() on roaming_sessions
 *
 * Preserves all existing constraints, unique keys, and isolation guarantees.
 * MariaDB 10.11.19 EXPLAIN/ANALYZE verification is required in CI/staging.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(
                ['event_type', 'channel', 'delivery_status', 'id'],
                'ix_notifications_worker_due',
            );
        });

        Schema::table('roaming_sessions', function (Blueprint $table): void {
            $table->index(
                ['state', 'last_interim_at_utc', 'id'],
                'ix_roaming_sessions_state_interim',
            );
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('ix_notifications_worker_due');
        });

        Schema::table('roaming_sessions', function (Blueprint $table): void {
            $table->dropIndex('ix_roaming_sessions_state_interim');
        });
    }
};
