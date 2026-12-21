<?php

namespace App\Providers;

use App\Modules\Identity\Contracts\EmailOtpGatewayInterface;
use App\Modules\Identity\Services\LaravelMailOtpGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(EmailOtpGatewayInterface::class, LaravelMailOtpGateway::class);
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
