# Laravel AI billing: charge users credits for AI usage

[![CI](https://github.com/ikidnapmyself/laravel-ai-billing/actions/workflows/ci.yml/badge.svg)](https://github.com/ikidnapmyself/laravel-ai-billing/actions/workflows/ci.yml)

**[See it work on the website →](https://ikidnapmyself.github.io/laravel-ai-billing/)** Run a wallet in the browser: start calls, let them succeed, overrun or fail, and watch each posting land.

Charges the users of your Laravel app for the AI calls they make, from a credit wallet in a tamper-evident double-entry ledger. It joins two packages: [laravel-ai-cost-tracker](https://github.com/ikidnapmyself/laravel-ai-cost-tracker) records and prices every model call, and [laravel-double-entry-ledger](https://github.com/ikidnapmyself/laravel-double-entry-ledger) keeps the books.

- **Hold, then settle.** Before a call, the estimated price is held from the user's wallet. After it, the real price is charged and the rest goes back, in one posting. A failed call gives the whole hold back.
- **Exactly once.** Every posting is keyed on the call's id, which exists from authorization onward. A retried or replayed settle charges nothing more.
- **A served reply is always charged.** When the real price is above the hold, the shortfall overdraws the wallet rather than losing the reply.
- **One hold for a piece of work.** Optionally, every call for one subject shares a hold, so retries and fallbacks are covered and only the call that succeeds is charged.
- **House costs in the provider's currency.** What the provider bills for each call is posted to a separate ledger, in its own currency. No exchange happens inside a posting.
- **A sweeper and audits.** Holds a dead worker left behind are released. Daily audits check that accepted calls were charged and nothing else was.

## Requirements

- PHP 8.4 or later with `ext-sodium`
- Laravel 13
- SQLite, MySQL 8.0.17 or later, or PostgreSQL. Concurrent calls on one wallet need MySQL or PostgreSQL.

## Quick start

```bash
composer require ikidnapmyself/laravel-ai-billing
php artisan vendor:publish --tag=ledger-config
php artisan vendor:publish --tag=ai-cost-tracker-config
php artisan vendor:publish --tag=ai-billing-config
```

Name the two ledgers billing posts to, in `config/ledger.php`. Users' credit lives in one, and what providers bill the house in the other. Those costs are in nanos, which `decimals` tells anything that displays them:

```php
'ledgers' => [
    'credit' => ['genesis' => null],
    'ai-costs' => ['genesis' => null, 'decimals' => 9],
],
```

Send every call through the billing gate, and give the model its list price, in `config/ai-cost-tracker.php`:

```php
'gate' => Ikidnapmyself\AiBilling\LedgerGate::class,

'prices' => [
    'anthropic' => [
        'claude-sonnet-4-5' => ['currency' => 'USD', 'input' => 3_000, 'output' => 15_000],
    ],
],
```

Set what users pay, in `config/ai-billing.php`. There's no default currency, so name yours. Rates are in minor units of `currency`, cents here, per million tokens. The rates below are made up, so set your own. `markup_bps` adds a percentage on top of them if you want one, and is 0 by default:

```php
'currency' => 'EUR',

'pricing' => [
    'markup_bps' => 0,
    'minimum' => 1,
    'default_hold' => 100,
    'rates' => [
        'anthropic' => [
            'claude-sonnet-4-5' => ['input' => 500, 'output' => 2_000],
        ],
    ],
],
```

Then migrate:

```bash
php artisan migrate
```

Give a user credit. A grant is an ordinary ledger posting into the user's `wallet`:

```php
namespace App\Ledger;

use App\Models\User;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;

final class Grant extends Posting
{
    public function __construct(private User $user, private int $cents) {}

    public function ledger(): string
    {
        return 'credit';
    }

    public function type(): string
    {
        return 'grant';
    }

    public function idempotencyKey(): string
    {
        return "grant:{$this->user->id}";
    }

    public function lines(Accounts $accounts): array
    {
        return [
            new Line($accounts->system('issuance', 'EUR', allowsNegative: true), -$this->cents),
            new Line($accounts->of($this->user, 'wallet', 'EUR'), $this->cents),
        ];
    }
}
```

Make a call through the tracker, with the user as its actor:

```php
use App\Ledger\Grant;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;

app(LedgerWriter::class)->post(new Grant($user, 500));

$tracker = app(Tracker::class);

$authorization = $tracker->authorize(new UsageRequest(
    'anthropic', 'claude-sonnet-4-5', subject: $user, actor: $user,
    estimate: new TokenUsage(inputTokens: 100_000, outputTokens: 20_000),
));

app(Balances::class)->balance('credit', 'wallet', 'EUR', $user);  // 410: 90 cents are on hold

// Call the provider here.

$tracker->settle($authorization, new TokenUsage(inputTokens: 80_000, outputTokens: 10_000));

app(Balances::class)->balance('credit', 'wallet', 'EUR', $user);  // 440: the call cost 60 cents
app(Balances::class)->balance('credit', 'ai.revenue', 'EUR');     // 60
app(Balances::class)->balance('ai-costs', 'ai.cost', 'USD');      // 390000000 nanos, $0.39
```

`Tracker::track()` does the same around a closure, and voids the call when the closure throws. See the cost tracker's README for usage sources, caps and reconciliation.

## How a call moves credit

The user ledger holds these accounts, all in `currency`:

| Account | Owner | Holds |
| --- | --- | --- |
| `wallet` | the user | what they can spend. Your app grants or sells credit into it. |
| `ai.held` | the user | credit set aside for calls in flight |
| `ai.revenue` | the house | what users paid for AI calls |

| Step | Posting | Lines |
| --- | --- | --- |
| authorize | `ai_hold`, key `ai:hold:{hold}` | `wallet` −H, `ai.held` +H |
| settle | `ai_charge`, key `ai:charge:{call}` | `ai.held` −H, `ai.revenue` +P, `wallet` +(H−P) |
| void | `ai_release`, key `ai:release:{hold}` | `ai.held` −H, `wallet` +H |
| any call with a cost | `ai_cost` in the house ledger, key `ai:cost:{call}` | `ai.cost` +C, `ai.payable.{provider}` −C |

H is the hold, P the price, C what the provider bills. When P is above H, the `wallet` line is negative and marked as an overdraw.

Each call's charge and cost are linked to their ledger transactions in `ai_call_postings`, one row per call and kind. A hold's state is in `ai_billing_holds`. Inner gate references are stored by call in `ai_billing_inner_references`. These tables live on the ledger's connection, so a hold and its posting commit together.

## Holds

### Sizing

A hold is the estimate from the pricer, or `pricing.default_hold` when the request has no estimate. A call is refused while the wallet is at 0 or below. A positive wallet that can't cover the estimate holds what it has, and settlement overdraws it for the rest. Set `holds.require_full` to refuse those calls instead.

Two calls on one wallet at the same moment are serialized by the ledger, so the second hold sees what the first left.

### Per call or per subject

With `holds.per` at `call`, each call gets its own hold, and a void releases it.

With `subject`, every call for one subject shares the subject's open hold. That fits work that may take several calls, such as a retry after a rejected reply or a fallback to a second model. A void leaves the hold open for the next attempt. The first call that succeeds is charged from it and closes it, and the work costs what that call cost. A call for the subject authorized after that opens a new hold.

Calls for one subject that run at the same time share its open hold. The first to succeed closes it, and any other that succeeds is charged its own price straight from the wallet, overdrawing it if need be. Each successful call is charged once either way, so the total is the same as with a hold per call. To give up on work before any call succeeded:

```php
app(Ikidnapmyself\AiBilling\Holds\Holds::class)->releaseFor($document);
```

### Leftover holds

A worker can die between authorize and settle. A hold that's still open `holds.ttl_minutes` after its last call was authorized is released by the sweeper:

```php
Schedule::command('ai-billing:sweep')->everyFifteenMinutes();
```

The sweeper and a late settle both lock the hold before they post, so only one of them closes it. A settle that arrives after the sweep still charges the call, from the wallet, once.

## Charging exactly once

The tracker gives every authorization a UUID, and the call's record takes the same id. Charges and costs are keyed on it. Holds are keyed on their own id, which the authorization carries as its reference. A replayed settle, a `Tracker::retry()` or `ai-cost-tracker:retry-settlements` charges nothing more. A call whose record failed to save is still settled by id. A free call is settled too, with a charge of 0 and no ledger transaction, so a replay after a price change charges nothing. Settle and void refuse a call that isn't the authorization's, or a hold placed for another payer or subject.

## Refusals

`LedgerGate::authorize()` refuses with a subclass of the tracker's `UsageRefused`:

- `OutOfCredit` when the wallet is empty, with `out_of_credit_message` as its message, passed through `__()` so you can translate it. It carries the `balance` and the amount `needed`.
- `NotPriced` when the model has no rate.
- `UsageRefused` when the request has no actor, since there's no one to charge.

The wallet is checked first and the hold placed. Then the inner gate in `inner_gate` runs, by default the tracker's `CapOnlyGate` with its daily caps. Set it to null for none, or to your own gate for limits that aren't about credit. If the inner gate refuses, the hold placed for this call is released, unless a later call for the subject has reused it. The inner gate's reference is stored separately by call id and returned to it on settle and void, including retries.

## Pricing

`RatePricer` prices a call from `pricing.rates`:

```
price = per_call + max(minimum, ceil(token_cost × (10,000 + markup_bps) ÷ (1,000,000 × 10,000)))
```

The token cost is uncached input, cache reads and cache writes at their rates, and output at its rate, in minor units per million tokens. `cache_read` and `cache_write` fall back to `input`. A call the provider returned no usage for costs `per_call + minimum`.

### Your own pricer

`RatePricer` prices by provider and model. To price by what the work is instead, such as a set price per kind of task or rates per class of work, set `pricer` to a class that implements `Ikidnapmyself\AiBilling\Pricing\Pricer`. `estimate()` sizes the hold and may throw `NotPriced` to refuse the call. `price()` gets the call's record, with its subject, tokens and cost.

```php
namespace App\Billing;

use App\Models\Task;
use Ikidnapmyself\AiBilling\Exceptions\NotPriced;
use Ikidnapmyself\AiBilling\Pricing\Pricer;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Database\Eloquent\Model;

final class TaskPricer implements Pricer
{
    private const CENTS = ['summary' => 5, 'translation' => 12];

    public function estimate(UsageRequest $request): int
    {
        return $this->priceOf($request->subject);
    }

    public function price(ModelCall $call): int
    {
        return $this->priceOf($call->subject);
    }

    private function priceOf(?Model $subject): int
    {
        return $subject instanceof Task && isset(self::CENTS[$subject->kind])
            ? self::CENTS[$subject->kind]
            : throw new NotPriced('This kind of task has no price.');
    }
}
```

```php
// config/ai-billing.php
'pricer' => App\Billing\TaskPricer::class,
'holds' => ['per' => 'subject', 'ttl_minutes' => 60, 'require_full' => false],
```

A price per piece of work goes with holds per subject, so a retry or a fallback model doesn't charge the work twice. A rate per class of work works the same way: look the class up from the subject, then price the call's tokens at its rates.

## House costs

The house ledger records what each call costs the house at list price: accepted, rejected and failed calls alike, when the tracker priced them. Amounts are **nanos** of the provider's currency, the unit the tracker prices in, so even a fraction of a cent is exact. An account in minor units of the same currency in that ledger would mix units without anything noticing, so:

- `ledgers.house` must be a ledger of its own. Naming the user ledger throws.
- A cost posting throws when the house ledger holds any account besides `ai.cost` and `ai.payable.*`. Record invoices and payments in another ledger.

Set `ledgers.house` to null to skip house costs. The provider's invoice is still the truth: record it however your books do, in minor units, in another ledger.

## Audits

```php
Schedule::command('ai-billing:audit')->dailyAt('03:00');
```

For yesterday in UTC, or `--date=Y-m-d`, it lists:

- accepted calls with an actor that have no charge, such as a settlement that failed and wasn't retried;
- charges for calls that were rejected, failed or aren't recorded.

It fails when it finds anything. `Ikidnapmyself\AiBilling\Audits\Audits` returns the same findings as a list of sentences.

## Configuration

| Key | Default | |
| --- | --- | --- |
| `currency` | none | What users pay in, an ISO 4217 code. Required. |
| `ledgers.user`, `ledgers.house` | `credit`, `ai-costs` | Both must be in `ledger.ledgers`. `house` may be null. |
| `accounts.*` | see above | Account codes. `wallet_allows_negative` must match how your app created the wallet. |
| `holds.per` | `call` | `call` or `subject`. |
| `holds.ttl_minutes` | `60` | When the sweeper may release an open hold. |
| `holds.require_full` | `false` | Refuse a call the wallet can't fully cover. |
| `inner_gate` | `CapOnlyGate::class` | The gate that runs once the hold is placed. |
| `out_of_credit_message` | `You're out of credit.` | The refusal users see. |
| `pricer` | `RatePricer::class` | |
| `pricing.*` | | Rates, markup, minimum and default hold. |
| `tables.*` | `ai_billing_holds`, `ai_call_postings`, `ai_billing_inner_references` | |

The ledger's verifier covers every posting this package makes. Run `ledger:verify` as its README describes.

## Upgrading

Read the "Upgrading" part of each release in the [changelog](CHANGELOG.md) before you update. While the version starts with 0, a new minor version can need changes, so Composer doesn't install it until you ask for it. Going from 0.1 to 0.2 can't be undone after the first posting.

## Testing

```bash
composer test
composer lint
composer analyse
```

The concurrency tests fork writers and need MySQL or PostgreSQL: set `DB_CONNECTION`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`.

## License

MIT
