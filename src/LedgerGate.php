<?php

namespace Ikidnapmyself\AiBilling;

use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Holds\Holds;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiBilling\Pricing\Pricer;
use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Charges the actor of each call from their wallet. Authorize holds the estimated price, settle charges the real
 * price and gives back the rest, void gives back the hold. The house's cost goes to the provider's payable.
 *
 * The authorization's reference is the hold id. An inner gate runs after the wallet check, and its own reference
 * isn't kept.
 */
final class LedgerGate implements UsageGate
{
    public function __construct(
        private Holds $holds,
        private Pricer $pricer,
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * @throws OutOfCredit when the actor's wallet is empty
     * @throws NotPriced when the model has no price
     * @throws UsageRefused when the inner gate refuses, or the call has no actor to charge
     */
    public function authorize(UsageRequest $request): Authorization
    {
        $payer = $request->actor ?? throw new UsageRefused('A billed call needs an actor to charge.');
        $estimate = $this->pricer->estimate($request);
        $per = $this->per();

        if (! ($per === Hold::PER_SUBJECT && $this->holds->openFor($request->subject) !== null) && ($balance = $this->holds->available($payer)) <= 0) {
            throw $this->holds->outOfCredit($balance, $estimate);
        }

        $authorization = $this->inner()?->authorize($request) ?? new Authorization($request);

        return $authorization->withReference($this->holds->place($payer, $request->subject, $estimate, $per)->id);
    }

    public function settle(Authorization $authorization, ModelCall $call): void
    {
        $this->holds->settle($this->hold($authorization), $call, $this->pricer->price($call), $authorization->request->actor);
        $this->holds->cost($call);
        $this->inner()?->settle($authorization->withReference(null), $call);
    }

    /**
     * A hold per call is released. A hold per subject stays open for the next attempt.
     */
    public function void(Authorization $authorization, ModelCall $call): void
    {
        $hold = $this->hold($authorization);

        if ($hold !== null && $hold->per === Hold::PER_CALL) {
            $this->holds->release($hold);
        }

        $this->holds->cost($call);
        $this->inner()?->void($authorization->withReference(null), $call);
    }

    private function hold(Authorization $authorization): ?Hold
    {
        return Str::isUuid($authorization->reference) ? Hold::query()->find($authorization->reference) : null;
    }

    private function per(): string
    {
        $per = $this->config->get('ai-billing.holds.per', Hold::PER_CALL);

        return is_string($per) ? $per : Hold::PER_CALL;
    }

    private function inner(): ?UsageGate
    {
        $class = $this->config->get('ai-billing.inner_gate');

        if ($class === null || $class === '') {
            return null;
        }

        $gate = is_string($class) && $class !== self::class ? $this->container->make($class) : null;

        return $gate instanceof UsageGate ? $gate : throw new InvalidArgumentException('ai-billing.inner_gate must be null or another class that implements '.UsageGate::class.'.');
    }
}
