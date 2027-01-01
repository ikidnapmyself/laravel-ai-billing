<?php

namespace Ikidnapmyself\AiBilling\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Database\BillingDatabase;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Credit set aside from a payer's wallet for one call, or for the calls of one subject. The credit itself moves
 * through ledger postings. This row tracks whether the hold is still open.
 *
 * @property string $id
 * @property string $payer_type
 * @property string $payer_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $per
 * @property string|null $open_subject
 * @property string $currency
 * @property string $wallet_account_id
 * @property string $held_account_id
 * @property int $amount
 * @property int|null $charged
 * @property int $reuses
 * @property string $status
 * @property string|null $placed_transaction_id
 * @property string|null $closed_transaction_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $closed_at
 * @property-read Model|null $payer
 * @property-read Model|null $subject
 */
class Hold extends Model
{
    use HasUuids;

    public const OPEN = 'open';

    public const SETTLED = 'settled';

    public const RELEASED = 'released';

    public const PER_CALL = 'call';

    public const PER_SUBJECT = 'subject';

    public $timestamps = false;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function getTable(): string
    {
        return BillingDatabase::table('holds');
    }

    public function getConnectionName(): ?string
    {
        return BillingDatabase::connectionName() ?? parent::getConnectionName();
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payer(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpired(Builder $query, ?CarbonImmutable $now = null): Builder
    {
        return $query->open()->where('expires_at', '<', $now ?? CarbonImmutable::now('UTC'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'charged' => 'integer',
            'reuses' => 'integer',
            'created_at' => UtcDateTime::class,
            'expires_at' => UtcDateTime::class,
            'closed_at' => UtcDateTime::class,
        ];
    }
}
