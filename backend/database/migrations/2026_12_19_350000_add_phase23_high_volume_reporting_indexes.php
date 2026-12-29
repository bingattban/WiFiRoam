<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roaming_sessions', function (Blueprint $table): void {
            $table->index(['started_at_utc', 'partner_id'], 'idx_roaming_sessions_started_partner');
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->index(['sold_at_utc', 'agent_id'], 'idx_sales_orders_sold_agent');
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropIndex('idx_sales_orders_sold_agent');
        });

        Schema::table('roaming_sessions', function (Blueprint $table): void {
            $table->dropIndex('idx_roaming_sessions_started_partner');
        });
    }
};
