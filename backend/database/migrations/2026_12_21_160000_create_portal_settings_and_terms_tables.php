<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_content_settings')) {
            Schema::create('portal_content_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('setting_key', 64)->unique();
                $table->unsignedInteger('version')->default(1);
                $table->longText('content_ar')->nullable();
                $table->longText('content_en')->nullable();
                $table->longText('config_json')->nullable();
                $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('partner_registration_requests') && ! Schema::hasColumn('partner_registration_requests', 'accepted_terms_version')) {
            Schema::table('partner_registration_requests', function (Blueprint $table): void {
                $table->unsignedInteger('accepted_terms_version')->default(1)->after('accepted_terms_at_utc');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('partner_registration_requests') && Schema::hasColumn('partner_registration_requests', 'accepted_terms_version')) {
            Schema::table('partner_registration_requests', function (Blueprint $table): void {
                $table->dropColumn('accepted_terms_version');
            });
        }
        Schema::dropIfExists('portal_content_settings');
    }
};
