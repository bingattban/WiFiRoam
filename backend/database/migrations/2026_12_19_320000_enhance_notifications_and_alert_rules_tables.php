<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('category', 32)->default('SYSTEM')->after('channel')->index();
            $table->string('dedup_key', 191)->nullable()->after('event_type');
            $table->enum('delivery_status', ['PENDING', 'SENT', 'FAILED'])->default('SENT')->after('body_en')->index();
            $table->unsignedSmallInteger('attempt_count')->default(1)->after('delivery_status');
            $table->string('last_error', 500)->nullable()->after('attempt_count');
            $table->dateTime('sent_at_utc', 6)->nullable()->after('last_error');
            $table->json('payload_json')->nullable()->after('sent_at_utc');

            $table->unique(['user_id', 'channel', 'dedup_key'], 'uq_notifications_user_channel_dedup');
            $table->index(['user_id', 'category', 'created_at'], 'idx_notifications_user_cat_created');
        });

        Schema::create('notification_alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->enum('rule_type', ['QUOTA_DATA_PERCENT', 'QUOTA_TIME_PERCENT', 'EXPIRY_HOURS_BEFORE']);
            $table->unsignedInteger('threshold_value');
            $table->boolean('in_app_enabled')->default(true);
            $table->boolean('email_enabled')->default(false);
            $table->boolean('webhook_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'rule_type', 'threshold_value'], 'uq_alert_rules_user_type_threshold');
            $table->index(['rule_type', 'is_active'], 'idx_alert_rules_type_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_alert_rules');

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropUnique('uq_notifications_user_channel_dedup');
            $table->dropIndex('idx_notifications_user_cat_created');
            $table->dropColumn([
                'category',
                'dedup_key',
                'delivery_status',
                'attempt_count',
                'last_error',
                'sent_at_utc',
                'payload_json',
            ]);
        });
    }
};
