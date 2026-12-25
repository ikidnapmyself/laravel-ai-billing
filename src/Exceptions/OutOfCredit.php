<?php

namespace Ikidnapmyself\AiBilling\Exceptions;

use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;

/**
 * The payer's wallet can't fund a hold. Its message is meant for the user.
 */
class OutOfCredit extends UsageRefused
{
    public function __construct(string $message, public readonly int $balance = 0, public readonly int $needed = 0)
    {
        parent::__construct($message);
    }
}
