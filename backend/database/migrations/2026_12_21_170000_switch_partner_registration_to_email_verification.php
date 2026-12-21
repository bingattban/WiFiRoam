<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'email_verified_at_utc')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('email_verified_at_utc')->nullable()->after('email');
            });
        }

        if (Schema::hasTable('partners') && ! Schema::hasColumn('partners', 'email')) {
            Schema::table('partners', function (Blueprint $table): void {
                $table->string('email', 160)->nullable()->index()->after('coverage_areas');
            });
        }

        if (Schema::hasTable('partner_registration_requests')) {
            Schema::table('partner_registration_requests', function (Blueprint $table): void {
                if (! Schema::hasColumn('partner_registration_requests', 'email')) {
                    $table->string('email', 160)->nullable()->index()->after('password_hash');
                }
                if (! Schema::hasColumn('partner_registration_requests', 'email_verified_at_utc')) {
                    $table->timestamp('email_verified_at_utc')->nullable()->after('otp_delivery_channel');
                }
            });
        }
    }

    public function down(): void
    {
        // Non-destructive upgrade migration
    }
};
