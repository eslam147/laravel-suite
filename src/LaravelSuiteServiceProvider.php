<?php

namespace LaravelSuite;

use Illuminate\Support\ServiceProvider;
use LaravelSuite\Console\InstallCommand;
use LaravelSuite\Services\AccountingService;
use LaravelSuite\Services\AnalyticsService;
use LaravelSuite\Services\EducationService;
use LaravelSuite\Services\ScheduleService;
use LaravelSuite\Services\UserService;

class LaravelSuiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/suite.php', 'suite');

        $this->app->singleton(AccountingService::class);
        $this->app->singleton(EducationService::class);
        $this->app->singleton(ScheduleService::class);
        $this->app->singleton(AnalyticsService::class);
        $this->app->singleton(UserService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/suite.php' => config_path('suite.php'),
            ], 'suite-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'suite-migrations');

            $this->publishes([
                __DIR__.'/../resources/js' => resource_path('js/inertia-framework'),
                __DIR__.'/../bin/artisanJs.js' => base_path('artisanJs'),
            ], 'suite-frontend');
        }
    }
}
