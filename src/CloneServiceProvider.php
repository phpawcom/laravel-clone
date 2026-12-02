<?php

namespace Phpawcom\LaravelClone;

use Illuminate\Support\ServiceProvider;

class CloneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/clone.php', 'clone');
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/clone.php' => config_path('clone.php'),
        ], 'clone-config');

        $this->commands([
            Commands\BackupCommand::class,
            Commands\RestoreCommand::class,
            Commands\PullCommand::class,
            Commands\ListCommand::class,
            Commands\WizardCommand::class,
        ]);
    }
}
