<?php

namespace Ikidnapmyself\AiBilling\Holds;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiBilling\Database\BillingDatabase;
use Ikidnapmyself\AiBilling\Exceptions\OutOfCredit;
use Ikidnapmyself\AiBilling\Models\CallPosting;
use Ikidnapmyself\AiBilling\Models\Hold;
use Ikidnapmyself\AiBilling\Postings\BillingPosting;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Places, settles and releases holds. Every step locks the hold row, then lets the ledger writer lock its head and
 * accounts, and reads the hold's status under its lock, so a late settle and the sweeper can't both close a hold.
 */
final class Holds
{
    public function __construct(private LedgerWriter $writer, private Balances $balances, private Repository $config) {}

    /**
     * The wallet balance a new hold would draw on.
     */
    public function available(Model $payer): int
    {
        return $this->balances->balance($this->userLedger(), $this->code('wallet'), $this->currency(), $payer);
    }

    /**
     * What the payer has on hold right now.
     */
    public function held(Model $payer): int
    {
        return $this->balances->balance($this->userLedger(), $this->code('held'), $this->currency(), $payer);
    }

    public function openFor(Model $subject): ?Hold
    {
        return Hold::query()->open()->where('open_subject', self::subjectKey($subject))->first();
    }

    /**
     * Places a hold for one call, or with `per` subject reuses the subject's open hold and extends it.
     *
     * @throws OutOfCredit when the wallet is at 0 or below, or can't cover the estimate with `require_full`
     */
    public function place(Model $payer, Model $subject, int $estimate, string $per): Hold
    {
        if ($estimate < 0) {
            throw new InvalidArgumentException("A hold can't be {$estimate}.");
        }

        if (! in_array($per, [Hold::PER_CALL, Hold::PER_SUBJECT], true)) {
            throw new InvalidArgumentException("ai-billing.holds.per must be call or subject, got [{$per}].");
        }

        $attempt = fn (): Hold => BillingDatabase::connection()->transaction(fn (): Hold => $this->placeLocked($payer, $subject, $estimate, $per), LedgerWriter::ATTEMPTS);

        try {
            return $attempt();
        } catch (UniqueConstraintViolationException) {
            // Another call for the subject opened its hold first. Now it's there to reuse.
            return $attempt();
        }
    }

    /**
     * Charges a successful call. From an open hold the price is taken and the rest goes back to the wallet, in one
     * posting, and the hold closes. When the hold is closed already, or there's none, the price comes from the
     * wallet. A price above what's held overdraws the wallet, so a served reply is always charged. A replay charges
     * nothing more.
     */
    public function settle(?Hold $hold, ModelCall $call, int $price, ?Model $payer): void
    {
        if ($price < 0) {
            throw new InvalidArgumentException("A price can't be {$price}.");
        }

        BillingDatabase::connection()->transaction(function () use ($hold, $call, $price, $payer): void {
            $hold = $hold === null ? null : Hold::query()->lockForUpdate()->find($hold->id);

            if (CallPosting::query()->where('call_id', $call->id)->where('kind', CallPosting::CHARGE)->exists()) {
                return;
            }

            if ($hold === null && $payer === null) {
                throw new LogicException("Call {$call->id} has no hold and no payer to charge.");
            }

            $open = $hold !== null && $hold->isOpen();
            $held = $open ? $hold->amount : 0;
            $currency = $hold === null ? $this->currency() : $hold->currency;
            $transaction = null;

            if ($held !== 0 || $price !== 0) {
                $transaction = $this->writer->post(new BillingPosting(
                    $this->userLedger(),
                    BillingPosting::CHARGE,
                    "ai:charge:{$call->id}",
                    fn (Accounts $accounts): array => $this->settlementLines($accounts, $hold, $payer, $currency, $held, $price),
                    ['call' => $call->id, 'hold' => $hold?->id, 'held' => $held, 'price' => $price, 'provider' => $call->provider, 'model' => $call->model],
                ));
                $this->link($transaction, $call, CallPosting::CHARGE, $hold?->id, $price, $currency);
            } else {
                // Nothing moved, but the call is settled. The link keeps a replay from charging it later.
                $this->linkFree($call, $hold?->id, $currency);
            }

            if ($open) {
                $this->close($hold, Hold::SETTLED, $transaction?->id, $price);
            }
        }, LedgerWriter::ATTEMPTS);
    }

