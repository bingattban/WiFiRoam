<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->enum('channel', ['IN_APP', 'EMAIL', 'WEBHOOK'])->default('IN_APP');
            $table->string('event_type', 64);
            $table->string('title_ar', 200);
            $table->string('title_en', 200);
            $table->text('body_ar');
            $table->text('body_en');
            $table->dateTime('read_at_utc', 6)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'read_at_utc']);
        });

        Schema::create('export_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->enum('export_type', ['MONTHLY_STATEMENT_CSV', 'PARTNER_USAGE_CSV', 'AUDIT_LOG_CSV']);
            $table->json('filters_json')->nullable();
            $table->enum('status', ['QUEUED', 'COMPLETED', 'FAILED'])->default('QUEUED');
            $table->unsignedInteger('row_count')->default(0);
            $table->char('content_sha256', 64)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps();

            $table->index(['partner_id', 'status']);
        });

        Schema::create('maintenance_audit_refs', function (Blueprint $table): void {
            $table->id();
            $table->enum('action', ['ENABLE_MAINTENANCE', 'DISABLE_MAINTENANCE', 'CACHE_CLEAR', 'OUTBOX_RETRY']);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason_code', 64);
            $table->text('notes');
            $table->dateTime('executed_at_utc', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_audit_refs');
        Schema::dropIfExists('export_jobs');
        Schema::dropIfExists('notifications');
    }
};
