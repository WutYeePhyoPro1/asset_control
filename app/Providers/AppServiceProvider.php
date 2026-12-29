<?php

namespace App\Providers;

use App\Services\Ums\AssetControlUserAccessChecker;
use App\Services\Ums\AssetControlUserLifecycle;
use Illuminate\Support\ServiceProvider;
use Pro1\UmsIntegration\Contracts\UserAccessChecker;
use Pro1\UmsIntegration\Contracts\UserLifecycle;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UserLifecycle::class, AssetControlUserLifecycle::class);
        $this->app->bind(UserAccessChecker::class, AssetControlUserAccessChecker::class);
    }

    public function boot(): void
    {
        //
    }
}