    /**
     * Gives an open hold back to the wallet. A closed hold is left as it is. True when this call released it.
     */
    public function release(Hold $hold): bool
    {
        return $this->releaseIf($hold, null);
    }

    /**
     * Releases a hold its own call no longer needs, unless another call has reused it since.
     */
    public function releaseUnshared(Hold $hold): bool
    {
        return $this->releaseIf($hold, null, true);
    }

    /**
     * With $expiredBefore, releases only a hold still expired under its lock, since a call for its subject may have
     * extended it after the sweeper picked it.
     */
    private function releaseIf(Hold $hold, ?CarbonImmutable $expiredBefore, bool $unshared = false): bool
    {
        return BillingDatabase::connection()->transaction(function () use ($hold, $expiredBefore, $unshared): bool {
            $hold = Hold::query()->lockForUpdate()->find($hold->id);

            if ($hold === null || ! $hold->isOpen() || ($expiredBefore !== null && $hold->expires_at >= $expiredBefore) || ($unshared && $hold->reuses > 0)) {
                return false;
            }

            $transaction = $hold->amount === 0 ? null : $this->writer->post(new BillingPosting(
                $this->userLedger(),
                BillingPosting::RELEASE,
                "ai:release:{$hold->id}",
                fn (Accounts $accounts): array => $this->settlementLines($accounts, $hold, null, $hold->currency, $hold->amount, 0),
                ['hold' => $hold->id, 'held' => $hold->amount],
            ));

            $this->close($hold, Hold::RELEASED, $transaction?->id, 0);

            return true;
        }, LedgerWriter::ATTEMPTS);
    }

    /**
     * Releases the subject's open hold, for work that is given up before any call succeeded.
     */
    public function releaseFor(Model $subject): bool
    {
        $hold = $this->openFor($subject);

        return $hold !== null && $this->release($hold);
    }

    /**
     * Releases every open hold that expired before $now, oldest first. Returns how many it released.
     */
    public function sweep(?CarbonImmutable $now = null, int $limit = 1_000): int
    {
        $released = 0;
        $now ??= CarbonImmutable::now('UTC');

        foreach (Hold::query()->expired($now)->orderBy('expires_at')->limit($limit)->get() as $hold) {
            $released += $this->releaseIf($hold, $now) ? 1 : 0;
        }

        return $released;
    }

    /**
     * Posts what the provider bills for the call, in nanos of its currency, from AI cost to the provider's payable
     * in the house ledger. Rejected and failed calls are posted too when they carry a cost. Posted once per call.
     */
    public function cost(ModelCall $call): void
    {
        $ledger = $this->config->get('ai-billing.ledgers.house');

        if (! is_string($ledger) || $ledger === '' || $call->currency === null || ($call->cost_nanos ?? 0) <= 0) {
            return;
        }

        $nanos = (int) $call->cost_nanos;
        $currency = $call->currency;

        BillingDatabase::connection()->transaction(function () use ($call, $ledger, $nanos, $currency): void {
            $transaction = $this->writer->post(new BillingPosting(
                $ledger,
                BillingPosting::COST,
                "ai:cost:{$call->id}",
                function (Accounts $accounts) use ($ledger, $call, $currency, $nanos): array {
                    $this->assertHouseLedger($ledger);

                    return [
                        new Line($accounts->system($this->code('cost'), $currency), $nanos),
                        new Line($accounts->system($this->code('payable').'.'.$call->provider, $currency, allowsNegative: true), -$nanos),
                    ];
                },
                ['call' => $call->id, 'provider' => $call->provider, 'model' => $call->model, 'unit' => 'nanos', 'outcome' => $call->outcome->value],
            ));
            $this->link($transaction, $call, CallPosting::COST, null, $nanos, $currency);
        }, LedgerWriter::ATTEMPTS);
    }

