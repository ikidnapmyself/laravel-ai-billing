<?php

namespace Ikidnapmyself\AiBilling;

use Ikidnapmyself\AiBilling\Console\AuditCommand;
use Ikidnapmyself\AiBilling\Console\SweepHoldsCommand;
use Ikidnapmyself\AiBilling\Pricing\Pricer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AiBillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-billing.php', 'ai-billing');

        $this->app->bind(Pricer::class, function (Application $app): Pricer {
            $class = $app->make(Repository::class)->get('ai-billing.pricer');
            $pricer = is_string($class) ? $app->make($class) : null;

            return $pricer instanceof Pricer ? $pricer : throw new InvalidArgumentException('ai-billing.pricer must be a class that implements '.Pricer::class.'.');
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/ai-billing.php' => config_path('ai-billing.php')], 'ai-billing-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'ai-billing-migrations');

            $this->commands([SweepHoldsCommand::class, AuditCommand::class]);
        }
    }
}
