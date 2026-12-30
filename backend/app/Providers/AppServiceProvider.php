<?php

namespace App\Providers;

use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use App\Modules\Routers\Services\RouterOsApiHotspotDiscoveryTransport;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (config('wifi_roam.hotspot_management.discovery_enabled') === true) {
            $this->app->bind(HotspotDiscoveryTransportInterface::class, RouterOsApiHotspotDiscoveryTransport::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
