<?php

use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\LedgerGate;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Forked writers need a database server.');
    }
});

it('charges two concurrent calls on one wallet in full', function () {
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    // Each holds an estimate of 900 and is charged 450, so the second hold gets what the first left.
    inParallel(2, fn (int $worker) => settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000))), 500_000, 50_000));

    expect(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(900)
        ->and(Hold::query()->where('status', Hold::SETTLED)->count())->toBe(2)
        ->and(CallPosting::query()->where('kind', 'charge')->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('overdraws the wallet when concurrent calls cost more than it holds', function () {
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    inParallel(2, fn (int $worker) => settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000)))));

    expect(balance('wallet', user()))->toBe(1_000 - 1_800)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(1_800)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses the call the wallet cannot cover when both race with require_full', function () {
    config(['ai-billing.holds.require_full' => true]);
    grant(user(), 1_000);
    $work = [document('a'), document('b')];

    inParallel(2, function (int $worker) use ($work) {
        config(['ai-billing.holds.require_full' => true]);

        try {
            settle(authorize(usage(user(), $work[$worker], new TokenUsage(1_000_000, 100_000))));
        } catch (OutOfCredit) {
        }
    });

    expect(balance('wallet', user()))->toBe(100)
        ->and(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts one charge when a settle is replayed concurrently', function () {
    grant(user(), 1_000);
    $authorization = authorize(usage(user()));
    $call = (new ModelCall)->forceFill([
        'id' => $authorization->id, 'outcome' => ModelCallOutcome::Accepted, 'provider' => 'anthropic', 'model' => 'claude-test',
        'input_tokens' => 1_000_000, 'output_tokens' => 100_000, 'currency' => 'USD', 'cost_nanos' => 4_500_000_000,
    ]);

    inParallel(4, fn () => app(LedgerGate::class)->settle($authorization, $call));

    expect(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(1)
        ->and(CallPosting::query()->count())->toBe(2)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('opens one hold when calls for one subject race', function () {
    config(['ai-billing.holds.per' => 'subject']);
    grant(user(), 1_000);
    $work = document();

    inParallel(4, function () use ($work) {
        config(['ai-billing.holds.per' => 'subject']);
        authorize(usage(user(), $work, new TokenUsage(100_000, 10_000)));
    });

    expect(Hold::query()->count())->toBe(1)
        ->and(balance('ai.held', user()))->toBe(90)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('releases a hold once when the sweeper races a late settle', function () {
    grant(user(), 1_000);
    $authorization = authorize(usage(user()));
    $this->travel(2)->hours();

    inParallel(4, fn (int $worker) => $worker % 2 === 0 ? app(Holds::class)->sweep() : settle($authorization));

    expect(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_release')->count())->toBeLessThanOrEqual(1)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});
