<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vpn_tunnels')) {
            Schema::table('vpn_tunnels', function (Blueprint $table): void {
                if (! Schema::hasColumn('vpn_tunnels', 'last_device_return_sequence')) {
                    $table->unsignedBigInteger('last_device_return_sequence')->nullable();
                }
                if (! Schema::hasColumn('vpn_tunnels', 'credential_reconciliation_pending')) {
                    $table->boolean('credential_reconciliation_pending')->default(false);
                }
                if (! Schema::hasColumn('vpn_tunnels', 'peer_generation_sha256')) {
                    $table->string('peer_generation_sha256', 64)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vpn_tunnels')) {
            Schema::table('vpn_tunnels', function (Blueprint $table): void {
                $drop = [];
                if (Schema::hasColumn('vpn_tunnels', 'credential_reconciliation_pending')) {
                    $drop[] = 'credential_reconciliation_pending';
                }
                if (Schema::hasColumn('vpn_tunnels', 'last_device_return_sequence')) {
                    $drop[] = 'last_device_return_sequence';
                }
                if (Schema::hasColumn('vpn_tunnels', 'peer_generation_sha256')) {
                    $drop[] = 'peer_generation_sha256';
                }
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
