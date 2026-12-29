<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('legal_name', 160);
            $table->string('display_name_ar', 160);
            $table->string('display_name_en', 160);
            $table->char('default_currency', 3)->default('YER');
            $table->string('status', 32)->default('ACTIVE')->index();
            $table->timestamps();
        });

        Schema::create('networks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->string('code', 64)->unique();
            $table->string('name', 160);
            $table->string('location_label', 160)->nullable();
            $table->string('coexistence_mode', 48)->default('LOCAL_HOTSPOT_USERS');
            $table->string('radius_realm_prefix', 32)->nullable();
            $table->string('status', 32)->default('ACTIVE')->index();
            $table->timestamps();
            $table->index(['partner_id', 'status']);
        });

        Schema::create('routers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('network_id')->constrained('networks')->restrictOnDelete();
            $table->string('nas_identifier', 64)->unique();
            $table->string('nas_vpn_ip', 45)->unique();
            $table->string('routeros_generation', 8); // V6 | V7
            $table->string('vpn_transport_type', 24); // WIREGUARD | IPSEC_IKEV2 | L2TP_IPSEC
            $table->text('radius_secret_encrypted');
            $table->unsignedSmallInteger('coa_port')->default(3799);
            $table->string('status', 32)->default('ACTIVE')->index();
            $table->timestamps();
            $table->index(['partner_id', 'network_id']);
        });

        Schema::create('vpn_tunnels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('router_id')->unique()->constrained('routers')->restrictOnDelete();
            $table->string('public_key', 128)->nullable();
            $table->string('tunnel_subnet_ip', 45)->unique();
            $table->timestamp('handshake_last_seen_utc')->nullable();
            $table->string('status', 32)->default('PROVISIONED');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_tunnels');
        Schema::dropIfExists('routers');
        Schema::dropIfExists('networks');
        Schema::dropIfExists('partners');
    }
};
