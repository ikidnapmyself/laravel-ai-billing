<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Audits\Audits;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;

beforeEach(fn () => grant(user(), 10_000));

it('finds nothing when accepted calls were charged and failed ones were not', function () {
    settle(authorize(usage(user())));
    app(Tracker::class)->void(authorize(usage(user())), new TokenUsage(10, 10), ModelCallOutcome::Rejected);
    app(Tracker::class)->void(authorize(usage(user())));

    expect(app(Audits::class)->run(CarbonImmutable::now('UTC')))->toBe([]);

    $this->artisan('ai-billing:audit', ['--date' => CarbonImmutable::now('UTC')->toDateString()])->assertSuccessful();
});

it('does not report a successfully settled zero-price call as uncharged', function () {
    config(['ai-billing.pricing' => [
        'markup_bps' => 0,
        'minimum' => 0,
        'default_hold' => 0,
        'rates' => ['anthropic' => ['claude-test' => ['input' => 0, 'output' => 0]]],
    ]]);

    settle(authorize(usage(user())), 1, 1);

    expect(app(Audits::class)->run(CarbonImmutable::now('UTC')))->toBe([]);
});

it('finds an accepted call that was not charged', function () {
    $call = settle(authorize(usage(user())));
    CallPosting::query()->where('call_id', $call->id)->where('kind', 'charge')->delete();

    expect(app(Audits::class)->run(CarbonImmutable::now('UTC')))->toBe(["Accepted call {$call->id} (anthropic claude-test) has no charge."]);

    $this->artisan('ai-billing:audit', ['--date' => CarbonImmutable::now('UTC')->toDateString()])->assertFailed();
});

it('finds a charge for a call that failed', function () {
    $call = app(Tracker::class)->void(authorize(usage(user())));
    CallPosting::query()->create([
        'call_id' => $call->id, 'kind' => 'charge', 'ledger' => 'credit', 'transaction_id' => LedgerTransaction::query()->value('id'),
        'amount' => 5, 'currency' => 'EUR', 'created_at' => CarbonImmutable::now('UTC'),
    ]);

    expect(app(Audits::class)->chargedButNotAccepted(CarbonImmutable::now('UTC')))->toBe(["Call {$call->id} was failed and charged 5 EUR."]);
});

it('checks only the day it is given', function () {
    $call = settle(authorize(usage(user())));
    CallPosting::query()->where('call_id', $call->id)->delete();

    expect(app(Audits::class)->run(CarbonImmutable::now('UTC')->subDay()))->toBe([])
        ->and(ModelCall::query()->count())->toBe(1);
});
