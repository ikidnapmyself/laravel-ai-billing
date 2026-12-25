<?php

namespace Ikidnapmyself\AiBilling\Tests;

use Ikidnapmyself\AiBilling\AiBillingServiceProvider;
use Ikidnapmyself\AiBilling\LedgerGate;
use Ikidnapmyself\AiCostTracker\AiCostTrackerServiceProvider;
use Ikidnapmyself\DoubleEntryLedger\LedgerServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [LedgerServiceProvider::class, AiCostTrackerServiceProvider::class, AiBillingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = env('DB_CONNECTION', 'sqlite');
        $config = $app['config'];

        $config->set('database.default', $driver);
        $config->set("database.connections.{$driver}.database", env('DB_DATABASE', $driver === 'sqlite' ? ':memory:' : 'billing_test'));

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $key => $variable) {
            if (env($variable) !== null) {
                $config->set("database.connections.{$driver}.{$key}", env($variable));
            }
        }

        $config->set('ledger.ledgers', ['credit' => ['genesis' => null], 'ai-costs' => ['genesis' => null]]);
        $config->set('ledger.periods.cadence', 'none');
        $config->set('ai-billing.currency', 'EUR');
        $config->set('ai-cost-tracker.gate', LedgerGate::class);
        $config->set('ai-cost-tracker.prices', [
            'anthropic' => ['claude-test' => ['currency' => 'USD', 'input' => 3_000, 'output' => 15_000]],
        ]);
        $config->set('ai-billing.pricing', [
            'markup_bps' => 10_000,
            'minimum' => 1,
            'default_hold' => 100,
            'rates' => ['anthropic' => ['claude-test' => ['input' => 300, 'output' => 1_500]]],
        ]);

        Relation::morphMap(['user' => Support\User::class, 'document' => Support\Document::class]);

        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Support/migrations'));
    }
}
