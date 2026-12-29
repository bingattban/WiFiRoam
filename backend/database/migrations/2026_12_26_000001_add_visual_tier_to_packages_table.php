<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('packages', 'visual_tier')) {
            Schema::table('packages', function (Blueprint $table): void {
                $table->string('visual_tier', 32)
                    ->default('generic')
                    ->after('name_en')
                    ->index('idx_packages_visual_tier');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('packages', 'visual_tier')) {
            Schema::table('packages', function (Blueprint $table): void {
                $table->dropIndex('idx_packages_visual_tier');
                $table->dropColumn('visual_tier');
            });
        }
    }
};
