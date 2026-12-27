<?php

namespace Ikidnapmyself\AiBilling\Pricing;

use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use OverflowException;

/**
 * Prices from `ai-billing.pricing`: rates per million tokens, a markup in basis points rounded up once, a flat
 * amount per call and a minimum. A call without reported usage costs the minimum plus the flat amount.
 */
final class RatePricer implements Pricer
{
    public function __construct(private Repository $config) {}

    public function estimate(UsageRequest $request): int
    {
        $rate = $this->rate($request->provider, $request->model);

        return $request->estimate === null
            ? max($this->setting('default_hold'), $this->total($rate, null))
            : $this->total($rate, $request->estimate);
    }

    public function price(ModelCall $call): int
    {
        $rate = $this->rate($call->provider, $call->model);
        $usage = $call->input_tokens === null || $call->output_tokens === null
            ? null
            : new TokenUsage($call->input_tokens, $call->output_tokens, $call->cache_read_tokens, $call->cache_write_tokens);

        return $this->total($rate, $usage);
    }

    /**
     * @param  array{input: int, output: int, cache_read: int, cache_write: int, per_call: int}  $rate
     */
    private function total(array $rate, ?TokenUsage $usage): int
    {
        $tokens = 0;

        if ($usage !== null) {
            $cost = self::add(
                self::add(self::mul($usage->uncachedInputTokens(), $rate['input']), self::mul($usage->cacheReadTokens ?? 0, $rate['cache_read'])),
                self::add(self::mul($usage->cacheWriteTokens ?? 0, $rate['cache_write']), self::mul($usage->outputTokens, $rate['output'])),
            );
            $multiplier = self::add(10_000, $this->setting('markup_bps'));
            $divisor = 1_000_000 * 10_000;
            // cost × multiplier ÷ divisor, split at the divisor so the product can't overflow when the price fits.
            $remainder = self::mul($cost % $divisor, $multiplier);
            $tokens = self::add(
                self::mul(intdiv($cost, $divisor), $multiplier),
                intdiv($remainder, $divisor) + ($remainder % $divisor > 0 ? 1 : 0),
            );
        }

        return self::add($rate['per_call'], max($this->setting('minimum'), $tokens));
    }

    /**
     * Every operand is a non-negative integer.
     */
    private static function mul(int $a, int $b): int
    {
        return $b === 0 || $a <= intdiv(PHP_INT_MAX, $b) ? $a * $b : throw new OverflowException('A price is too large to charge.');
    }

    private static function add(int $a, int $b): int
    {
        return $a <= PHP_INT_MAX - $b ? $a + $b : throw new OverflowException('A price is too large to charge.');
    }

    /**
     * @return array{input: int, output: int, cache_read: int, cache_write: int, per_call: int}
     */
    private function rate(string $provider, string $model): array
    {
        $rates = $this->config->get('ai-billing.pricing.rates');
        $rate = is_array($rates) && is_array($rates[$provider] ?? null) ? ($rates[$provider][$model] ?? null) : null;

        if (! is_array($rate)) {
            throw new NotPriced("There's no price for {$provider} {$model}.");
        }

        $input = self::int($rate, 'input', 0);

        return [
            'input' => $input,
            'output' => self::int($rate, 'output', 0),
            'cache_read' => self::int($rate, 'cache_read', $input),
            'cache_write' => self::int($rate, 'cache_write', $input),
            'per_call' => self::int($rate, 'per_call', 0),
        ];
    }

    /**
     * @param  'markup_bps'|'minimum'|'default_hold'  $key
     */
    private function setting(string $key): int
    {
        $value = $this->config->get("ai-billing.pricing.{$key}", 0);

        return is_int($value) && $value >= 0 ? $value : throw new InvalidArgumentException("ai-billing.pricing.{$key} must be a non-negative integer.");
    }

    /**
     * @param  array<mixed>  $rate
     */
    private static function int(array $rate, string $key, int $default): int
    {
        $value = $rate[$key] ?? $default;

        return is_int($value) && $value >= 0 ? $value : throw new InvalidArgumentException("A billing rate's [{$key}] must be a non-negative integer.");
    }
}