    public static function subjectKey(Model $subject): string
    {
        return $subject->getMorphClass().':'.$subject->getKey();
    }

    public function currency(): string
    {
        $currency = $this->config->get('ai-billing.currency');

        if (! is_string($currency) || $currency === '') {
            throw new InvalidArgumentException('Set ai-billing.currency to the ISO 4217 currency users pay in.');
        }

        Accounts::assertCurrency($currency);

        return $currency;
    }

    private function placeLocked(Model $payer, Model $subject, int $estimate, string $per): Hold
    {
        $now = CarbonImmutable::now('UTC');
        $expires = $now->addMinutes($this->ttlMinutes());

        if ($per === Hold::PER_SUBJECT) {
            $existing = Hold::query()->open()->where('open_subject', self::subjectKey($subject))->lockForUpdate()->first();

            if ($existing !== null) {
                if ($existing->payer_type !== $payer->getMorphClass() || $existing->payer_id !== (string) $payer->getKey()) {
                    throw new LogicException('The open hold of this subject belongs to another payer.');
                }

                // A hold of 0 reserves nothing, so it can't stand in for credit the wallet no longer has.
                if ($existing->amount === 0) {
                    $this->assertCredit($this->available($payer), $estimate, (bool) $this->config->get('ai-billing.holds.require_full', false));
                }

                $existing->update(['expires_at' => $expires, 'reuses' => $existing->reuses + 1]);

                return $existing;
            }
        }

        $id = (string) Str::uuid7();
        $requireFull = (bool) $this->config->get('ai-billing.holds.require_full', false);
        $amount = 0;
        $accountIds = [];

        // The writer posts nothing for a hold of 0, so the wallet is only checked.
        $post = function (Accounts $accounts) use ($payer, $estimate, $requireFull, &$amount, &$accountIds): array {
            [$wallet, $held] = $this->walletAccounts($accounts, $payer);
            $accountIds = [$wallet->id, $held->id];
            $this->assertCredit($wallet->cached_balance, $estimate, $requireFull);
            $amount = min($estimate, $wallet->cached_balance);

            return [new Line($wallet, -$amount), new Line($held, $amount)];
        };

        $transaction = null;

        if ($estimate === 0) {
            $post(new Accounts($this->userLedger()));
        } else {
            $transaction = $this->writer->post(new BillingPosting(
                $this->userLedger(),
                BillingPosting::HOLD,
                "ai:hold:{$id}",
                $post,
                ['hold' => $id, 'subject' => self::subjectKey($subject), 'estimate' => $estimate],
            ));
        }

        return Hold::query()->create([
            'id' => $id,
            'payer_type' => $payer->getMorphClass(),
            'payer_id' => (string) $payer->getKey(),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'per' => $per,
            'open_subject' => $per === Hold::PER_SUBJECT ? self::subjectKey($subject) : null,
            'currency' => $this->currency(),
            'wallet_account_id' => $accountIds[0],
            'held_account_id' => $accountIds[1],
            'amount' => $amount,
            'reuses' => 0,
            'status' => Hold::OPEN,
            'placed_transaction_id' => $transaction?->id,
            'created_at' => $now,
            'expires_at' => $expires,
        ]);
    }

    /**
     * Takes $price out of $held, sends what's left back to the wallet, and overdraws the wallet for any shortfall.
     *
     * @return list<Line>
     */
    private function settlementLines(Accounts $accounts, ?Hold $hold, ?Model $payer, string $currency, int $held, int $price): array
    {
        [$wallet, $heldAccount] = $hold !== null
            ? [$accounts->locked($hold->wallet_account_id), $accounts->locked($hold->held_account_id)]
            : $this->walletAccounts($accounts, $payer ?? throw new LogicException('A charge without a hold needs a payer.'));
        $lines = [];

        if ($held > 0) {
            $lines[] = new Line($heldAccount, -$held);
        }

        if ($price > 0) {
            $lines[] = new Line($accounts->system($this->code('revenue'), $currency), $price);
        }

        if ($held !== $price) {
            $lines[] = new Line($wallet, $held - $price, overdraws: $held < $price);
        }

        return $lines;
    }

