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
        Schema::table('users', function (Blueprint $table): void {
            $table->dateTime('customer_status_review_at_utc')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('customer_status_review_at_utc')->orWhere('status', 'SECURITY_SUSPENDED')->exists()) {
            throw new RuntimeException('Cannot discard customer suspension review state. Use reviewed recovery.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('customer_status_review_at_utc');
        });
    }
};
