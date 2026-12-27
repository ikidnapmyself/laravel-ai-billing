<?php

use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\LedgerGate;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiBilling\Postings\BillingPosting;
use Ikidnapmyself\AiBilling\Pricing\Pricer;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;

beforeEach(fn () => grant(user(), 1_000));

it('holds the estimate, then charges the price and gives back the rest', function () {
    $authorization = authorize(usage(user(), estimate: new TokenUsage(1_000_000, 200_000)));

    expect(balance('wallet', user()))->toBe(0)
        ->and(balance('ai.held', user()))->toBe(1_000)
        ->and(holdOf($authorization)->amount)->toBe(1_000);

    $call = settle($authorization, 1_000_000, 100_000);

    expect(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(900)
        ->and(holdOf($authorization)->status)->toBe(Hold::SETTLED)
        ->and(holdOf($authorization)->charged)->toBe(900)
        ->and($call->settlement_failed_at)->toBeNull()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts the provider cost to the house ledger in nanos of its currency', function () {
    $call = settle(authorize(usage(user())), 1_000_000, 100_000);

    expect(balance('ai.cost', ledger: 'ai-costs', currency: 'USD'))->toBe(4_500_000_000)
        ->and(balance('ai.payable.anthropic', ledger: 'ai-costs', currency: 'USD'))->toBe(-4_500_000_000)
        ->and(CallPosting::query()->where('call_id', $call->id)->pluck('kind')->sort()->values()->all())->toBe(['charge', 'cost']);
});

it('links each call to its ledger transactions', function () {
    $call = settle(authorize(usage(user())));
    $charge = CallPosting::query()->where('call_id', $call->id)->where('kind', 'charge')->firstOrFail();

    expect($charge->transaction->type)->toBe('ai_charge')
        ->and($charge->transaction->idempotency_key)->toBe("ai:charge:{$call->id}")
        ->and($charge->transaction->metadata['call'])->toBe($call->id)
        ->and($charge->amount)->toBe(900)
        ->and($charge->hold->id)->toBe($call->reference);
});

it('releases the whole hold when a call is voided, so failed work costs nothing', function () {
    $authorization = authorize(usage(user()));
    $call = app(Tracker::class)->void($authorization);

    expect(balance('wallet', user()))->toBe(1_000)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(balance('ai.revenue'))->toBe(0)
        ->and(holdOf($authorization)->status)->toBe(Hold::RELEASED)
        ->and(CallPosting::query()->where('call_id', $call->id)->exists())->toBeFalse()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts the house cost of a rejected reply but charges the user nothing', function () {
    $call = app(Tracker::class)->void(authorize(usage(user())), new TokenUsage(1_000, 100), ModelCallOutcome::Rejected);

    expect(balance('wallet', user()))->toBe(1_000)
        ->and(CallPosting::query()->where('call_id', $call->id)->pluck('kind')->all())->toBe(['cost'])
        ->and(balance('ai.cost', ledger: 'ai-costs', currency: 'USD'))->toBe(4_500_000);
});

it('charges a price above the hold in full and overdraws the wallet', function () {
    $user = user('bob');
    grant($user, 50);
    $authorization = authorize(usage($user, estimate: new TokenUsage(1_000, 100)));

    expect(holdOf($authorization)->amount)->toBe(1);

    settle($authorization, 100_000, 10_000);

    expect(balance('wallet', $user))->toBe(50 - 90)
        ->and(balance('ai.revenue'))->toBe(90)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('holds what a positive wallet has when the estimate is larger', function () {
    $user = user('bob');
    grant($user, 30);
    $authorization = authorize(usage($user, estimate: new TokenUsage(1_000_000, 100_000)));

    expect(holdOf($authorization)->amount)->toBe(30)
        ->and(balance('wallet', $user))->toBe(0);
});

it('refuses a call the wallet cannot cover with require_full', function () {
    config(['ai-billing.holds.require_full' => true]);
    $user = user('bob');
    grant($user, 30);

    expect(fn () => authorize(usage($user, estimate: new TokenUsage(1_000_000, 100_000))))->toThrow(OutOfCredit::class)
        ->and(balance('wallet', $user))->toBe(30)
        ->and(Hold::query()->count())->toBe(0);
});

it('refuses with a message for the user when the wallet is empty', function () {
    config(['ai-billing.out_of_credit_message' => 'Top up to keep going.']);

    expect(fn () => authorize(usage(user('bob'))))->toThrow(OutOfCredit::class, 'Top up to keep going.')
        ->and(ModelCall::query()->count())->toBe(0);
});

it('refuses a call without an actor', function () {
    $gate = app(LedgerGate::class);

    expect(fn () => $gate->authorize(new UsageRequest('anthropic', 'claude-test', document())))
        ->toThrow(UsageRefused::class, 'needs an actor');
});

it('refuses a model without a price', function () {
    expect(fn () => authorize(usage(user(), model: 'claude-unknown')))->toThrow(NotPriced::class)
        ->and(balance('ai.held', user()))->toBe(0);
});

it('wraps an inner gate and refuses an empty wallet before the cap', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 1]);
    settle(authorize(usage(user())));

    expect(fn () => authorize(usage(user())))->toThrow(UsageRefused::class, 'daily cap')
        ->and(balance('ai.held', user()))->toBe(0);

    $broke = user('bob');
    grant($broke, 1);
    settle(authorize(usage($broke, estimate: new TokenUsage(1, 1))));

    expect(fn () => authorize(usage($broke)))->toThrow(OutOfCredit::class);
});

