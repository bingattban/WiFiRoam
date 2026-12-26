<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_page_designs', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name_ar', 160);
            $table->string('name_en', 160);
            $table->string('button_label_ar', 120)->default('الدخول بكرت تجوال واي فاي');
            $table->string('button_label_en', 120)->default('Login with Wi-Fi Roam Card');
            $table->string('layout_variant', 32)->default('CARD_CENTERED');
            $table->json('design_tokens_json');
            $table->json('strings_json');
            $table->string('status', 32)->default('DRAFT');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('login_page_releases', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('design_id');
            $table->unsignedInteger('version_number');
            $table->string('release_tag', 64)->unique();
            $table->mediumText('rendered_unified_page_html');
            $table->text('rendered_button_snippet_html');
            $table->json('design_tokens_json');
            $table->char('content_sha256', 64);
            $table->string('status', 32)->default('APPROVED');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at_utc')->nullable();
            $table->timestamps();

            $table->unique(['design_id', 'version_number']);
            $table->foreign('design_id')->references('id')->on('login_page_designs')->restrictOnDelete();
            $table->foreign('approved_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('router_hotspot_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('network_id');
            $table->unsignedBigInteger('router_id');
            $table->string('profile_name', 128);
            $table->string('routeros_version', 32);
            $table->string('persistent_storage_path', 191)->default('flash/hotspot');
            $table->string('local_auth_mode', 32)->default('HOTSPOT_USERS');
            $table->boolean('consent_recorded')->default(false);
            $table->string('consent_actor_ref', 128)->nullable();
            $table->timestamp('consent_recorded_at_utc')->nullable();
            $table->string('compatibility_status', 32)->default('UNQUALIFIED');
            $table->string('placement_anchor', 64)->default('BEFORE_BODY_CLOSE');
            $table->boolean('button_visible')->default(true);
            $table->unsignedBigInteger('original_baseline_snapshot_id')->nullable();
            $table->unsignedBigInteger('pre_operation_snapshot_id')->nullable();
            $table->unsignedBigInteger('desired_release_id')->nullable();
            $table->unsignedBigInteger('observed_release_id')->nullable();
            $table->char('observed_content_hash', 64)->nullable();
            $table->string('observed_installed_path', 191)->nullable();
            $table->string('deployment_status', 32)->default('UNMANAGED');
            $table->boolean('external_drift_detected')->default(false);
            $table->timestamp('last_verified_at_utc')->nullable();
            $table->string('last_error_summary', 512)->nullable();
            $table->timestamps();

            $table->unique(['router_id', 'profile_name']);
            $table->index(['partner_id', 'network_id']);
            $table->foreign('partner_id')->references('id')->on('partners')->restrictOnDelete();
            $table->foreign('network_id')->references('id')->on('networks')->restrictOnDelete();
            $table->foreign('router_id')->references('id')->on('routers')->restrictOnDelete();
            $table->foreign('desired_release_id')->references('id')->on('login_page_releases')->nullOnDelete();
            $table->foreign('observed_release_id')->references('id')->on('login_page_releases')->nullOnDelete();
        });

        Schema::create('router_page_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('snapshot_uuid')->unique();
            $table->unsignedBigInteger('router_hotspot_profile_id');
            $table->string('snapshot_kind', 32); // ORIGINAL_BASELINE | PRE_OPERATION
            $table->longText('encrypted_payload');
            $table->char('payload_sha256', 64);
            $table->string('key_ref', 128);
            $table->json('affected_files_json');
            $table->boolean('immutable_protected')->default(true);
            $table->unsignedBigInteger('captured_by_user_id')->nullable();
            $table->timestamp('captured_at_utc');
            $table->timestamp('verified_at_utc')->nullable();
            $table->timestamps();

            $table->index(['router_hotspot_profile_id', 'snapshot_kind'], 'rps_profile_kind_idx');
            $table->foreign('router_hotspot_profile_id')->references('id')->on('router_hotspot_profiles')->restrictOnDelete();
            $table->foreign('captured_by_user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('login_page_deployment_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('job_uuid')->unique();
            $table->string('idempotency_key', 128)->unique();
            $table->uuid('batch_uuid')->nullable()->index();
            $table->unsignedBigInteger('router_hotspot_profile_id');
            $table->string('operation_type', 32);
            $table->unsignedBigInteger('target_release_id')->nullable();
            $table->unsignedBigInteger('previous_release_id')->nullable();
            $table->string('placement_anchor', 64)->nullable();
            $table->string('status', 32)->default('AWAITING_VERIFICATION');
            $table->mediumText('diff_preview')->nullable();
            $table->json('target_manifest_json')->nullable();
            $table->json('observed_outcome_json')->nullable();
            $table->string('failure_reason', 512)->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('started_at_utc');
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();

            $table->index(['router_hotspot_profile_id', 'created_at'], 'lpdj_profile_created_idx');
            $table->foreign('router_hotspot_profile_id')->references('id')->on('router_hotspot_profiles')->restrictOnDelete();
            $table->foreign('target_release_id')->references('id')->on('login_page_releases')->nullOnDelete();
            $table->foreign('previous_release_id')->references('id')->on('login_page_releases')->nullOnDelete();
            $table->foreign('actor_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_page_deployment_jobs');
        Schema::dropIfExists('router_page_snapshots');
        Schema::dropIfExists('router_hotspot_profiles');
        Schema::dropIfExists('login_page_releases');
        Schema::dropIfExists('login_page_designs');
    }
};