    /**
     * Resolves the payer's wallet and held accounts, creating them on first use. Called while the ledger head is
     * locked, so account locks keep the writer's order.
     *
     * @return array{LedgerAccount, LedgerAccount}
     */
    private function walletAccounts(Accounts $accounts, Model $payer): array
    {
        $allowsNegative = (bool) $this->config->get('ai-billing.accounts.wallet_allows_negative', false);

        return [
            $accounts->of($payer, $this->code('wallet'), $this->currency(), $allowsNegative),
            $accounts->of($payer, $this->code('held'), $this->currency()),
        ];
    }

    private function link(LedgerTransaction $transaction, ModelCall $call, string $kind, ?string $holdId, int $amount, string $currency): void
    {
        if (! $transaction->wasRecentlyCreated) {
            return;
        }

        CallPosting::query()->create([
            'call_id' => $call->id,
            'kind' => $kind,
            'hold_id' => $holdId,
            'ledger' => $transaction->ledger,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'currency' => $currency,
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function linkFree(ModelCall $call, ?string $holdId, string $currency): void
    {
        CallPosting::query()->create([
            'call_id' => $call->id,
            'kind' => CallPosting::CHARGE,
            'hold_id' => $holdId,
            'ledger' => $this->userLedger(),
            'transaction_id' => null,
            'amount' => 0,
            'currency' => $currency,
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function close(Hold $hold, string $status, ?string $transactionId, int $charged): void
    {
        $hold->update([
            'status' => $status,
            'open_subject' => null,
            'charged' => $charged,
            'closed_transaction_id' => $transactionId,
            'closed_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /**
     * House amounts are nanos, so a minor-unit account in the same ledger and currency would mix units unnoticed.
     */
    private function assertHouseLedger(string $ledger): void
    {
        if ($ledger === $this->userLedger()) {
            throw new LogicException('ai-billing.ledgers.house must be a ledger of its own, not the user ledger: it holds nanos, not minor units.');
        }

        $cost = $this->code('cost');
        $payable = $this->code('payable').'.';

        foreach (LedgerAccount::query()->where('ledger', $ledger)->distinct()->pluck('code') as $code) {
            if ($code !== $cost && ! str_starts_with((string) $code, $payable)) {
                throw new LogicException("The house ledger {$ledger} holds account {$code}. It must hold only provider costs in nanos, so keep other accounts in another ledger.");
            }
        }
    }

    private function assertCredit(int $balance, int $estimate, bool $requireFull): void
    {
        if ($balance <= 0 || ($requireFull && $balance < $estimate)) {
            throw $this->outOfCredit($balance, $estimate);
        }
    }

    public function outOfCredit(int $balance, int $estimate): OutOfCredit
    {
        $message = $this->config->get('ai-billing.out_of_credit_message');

        return new OutOfCredit((string) __(is_string($message) && $message !== '' ? $message : "You're out of credit."), $balance, $estimate);
    }

    private function userLedger(): string
    {
        $ledger = $this->config->get('ai-billing.ledgers.user');

        return is_string($ledger) && $ledger !== '' ? $ledger : throw new InvalidArgumentException('ai-billing.ledgers.user must name a ledger.');
    }

    /**
     * @param  'wallet'|'held'|'revenue'|'cost'|'payable'  $account
     */
    private function code(string $account): string
    {
        $code = $this->config->get("ai-billing.accounts.{$account}");

        return is_string($code) && $code !== '' ? $code : throw new InvalidArgumentException("ai-billing.accounts.{$account} must be an account code.");
    }

    private function ttlMinutes(): int
    {
        $ttl = $this->config->get('ai-billing.holds.ttl_minutes', 60);

        return is_int($ttl) && $ttl > 0 ? $ttl : throw new InvalidArgumentException('ai-billing.holds.ttl_minutes must be a positive integer.');
    }
}
