<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_accounting_observations', function (Blueprint $table): void {
            $table->uuid('receipt_uuid')->nullable()->unique()->after('id');
            $table->string('acct_session_id', 96)->nullable()->after('roaming_session_id');
            $table->dateTime('event_timestamp_utc', 6)->nullable()->after('anomaly_flag');
            $table->string('processing_status', 32)->default('ACCEPTED')->index()->after('event_timestamp_utc');
        });
    }

    public function down(): void
    {
        Schema::table('raw_accounting_observations', function (Blueprint $table): void {
            $table->dropColumn(['receipt_uuid', 'acct_session_id', 'event_timestamp_utc', 'processing_status']);
        });
    }
};
