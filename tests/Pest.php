<?php

use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiBilling\Postings\BillingPosting;
use Ikidnapmyself\AiBilling\Tests\SeparateDatabaseTestCase;
use Ikidnapmyself\AiBilling\Tests\Support\Document;
use Ikidnapmyself\AiBilling\Tests\Support\User;
use Ikidnapmyself\AiBilling\Tests\TestCase;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->use(DatabaseMigrations::class)->in('Concurrency');
pest()->extend(SeparateDatabaseTestCase::class)->use(DatabaseMigrations::class)->in('Database');
pest()->extend(TestCase::class)->in('Unit');

function user(string $name = 'ann'): User
{
    return User::query()->firstOrCreate(['name' => $name]);
}

function document(string $title = 'report'): Document
{
    return Document::query()->create(['title' => $title]);
}

/**
 * Gives the user credit in the user ledger from an issuance account.
 */
function grant(User $user, int $amount): void
{
    app(LedgerWriter::class)->post(new BillingPosting('credit', 'grant', 'grant:'.Str::uuid(), fn (Accounts $accounts): array => [
        new Line($accounts->system('issuance', 'EUR', allowsNegative: true), -$amount),
        new Line($accounts->of($user, 'wallet', 'EUR'), $amount),
    ]));
}

function balance(string $code, ?User $user = null, string $ledger = 'credit', string $currency = 'EUR'): int
{
    return app(Balances::class)->balance($ledger, $code, $currency, $user);
}

function usage(User $user, ?Document $subject = null, ?TokenUsage $estimate = null, string $model = 'claude-test'): UsageRequest
{
    return new UsageRequest('anthropic', $model, $subject ?? document(), $user, $estimate);
}

function authorize(UsageRequest $request): Authorization
{
    return app(Tracker::class)->authorize($request);
}

function settle(Authorization $authorization, int $input = 1_000_000, int $output = 100_000): ?ModelCall
{
    return app(Tracker::class)->settle($authorization, new TokenUsage($input, $output));
}

function holdOf(Authorization $authorization): Hold
{
    return Hold::query()->findOrFail($authorization->reference);
}

/**
 * Runs $work in forked processes at the same time. Children leave through exec so PHPUnit's shutdown handlers
 * never run twice.
 */
function inParallel(int $workers, Closure $work): void
{
    DB::disconnect();
    $children = [];

    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                $work($worker);
                pcntl_exec('/usr/bin/true');
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
                pcntl_exec('/usr/bin/false');
            }
        }

        $children[] = $pid;
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
    }
}
