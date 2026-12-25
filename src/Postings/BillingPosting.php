<?php

namespace Ikidnapmyself\AiBilling\Postings;

use Closure;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;

/**
 * Every posting this package makes. Lines are built while the ledger head is locked, so they see current balances.
 */
final class BillingPosting extends Posting
{
    public const HOLD = 'ai_hold';

    public const CHARGE = 'ai_charge';

    public const RELEASE = 'ai_release';

    public const COST = 'ai_cost';

    /**
     * @param  Closure(Accounts): list<Line>  $lines
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        private string $ledger,
        private string $type,
        private string $key,
        private Closure $lines,
        private array $metadata = [],
    ) {}

    public function ledger(): string
    {
        return $this->ledger;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function idempotencyKey(): string
    {
        return $this->key;
    }

    public function lines(Accounts $accounts): array
    {
        return ($this->lines)($accounts);
    }

    public function metadata(): array
    {
        return $this->metadata;
    }
}
