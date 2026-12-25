<?php

namespace KobaltDigital\Waakr;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use KobaltDigital\Waakr\Actions\SendHandshake;
use KobaltDigital\Waakr\Commands\PingCommand;
use KobaltDigital\Waakr\Delivery\Pause;
use KobaltDigital\Waakr\Scheduling\ReportScheduledTasks;
use KobaltDigital\Waakr\Scheduling\TaskOverrides;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class WaakrServiceProvider extends PackageServiceProvider
{
    /**
     * A stale lock from a killed run blocks ticks until it expires, so it
     * expires after one minute instead of Laravel's default of a day.
     */
    public const LOCK_EXPIRES_AFTER_MINUTES = 1;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('waakr-agent')
            ->hasCommand(PingCommand::class);
    }

    public function packageRegistered(): void
    {
        // Retain the original runtime key for apps that configure the Agent in code.
        if (! $this->app->configurationIsCached()) {
            $this->mergeConfigFrom(__DIR__.'/../config/waakr-agent.php', 'waakr-agent');
            config()->set('pingpong-agent', config()->array('waakr-agent'));
            // Cache the shared starting values before application providers override either name.
            config()->set('waakr-agent-initial', config()->array('waakr-agent'));
        }

        // Laravel indexes bindings by class name, even for PHP aliases.
        foreach ([ReportScheduledTasks::class, TaskOverrides::class, DatabaseProbe::class, TickInterval::class, Metrics::class, Pause::class] as $service) {
            $this->app->singleton($service);
            $legacy = str_replace(__NAMESPACE__, 'KobaltDigital\\PingPong', $service);

            // A PHP parameter type check does not autoload its alias.
            class_exists($legacy);
            $this->app->alias($service, $legacy);
        }
    }

    public function packageBooted(): void
    {
        if ($this->app->runningInConsole()) {
            foreach (['pingpong-agent', 'waakr-agent'] as $name) {
                $this->publishes([__DIR__.'/../config/waakr-agent.php' => config_path("{$name}.php")], "{$name}-config");
            }
        }

        $this->app->make(Dispatcher::class)->subscribe(ReportScheduledTasks::class);

        foreach (['waakr', 'pingpong'] as $name) {
            Event::macro($name, function (?int $maxRuntime = null, ?int $grace = null) {
                app(TaskOverrides::class)->set($this, $maxRuntime, $grace);

                return $this;
            });
        }

        $this->app->terminating(fn () => $this->app->make(SendHandshake::class)->execute());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (! $this->app->make(Transport::class)->shouldSend()) {
                return;
            }

            $schedule->command(PingCommand::class)
                ->cron($this->app->make(TickInterval::class)->cron())
                ->evenInMaintenanceMode()
                ->withoutOverlapping(self::LOCK_EXPIRES_AFTER_MINUTES);
        });
    }
}
