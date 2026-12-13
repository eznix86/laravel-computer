<?php

namespace Eznix86\Computer;

use Eznix86\Computer\Commands\DoctorCommand;
use Eznix86\Computer\Hosts\PhpseclibConnector;
use Eznix86\Computer\Hosts\SshConnector;
use Eznix86\Computer\Support\HttpMacros;
use Illuminate\Support\ServiceProvider;

class ComputerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/computer.php', 'computer');

        $this->app->singleton('computer', fn ($app): ComputerManager => new ComputerManager($app));
        $this->app->alias('computer', ComputerManager::class);
        $this->app->bindIf(SshConnector::class, PhpseclibConnector::class);

        HttpMacros::register();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/computer.php' => config_path('computer.php'),
            ], 'computer-config');

            $this->commands([DoctorCommand::class]);
        }
    }
}
