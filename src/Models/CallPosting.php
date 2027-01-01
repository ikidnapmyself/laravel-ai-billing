<?php

namespace Ikidnapmyself\AiBilling\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Database\BillingDatabase;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links one model call to a ledger transaction: the user's `charge` or the house's `cost`. One of each per call.
 *
 * @property int $id
 * @property string $call_id
 * @property string $kind
 * @property string|null $hold_id
 * @property string $ledger
 * @property string|null $transaction_id
 * @property int $amount
 * @property string $currency
 * @property CarbonImmutable $created_at
 * @property-read LedgerTransaction|null $transaction
 * @property-read Hold|null $hold
 */
class CallPosting extends Model
{
    public const CHARGE = 'charge';

    public const COST = 'cost';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function getTable(): string
    {
        return BillingDatabase::table('call_postings');
    }

    public function getConnectionName(): ?string
    {
        return BillingDatabase::connectionName() ?? parent::getConnectionName();
    }

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'transaction_id');
    }

    /**
     * @return BelongsTo<Hold, $this>
     */
    public function hold(): BelongsTo
    {
        return $this->belongsTo(Hold::class, 'hold_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'created_at' => UtcDateTime::class,
        ];
    }
}
