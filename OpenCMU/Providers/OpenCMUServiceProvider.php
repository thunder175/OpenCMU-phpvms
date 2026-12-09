<?php

namespace Modules\OpenCMU\Providers;

use App\Services\ModuleService;
use Illuminate\Support\ServiceProvider;
use Modules\OpenCMU\Console\ReplayPeek;

final class OpenCMUServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'opencmu');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'opencmu');
        $this->loadMigrationsFrom(__DIR__.'/../Database/migrations');

        $this->app->make(ModuleService::class)->addAdminLink(
            'OpenCMU Dispatch', '/admin/opencmu/dispatch', 'bi bi-airplane'
        );

        if ($this->app->runningInConsole()) {
            $this->commands([ReplayPeek::class]);
        }
    }
}
