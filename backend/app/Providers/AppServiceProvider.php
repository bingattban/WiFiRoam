<?php

namespace App\Providers;

use App\Modules\Routers\Contracts\HotspotDeploymentBackendInterface;
use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;
use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use App\Modules\Routers\Services\RouterOsApiHotspotDiscoveryTransport;
use App\Modules\Routers\Services\RouterOsHotspotDeploymentTransport;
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

        if (config('wifi_roam.hotspot_management.deployment_enabled') === true
            && config('wifi_roam.hotspot_management.deployment_field_qualified') === true
            && $this->app->bound(HotspotDeploymentBackendInterface::class)) {
            $this->app->bind(HotspotDeploymentTransportInterface::class, RouterOsHotspotDeploymentTransport::class);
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
