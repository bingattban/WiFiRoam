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
        Schema::create('voucher_quotas', function (Blueprint $table): void {
            $table->foreignId('voucher_id')->primary()->constrained('vouchers')->restrictOnDelete();
            $table->unsignedBigInteger('total_bytes_granted')->default(0);
            $table->unsignedBigInteger('confirmed_bytes_consumed')->default(0);
            $table->unsignedBigInteger('active_bytes_reserved')->default(0);
            $table->unsignedBigInteger('uncertain_bytes_locked')->default(0);
            $table->unsignedInteger('total_seconds_granted')->default(0);
            $table->unsignedInteger('confirmed_seconds_consumed')->default(0);
            $table->unsignedInteger('active_seconds_reserved')->default(0);
            $table->unsignedInteger('uncertain_seconds_locked')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE voucher_quotas ADD CONSTRAINT chk_voucher_quotas_bounds CHECK (confirmed_bytes_consumed + active_bytes_reserved + uncertain_bytes_locked <= total_bytes_granted)'
            );
        }

        Schema::create('quota_reservations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reservation_uuid')->unique();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->unsignedBigInteger('reserved_bytes')->default(0);
            $table->unsignedInteger('reserved_seconds')->default(0);
            $table->string('state', 32)->default('ACTIVE')->index(); // ACTIVE | UNCERTAIN | RELEASED_VERIFIED | RECONCILED_CONSERVATIVE
            $table->timestamp('created_at_utc')->useCurrent();
            $table->timestamp('closed_at_utc')->nullable();
        });

        // Global single-session relational invariant (A21, A22)
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                "ALTER TABLE quota_reservations ADD COLUMN active_guard_voucher_id BIGINT UNSIGNED AS (IF(state IN ('ACTIVE', 'UNCERTAIN'), voucher_id, NULL)) STORED"
            );
        }
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE quota_reservations ADD UNIQUE KEY uq_quota_reservations_single_global_active (active_guard_voucher_id)'
            );
        }

        Schema::create('roaming_sessions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('session_uuid')->unique();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('reservation_id')->unique()->constrained('quota_reservations')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->string('nas_identifier', 64);
            $table->string('acct_session_id', 96);
            $table->string('class_token', 128)->unique();
            $table->string('calling_station_id', 64)->nullable();
            $table->string('state', 32)->default('ACTIVE')->index(); // ACTIVE | UNCERTAIN | CLOSED_VERIFIED | CLOSED_RECONCILED
            $table->unsignedBigInteger('last_accepted_octets')->default(0);
            $table->unsignedInteger('last_accepted_seconds')->default(0);
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('last_interim_at_utc', 6)->nullable();
            $table->dateTime('stopped_at_utc', 6)->nullable();
            $table->string('terminate_cause', 64)->nullable();
            $table->index(['router_id', 'acct_session_id']);
        });

        Schema::create('quota_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('quota_reservations')->restrictOnDelete();
            $table->string('entry_type', 32); // RESERVE | CONSUME_DELTA | LOCK_UNCERTAIN | RELEASE | RECONCILE
            $table->bigInteger('bytes_delta');
            $table->integer('seconds_delta')->default(0);
            $table->string('reason', 128)->nullable();
            $table->timestamp('created_at_utc')->useCurrent();
        });

        Schema::create('coa_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('roaming_session_id')->constrained('roaming_sessions')->restrictOnDelete();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->string('request_type', 32)->default('DISCONNECT');
            $table->string('status', 32)->default('PENDING'); // PENDING | ACK | NAK | TIMEOUT
            $table->string('reason_code', 64)->nullable();
            $table->timestamp('created_at_utc')->useCurrent();
            $table->timestamp('responded_at_utc')->nullable();
        });

        Schema::create('raw_accounting_observations', function (Blueprint $table): void {
            $table->id();
            $table->char('dedup_hash', 64)->unique();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->foreignId('roaming_session_id')->nullable()->constrained('roaming_sessions')->restrictOnDelete();
            $table->string('status_type', 32);
            $table->unsignedBigInteger('input_octets_64')->default(0);
            $table->unsignedBigInteger('output_octets_64')->default(0);
            $table->unsignedInteger('session_time_seconds')->default(0);
            $table->string('anomaly_flag', 48)->nullable();
            $table->timestamp('received_at_utc')->useCurrent();
        });

        Schema::create('accepted_usage_records', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 191)->unique();
            $table->foreignId('raw_observation_id')->unique()->constrained('raw_accounting_observations')->restrictOnDelete();
            $table->foreignId('roaming_session_id')->constrained('roaming_sessions')->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->foreignId('router_id')->constrained('routers')->restrictOnDelete();
            $table->unsignedBigInteger('delta_bytes');
            $table->unsignedInteger('delta_seconds')->default(0);
            $table->dateTime('observed_at_utc', 6);
            $table->index(['partner_id', 'observed_at_utc']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accepted_usage_records');
        Schema::dropIfExists('raw_accounting_observations');
        Schema::dropIfExists('coa_requests');
        Schema::dropIfExists('quota_ledger_entries');
        Schema::dropIfExists('roaming_sessions');
        Schema::dropIfExists('quota_reservations');
        Schema::dropIfExists('voucher_quotas');
    }
};
