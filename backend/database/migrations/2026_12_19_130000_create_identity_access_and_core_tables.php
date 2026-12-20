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
            $table->string('status', 32)->default('ACTIVE')->after('password');
            $table->boolean('mfa_enabled')->default(false)->after('status');
            $table->text('mfa_secret_encrypted')->nullable()->after('mfa_enabled');
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name_en', 120);
            $table->string('name_ar', 120);
            $table->boolean('requires_mfa')->default(false);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 96)->unique();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('role_permission', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->restrictOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->primary(['user_id', 'role_id']);
        });

        Schema::create('tenant_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('partner_id')->nullable()->index();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->string('status', 32)->default('ACTIVE');
            $table->timestamps();
            $table->index(['user_id', 'partner_id']);
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->string('key', 128)->primary();
            $table->json('value_json');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('updated_at_utc')->useCurrent();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('correlation_id', 64)->nullable()->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_role', 64)->nullable();
            $table->unsignedBigInteger('partner_id')->nullable()->index();
            $table->string('action', 128)->index();
            $table->string('target_type', 128)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->json('metadata_redacted_json')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at_utc')->useCurrent()->index();
        });

        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->string('event_type', 128)->index();
            $table->string('idempotency_key', 191)->unique();
            $table->json('payload_json');
            $table->string('status', 32)->default('PENDING')->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at_utc')->useCurrent();
            $table->timestamp('processed_at_utc')->nullable();
            $table->timestamp('created_at_utc')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('role_permission');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['status', 'mfa_enabled', 'mfa_secret_encrypted']);
        });
    }
};
