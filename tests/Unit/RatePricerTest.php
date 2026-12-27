<?php

use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiBilling\Pricing\RatePricer;
use Ikidnapmyself\AiBilling\Tests\Support\Document;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\UsageRequest;

function priced(array $rate, int $input, int $output, ?int $cacheRead = null, ?int $cacheWrite = null, array $pricing = []): int
{
    config(['ai-billing.pricing' => ['markup_bps' => 0, 'minimum' => 0, 'default_hold' => 0, ...$pricing, 'rates' => ['p' => ['m' => $rate]]]]);

    return app(RatePricer::class)->price((new ModelCall)->forceFill([
        'provider' => 'p', 'model' => 'm', 'outcome' => ModelCallOutcome::Accepted,
        'input_tokens' => $input, 'output_tokens' => $output, 'cache_read_tokens' => $cacheRead, 'cache_write_tokens' => $cacheWrite,
    ]));
}

it('applies the markup to the exact cost and rounds up once', function () {
    // 3,000 in and 800 out at 172 and 860 per million is 1,204,000 per million, doubled 2.408, rounded up to 3.
    expect(priced(['input' => 172, 'output' => 860], 3_000, 800, pricing: ['markup_bps' => 10_000]))->toBe(3);
});

it('prices a representable result without overflowing intermediate arithmetic', function () {
    expect(priced(['input' => 1_000_000_000], 1_000_000, 0))->toBe(1_000_000_000)
        ->and(priced(['input' => 1_000_000_000], 1, 0, pricing: ['markup_bps' => 10_000_000_000]))->toBe(1_000_001_000)
        ->and(priced(['input' => PHP_INT_MAX, 'output' => PHP_INT_MAX], 2, 2))->toBe(36_893_488_147_420)
        ->and(priced(['input' => 1], 1, 0, pricing: ['markup_bps' => PHP_INT_MAX]))->toBe(922_337_204);
});

it('rounds only after accumulating all token costs and markup', function () {
    expect(priced(['input' => 250_000, 'output' => 250_000], 1, 1, pricing: ['markup_bps' => 10_000]))->toBe(1)
        ->and(priced(['input' => 1_000_000], PHP_INT_MAX, 0))->toBe(PHP_INT_MAX)
        ->and(priced(['input' => 0], 1, 0, pricing: ['markup_bps' => PHP_INT_MAX]))->toBe(0);
});

it('rejects a final price that exceeds the integer limit', function () {
    expect(fn () => priced(['input' => PHP_INT_MAX], PHP_INT_MAX, 0))->toThrow(OverflowException::class)
        ->and(fn () => priced(['input' => 1_000_000, 'output' => 1], PHP_INT_MAX, 1))->toThrow(OverflowException::class)
        ->and(fn () => priced(['input' => 1_000_000, 'per_call' => 1], PHP_INT_MAX, 0))->toThrow(OverflowException::class);
});

it('prices cache reads and writes at their own rates, or the input rate', function () {
    expect(priced(['input' => 1_000_000, 'output' => 0, 'cache_read' => 500_000], 10, 0, cacheRead: 4, cacheWrite: 2))->toBe(4 + 2 + 2)
        ->and(priced(['input' => 1_000_000, 'output' => 0], 10, 0, cacheRead: 4))->toBe(10);
});

it('adds the amount per call and never charges below the minimum', function () {
    expect(priced(['input' => 1, 'output' => 1, 'per_call' => 7], 1, 1, pricing: ['minimum' => 2]))->toBe(9)
        ->and(priced(['input' => 0, 'output' => 0], 100, 100, pricing: ['minimum' => 5]))->toBe(5);
});

it('holds the default when the request has no estimate', function () {
    config(['ai-billing.pricing' => ['markup_bps' => 0, 'minimum' => 1, 'default_hold' => 250, 'rates' => ['p' => ['m' => ['input' => 1, 'output' => 1]]]]]);
    $pricer = app(RatePricer::class);

    expect($pricer->estimate(new UsageRequest('p', 'm', new Document)))->toBe(250)
        ->and($pricer->estimate(new UsageRequest('p', 'm', new Document, estimate: new TokenUsage(2_000_000, 1_000_000))))->toBe(3);
});

it('refuses a model without a rate', function () {
    config(['ai-billing.pricing.rates' => []]);

    expect(fn () => app(RatePricer::class)->estimate(new UsageRequest('p', 'x', new Document)))->toThrow(NotPriced::class);
});
