<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'username')) {
                $table->string('username', 64)->nullable()->unique()->after('name');
            }
            if (! Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 32)->nullable()->index()->after('email');
            }
            if (! Schema::hasColumn('users', 'email_verified_at_utc')) {
                $table->timestamp('email_verified_at_utc')->nullable()->after('email');
            }
        });

        Schema::table('partners', function (Blueprint $table): void {
            if (! Schema::hasColumn('partners', 'owner_name')) {
                $table->string('owner_name', 160)->nullable()->after('display_name_en');
            }
            if (! Schema::hasColumn('partners', 'coverage_areas')) {
                $table->text('coverage_areas')->nullable()->after('owner_name');
            }
            if (! Schema::hasColumn('partners', 'email')) {
                $table->string('email', 160)->nullable()->index()->after('coverage_areas');
            }
            if (! Schema::hasColumn('partners', 'phone')) {
                $table->string('phone', 32)->nullable()->index()->after('email');
            }
            if (! Schema::hasColumn('partners', 'alomqi_account_number')) {
                $table->string('alomqi_account_number', 64)->nullable()->after('phone');
            }
        });

        Schema::create('partner_registration_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('registration_uuid')->unique();
            $table->string('owner_name', 160);
            $table->string('network_name', 160);
            $table->text('coverage_areas');
            $table->string('username', 64)->unique();
            $table->string('password_hash', 255);
            $table->string('email', 160)->index();
            $table->string('phone', 32)->nullable()->index();
            $table->string('alomqi_account_number', 64);
            $table->boolean('accepted_terms')->default(false);
            $table->timestamp('accepted_terms_at_utc')->nullable();
            $table->string('status', 40)->default('PENDING_EMAIL_VERIFICATION')->index();
            $table->string('otp_code_hash', 255)->nullable();
            $table->timestamp('otp_expires_at_utc')->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);
            $table->timestamp('otp_last_sent_at_utc')->nullable();
            $table->string('otp_delivery_channel', 48)->default('email_pending_configuration');
            $table->timestamp('email_verified_at_utc')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at_utc')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignId('approved_partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->foreignId('approved_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_registration_requests');
    }
};
