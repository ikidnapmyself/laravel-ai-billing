<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => grant(user(), 1_000));

it('releases a hold whose call was never settled or voided', function () {
    $authorization = authorize(usage(user()));
    $this->travel(61)->minutes();

    $this->artisan('ai-billing:sweep')->expectsOutput('Released 1 expired hold.')->assertSuccessful();

    expect(holdOf($authorization)->status)->toBe(Hold::RELEASED)
        ->and(balance('wallet', user()))->toBe(1_000)
        ->and(balance('ai.held', user()))->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('leaves holds that have not expired', function () {
    $authorization = authorize(usage(user()));
    $this->travel(59)->minutes();

    expect(app(Holds::class)->sweep())->toBe(0)
        ->and(holdOf($authorization)->isOpen())->toBeTrue();
});

it('charges a settle that arrives after the sweep once, from the wallet', function () {
    $authorization = authorize(usage(user()));
    $this->travel(2)->hours();
    app(Holds::class)->sweep();

    settle($authorization);
    settle($authorization);

    expect(app(Holds::class)->sweep(CarbonImmutable::now('UTC')->addDay()))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'ai_release')->count())->toBe(1)
        ->and(LedgerTransaction::query()->where('type', 'ai_charge')->count())->toBe(1)
        ->and(balance('wallet', user()))->toBe(100)
        ->and(holdOf($authorization)->status)->toBe(Hold::RELEASED)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not release a hold that a settle closed first', function () {
    $authorization = authorize(usage(user()));
    settle($authorization);
    $this->travel(2)->hours();

    expect(app(Holds::class)->sweep())->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'ai_release')->count())->toBe(0)
        ->and(balance('wallet', user()))->toBe(100);
});

it('extends the hold of a subject each time a call reuses it', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $authorization = authorize(usage(user(), $work));
    $this->travel(50)->minutes();
    authorize(usage(user(), $work));
    $this->travel(50)->minutes();

    expect(app(Holds::class)->sweep())->toBe(0)
        ->and(holdOf($authorization)->isOpen())->toBeTrue();
});

it('does not sweep a subject hold extended after the expired holds were selected', function () {
    config(['ai-billing.holds.per' => 'subject']);
    $work = document();
    $authorization = authorize(usage(user(), $work));
    $this->travel(61)->minutes();
    $extended = false;

    DB::listen(function (QueryExecuted $query) use ($work, &$extended): void {
        if (! $extended && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'expires_at')) {
            $extended = true;
            authorize(usage(user(), $work));
        }
    });

    expect(app(Holds::class)->sweep())->toBe(0)
        ->and($extended)->toBeTrue()
        ->and(holdOf($authorization)->isOpen())->toBeTrue();
});