it('preserves the inner gate reference until settlement', function (string $reference) {
    $inner = new class($reference) implements UsageGate
    {
        public ?string $settledReference = null;

        public function __construct(private string $reference) {}

        public function authorize(UsageRequest $request): Authorization
        {
            return (new Authorization($request))->withReference($this->reference);
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->settledReference = $authorization->reference;
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance($inner::class, $inner);
    config(['ai-billing.inner_gate' => $inner::class]);
    $authorization = authorize(usage(user()));

    settle($authorization, 1_000, 100);

    expect($inner->settledReference)->toBe($reference);
})->with(['inner-reference', '']);

it('preserves long inner references per call across shared holds and retries', function () {
    $inner = new class implements UsageGate
    {
        public int $authorized = 0;

        public array $settled = [];

        public array $voided = [];

        public function authorize(UsageRequest $request): Authorization
        {
            return (new Authorization($request))->withReference(str_repeat((string) ++$this->authorized, 190).':');
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->settled[] = $authorization->reference;

            if (count($this->settled) === 1) {
                throw new RuntimeException('Retry settlement.');
            }
        }

        public function void(Authorization $authorization, ModelCall $call): void
        {
            $this->voided[] = $authorization->reference;

            if (count($this->voided) === 1) {
                throw new RuntimeException('Retry void.');
            }
        }
    };
    app()->instance($inner::class, $inner);
    config(['ai-billing.inner_gate' => $inner::class, 'ai-billing.holds.per' => 'subject']);
    $subject = document();
    $first = authorize(usage(user(), $subject));
    $second = authorize(usage(user(), $subject));

    expect($first->reference)->toBe($second->reference)
        ->and(strlen($first->reference))->toBe(36);

    $call = settle($first, 1_000, 100);
    $voided = app(Tracker::class)->void($second);

    expect($call)->not->toBeNull()
        ->and($call->reference)->toBe($first->reference)
        ->and($call->settlement_failed_at)->not->toBeNull()
        ->and($voided)->not->toBeNull()
        ->and($voided->settlement_failed_at)->not->toBeNull()
        ->and($inner->voided)->toBe([str_repeat('2', 190).':']);

    expect(app(Tracker::class)->retry($call->fresh()))->toBeTrue()
        ->and(app(Tracker::class)->retry($voided->fresh()))->toBeTrue()
        ->and($inner->settled)->toBe([str_repeat('1', 190).':', str_repeat('1', 190).':'])
        ->and($inner->voided)->toBe([str_repeat('2', 190).':', str_repeat('2', 190).':']);
});

it('does not leave an inner reservation when hold placement fails', function () {
    $inner = new class implements UsageGate
    {
        public bool $reserved = false;

        public function authorize(UsageRequest $request): Authorization
        {
            $this->reserved = true;

            return (new Authorization($request))->withReference('inner-reference');
        }

        public function settle(Authorization $authorization, ModelCall $call): void {}

        public function void(Authorization $authorization, ModelCall $call): void
        {
            $this->reserved = false;
        }
    };
    app()->instance($inner::class, $inner);
    config(['ai-billing.inner_gate' => $inner::class, 'ai-billing.holds.require_full' => true]);
    $other = user('bob');
    grant($other, 1);

    expect(fn () => authorize(usage($other)))->toThrow(OutOfCredit::class)
        ->and($inner->reserved)->toBeFalse();
});

it('releases only a newly placed subject hold when the inner gate refuses', function () {
    config(['ai-billing.holds.per' => 'subject', 'ai-billing.inner_gate' => null]);
    $existing = authorize(usage(user()));
    $inner = new class implements UsageGate
    {
        public function authorize(UsageRequest $request): Authorization
        {
            throw new UsageRefused('Refused.');
        }

        public function settle(Authorization $authorization, ModelCall $call): void {}

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance($inner::class, $inner);
    config(['ai-billing.inner_gate' => $inner::class]);

    expect(fn () => authorize(usage(user(), $existing->request->subject)))->toThrow(UsageRefused::class)
        ->and(holdOf($existing)->status)->toBe(Hold::OPEN)
        ->and(fn () => authorize(usage(user())))->toThrow(UsageRefused::class)
        ->and(Hold::query()->where('status', Hold::RELEASED)->count())->toBe(1)
        ->and(balance('ai.held', user()))->toBe(100)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('charges a replayed settle once', function () {
    $authorization = authorize(usage(user()));
    $call = settle($authorization);
    $gate = app(LedgerGate::class);

    $gate->settle($authorization, $call);
    $gate->settle($authorization, $call);
    app(Tracker::class)->retry($call);

    expect(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(1)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not charge a replay after a zero-price settlement', function () {
    config(['ai-billing.pricing' => [
        'markup_bps' => 0,
        'minimum' => 0,
        'default_hold' => 0,
        'rates' => ['anthropic' => ['claude-test' => ['input' => 0, 'output' => 0]]],
    ]]);
    $authorization = authorize(usage(user()));
    $call = settle($authorization, 1, 1);
    config(['ai-billing.pricing.minimum' => 1]);

    app(LedgerGate::class)->settle($authorization, $call);

    expect(balance('wallet', user()))->toBe(1_000)
        ->and(balance('ai.revenue'))->toBe(0);
});

it('refuses to settle an authorization against another payer hold', function () {
    $other = user('bob');
    grant($other, 1_000);
    $authorization = authorize(usage(user()));
    $otherAuthorization = authorize(usage($other));
    $call = (new ModelCall)->forceFill([
        'id' => $authorization->id, 'outcome' => ModelCallOutcome::Accepted, 'provider' => 'anthropic', 'model' => 'claude-test',
        'input_tokens' => 1_000, 'output_tokens' => 100,
    ]);

    expect(fn () => app(LedgerGate::class)->settle($authorization->withReference($otherAuthorization->reference), $call))
        ->toThrow(LogicException::class);
});

it('settles a call whose record failed to save, keyed on the authorization id', function () {
    $authorization = authorize(usage(user()));
    $call = (new ModelCall)->forceFill([
        'id' => $authorization->id, 'outcome' => ModelCallOutcome::Accepted, 'provider' => 'anthropic', 'model' => 'claude-test',
        'input_tokens' => 1_000_000, 'output_tokens' => 100_000, 'currency' => 'USD', 'cost_nanos' => 4_500_000_000,
    ]);

    app(LedgerGate::class)->settle($authorization, $call);
    app(LedgerGate::class)->settle($authorization, $call);

    expect($call->exists)->toBeFalse()
        ->and(balance('wallet', user()))->toBe(100)
        ->and(CallPosting::query()->where('call_id', $authorization->id)->count())->toBe(2);
});

it('charges the minimum when the provider reported no usage', function () {
    $authorization = authorize(usage(user()));
    app(Tracker::class)->settle($authorization, null);

    expect(balance('ai.revenue'))->toBe(1)
        ->and(balance('wallet', user()))->toBe(999)
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(0);
});

it('keeps one hold for every call of a subject and charges the call that succeeds', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $tracker = app(Tracker::class);

    $first = authorize(usage(user(), $work, new TokenUsage(1_000_000, 100_000)));
    $tracker->void($first, new TokenUsage(1_000, 100), ModelCallOutcome::Rejected);
    $second = authorize(usage(user(), $work));
    $tracker->void($second);
    $third = authorize(usage(user(), $work));

    expect([$second->reference, $third->reference])->each->toBe($first->reference)
        ->and(Hold::query()->count())->toBe(1)
        ->and(balance('ai.held', user()))->toBe(900);

    settle($third);

    expect(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(holdOf($first)->status)->toBe(Hold::SETTLED)
        ->and(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('opens a new hold for a subject once its hold is settled', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $first = authorize(usage(user(), $work, new TokenUsage(1_000, 100)));
    settle($first, 1_000, 100);
    $second = authorize(usage(user(), $work, new TokenUsage(1_000, 100)));

    expect($second->reference)->not->toBe($first->reference)
        ->and(Hold::query()->open()->count())->toBe(1);
});

it('lets a subject reuse its hold when everything else is held', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    authorize(usage(user(), $work, new TokenUsage(10_000_000, 1_000_000)));

    expect(balance('wallet', user()))->toBe(0)
        ->and(authorize(usage(user(), $work))->reference)->toBe(Hold::query()->value('id'));
});

it('refuses to reuse a zero-value subject hold when the wallet is empty', function () {
    config([
        'ai-billing.holds.per' => 'subject',
        'ai-billing.pricing.minimum' => 0,
        'ai-billing.pricing.default_hold' => 0,
    ]);
    $work = document();
    $authorization = authorize(usage(user(), $work));
    authorize(usage(user(), estimate: new TokenUsage(10_000_000, 1_000_000)));

    expect(holdOf($authorization)->amount)->toBe(0)
        ->and(balance('wallet', user()))->toBe(0)
        ->and(fn () => authorize(usage(user(), $work, new TokenUsage(1_000, 100))))->toThrow(OutOfCredit::class)
        ->and(fn () => authorize(usage(user(), $work)))->toThrow(OutOfCredit::class);
});

it('keeps a subject hold that another call reused when its own call is refused', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $first = authorize(usage(user(), $work));
    $hold = holdOf($first);
    $hold->wasRecentlyCreated = true;
    authorize(usage(user(), $work));

    expect(app(Holds::class)->releaseUnshared($hold))->toBeFalse()
        ->and(holdOf($first)->isOpen())->toBeTrue()
        ->and(holdOf($first)->reuses)->toBe(1);
});

it('releases an unshared hold when its own call is refused', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $hold = holdOf(authorize(usage(user(), document())));

    expect(app(Holds::class)->releaseUnshared($hold))->toBeTrue()
        ->and(balance('wallet', user()))->toBe(1_000);
});

it('releases the open hold of a subject that is given up', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    app(Tracker::class)->void(authorize(usage(user(), $work)));

    expect(app(Holds::class)->releaseFor($work))->toBeTrue()
        ->and(balance('wallet', user()))->toBe(1_000)
        ->and(app(Holds::class)->releaseFor($work))->toBeFalse();
});

it('charges through Tracker::track and voids a call that throws', function () {
    $tracker = app(Tracker::class);

    $reply = $tracker->track(usage(user()), fn () => ['usage' => ['input_tokens' => 1_000_000, 'output_tokens' => 100_000]]);

    expect($reply['usage']['input_tokens'])->toBe(1_000_000)
        ->and(balance('wallet', user()))->toBe(100);

    expect(fn () => $tracker->track(usage(user(), estimate: new TokenUsage(1, 1)), fn () => throw new RuntimeException('provider down')))->toThrow(RuntimeException::class)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(balance('ai.held', user()))->toBe(0);
});

it('has no default currency', function () {
    config(['ai-billing.currency' => null]);

    expect(fn () => authorize(usage(user())))->toThrow(InvalidArgumentException::class, 'Set ai-billing.currency');
});

it('refuses to post nanos into the user ledger', function () {
    config(['ai-billing.ledgers.house' => 'credit']);
    $call = settle(authorize(usage(user())));

    expect(fn () => app(Holds::class)->cost($call))->toThrow(LogicException::class, 'ledger of its own')
        ->and($call->settlement_failed_at)->not->toBeNull()
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(0);
});

it('refuses a house ledger that holds other accounts', function () {
    app(LedgerWriter::class)->post(new BillingPosting('ai-costs', 'invoice', 'invoice:1', fn (Accounts $accounts): array => [
        new Line($accounts->system('expenses', 'USD'), 500),
        new Line($accounts->system('bank', 'USD', allowsNegative: true), -500),
    ]));
    $call = settle(authorize(usage(user())));

    expect(fn () => app(Holds::class)->cost($call))->toThrow(LogicException::class, 'holds account')
        ->and(LedgerTransaction::query()->where('type', 'ai_cost')->count())->toBe(0);
});

it('charges a second call that shares a closed subject hold from the wallet', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $first = authorize(usage(user(), $work, new TokenUsage(100_000, 10_000)));
    $second = authorize(usage(user(), $work));

    settle($first, 100_000, 10_000);
    settle($second, 100_000, 10_000);

    expect($second->reference)->toBe($first->reference)
        ->and(balance('wallet', user()))->toBe(1_000 - 180)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('prices by the subject with a pricer of your own', function () {
    app()->bind(Pricer::class, fn () => new class implements Pricer
    {
        public function estimate(UsageRequest $request): int
        {
            return $request->subject->getAttribute('title') === 'summary' ? 5 : throw new NotPriced('No price for this work.');
        }

        public function price(ModelCall $call): int
        {
            return $call->subject?->getAttribute('title') === 'summary' ? 5 : 0;
        }
    });

    settle(authorize(usage(user(), document('summary'))));

    expect(balance('ai.revenue'))->toBe(5)
        ->and(fn () => authorize(usage(user(), document('essay'))))->toThrow(NotPriced::class);
});
