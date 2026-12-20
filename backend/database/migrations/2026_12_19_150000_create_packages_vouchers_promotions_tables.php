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
        Schema::create('packages', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name_ar', 160);
            $table->string('name_en', 160);
            $table->string('status', 32)->default('ACTIVE')->index();
            $table->timestamps();
        });

        Schema::create('package_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->unsignedBigInteger('data_limit_bytes')->nullable();
            $table->unsignedInteger('time_limit_seconds')->nullable();
            $table->unsignedInteger('validity_duration_seconds');
            $table->unsignedInteger('rate_limit_up_kbps')->default(2048);
            $table->unsignedInteger('rate_limit_down_kbps')->default(6144);
            $table->string('credential_mode', 32); // CODE_ONLY | EQUAL_CREDENTIALS | DISTINCT_CREDENTIALS
            $table->decimal('list_price', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->boolean('is_open_plan')->default(false);
            $table->timestamp('effective_from_utc')->useCurrent();
            $table->timestamp('effective_to_utc')->nullable();
            $table->timestamps();
            $table->unique(['package_id', 'version_number']);
        });

        Schema::create('promotional_budgets', function (Blueprint $table): void {
            $table->id();
            $table->string('sponsor_type', 24); // PLATFORM | PARTNER
            $table->foreignId('sponsor_partner_id')->nullable()->constrained('partners')->restrictOnDelete();
            $table->string('name', 160);
            $table->decimal('total_budget_amount', 18, 4);
            $table->decimal('reserved_amount', 18, 4)->default(0);
            $table->decimal('consumed_amount', 18, 4)->default(0);
            $table->char('currency_code', 3)->default('YER');
            $table->string('status', 32)->default('ACTIVE')->index();
            $table->timestamps();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(
                'ALTER TABLE promotional_budgets ADD CONSTRAINT chk_promo_budget_non_overdraft CHECK (reserved_amount + consumed_amount <= total_budget_amount)'
            );
        }

        Schema::create('voucher_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('batch_code', 64)->unique();
            $table->foreignId('package_version_id')->constrained('package_versions')->restrictOnDelete();
            $table->string('funding_type', 32); // COMMERCIAL_PREPAID | PROMO_PLATFORM | PROMO_PARTNER
            $table->foreignId('promotional_budget_id')->nullable()->constrained('promotional_budgets')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('vouchers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('batch_id')->constrained('voucher_batches')->restrictOnDelete();
            $table->foreignId('package_version_id')->constrained('package_versions')->restrictOnDelete();
            $table->char('code_lookup_hash', 64)->unique();
            $table->string('username_display', 64);
            $table->text('secret_verifier');
            $table->string('credential_mode', 32);
            $table->string('funding_type', 32);
            $table->string('funding_reference', 128)->nullable();
            $table->string('status', 32)->default('GENERATED')->index();
            $table->timestamp('sold_at_utc')->nullable();
            $table->dateTime('activated_at_utc', 6)->nullable();
            $table->dateTime('expires_at_utc', 6)->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at_utc']);
        });

        Schema::create('voucher_customer_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->unique()->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('customer_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('linked_at_utc')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_customer_links');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_batches');
        Schema::dropIfExists('promotional_budgets');
        Schema::dropIfExists('package_versions');
        Schema::dropIfExists('packages');
    }
};
