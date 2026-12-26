<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branding_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('revision_number')->unique();
            $table->string('status', 24)->index('idx_branding_revisions_status');
            $table->string('reason_code', 64)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable()->index();
            $table->unsignedBigInteger('published_by_user_id')->nullable()->index();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamp('created_at_utc')->useCurrent();
            $table->timestamp('updated_at_utc')->useCurrent();
        });

        Schema::create('branding_asset_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')
                ->constrained('branding_revisions')
                ->cascadeOnDelete();
            $table->string('asset_key', 64);
            $table->string('canonical_filename', 128);
            $table->string('storage_path', 255)->nullable();
            $table->string('mime_type', 64)->nullable();
            $table->string('extension', 16)->nullable();
            $table->unsignedInteger('file_size_bytes')->default(0);
            $table->unsignedInteger('width_px')->nullable();
            $table->unsignedInteger('height_px')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->boolean('is_restored_default')->default(false);
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable()->index();
            $table->timestamp('created_at_utc')->useCurrent();
            $table->timestamp('updated_at_utc')->useCurrent();

            $table->unique(['revision_id', 'asset_key'], 'uq_branding_override_rev_asset');
            $table->index('asset_key', 'idx_branding_override_asset_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branding_asset_overrides');
        Schema::dropIfExists('branding_revisions');
    }
};
