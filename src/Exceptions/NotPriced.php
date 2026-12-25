<?php

namespace Ikidnapmyself\AiBilling\Exceptions;

use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;

/**
 * The call has no price for the user, so it isn't made.
 */
class NotPriced extends UsageRefused {}
