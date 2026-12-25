<?php

namespace Ikidnapmyself\AiBilling\Pricing;

use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;

/**
 * What a user pays for a call, in minor units of the billing currency.
 */
interface Pricer
{
    /**
     * What to hold before the call is made.
     *
     * @throws NotPriced when the call can't be priced, which refuses it
     */
    public function estimate(UsageRequest $request): int;

    /**
     * What the user pays once the call succeeded, from the usage the provider reported.
     */
    public function price(ModelCall $call): int;
}
