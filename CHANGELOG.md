# Changelog

All notable changes to this package are listed here. It follows [Semantic Versioning](https://semver.org).

## 0.2.0 - unreleased

Moves to ledger 0.4 and cost tracker 0.2. Billing itself works as before: no setting, table or method of this package changed.

### Upgrading

Composer's `^0.1` doesn't install this release. If your `composer.json` names the ledger or the cost tracker too, change all of them together:

```bash
composer require ikidnapmyself/laravel-ai-billing:^0.2 \
    ikidnapmyself/laravel-double-entry-ledger:^0.4 \
    ikidnapmyself/laravel-ai-cost-tracker:^0.2
```

Leave out the packages your `composer.json` doesn't name.

**You can't go back after the first posting.** New postings use the ledger's hash version 2, which ledger 0.1 can't verify. Existing rows, hashes and balances don't change.

1. Back up the database, and run `php artisan ledger:verify` on the old version, so you know the books were right before.
2. On MySQL or MariaDB, read the checks in the [ledger's 0.2.0 notes](https://github.com/ikidnapmyself/laravel-double-entry-ledger/blob/main/CHANGELOG.md). MySQL must be 8.0.17 or later, and the migration rebuilds ledger tables while writes wait.
3. If you published the ledger's migrations, publish them again with `php artisan vendor:publish --tag=ledger-migrations`.
4. Stop the queue workers and put the app in maintenance mode.
5. Deploy, and run `php artisan migrate`. The new migration is the ledger's. This package and the cost tracker add none.
6. Run `php artisan ledger:verify`. It now reports things it used to miss. If you sign periods, or a ledger's name has a dot in it, the [ledger's 0.3.0 notes](https://github.com/ikidnapmyself/laravel-double-entry-ledger/blob/main/CHANGELOG.md) say what to set.
7. Start every server and worker on the new version. One that still posts with the old version more than a day after the first new posting makes verification fail for good.

Holds that are open during the upgrade stay open. A call that settles afterwards is charged as usual, and the sweeper releases the rest.

Check your own code for these:

- If it updates `ledger_accounts` itself, such as to merge users or rename a morph type, use the ledger's `AccountOwners::replace()`. A direct update now fails verification.
- If it updates or deletes ledger transactions, entries or audit rows through a query, that now throws `AppendOnlyViolation`.
- If it reads `LedgerOverview::activity()` or `totals()`, amounts are now keyed by ledger and then currency: `$activity['volume']['credit']['EUR']`.
- If it creates the ledger's `Verifier` or the tracker's `Reconciler` with `new`, pass the event dispatcher as the last argument.

Optionally, set `'decimals' => 9` on the house ledger in `config/ledger.php`. Its amounts are nanos, and the setting tells anything that displays them. It changes nothing stored.

### Changed

- Requires `laravel-double-entry-ledger` ^0.4, up from ^0.1.
- Requires `laravel-ai-cost-tracker` ^0.2, up from ^0.1.

### New from the ledger and the tracker

- Changing a wallet's owner, code, currency or negative balance rule in the database now fails verification, once the wallet has a new posting.
- `LedgerVerified` and `UsageReconciled` events after every verification and reconciliation, to alert on failures.

## 0.1.1 - 2027-01-01

Fixes for apps whose `app.timezone` isn't UTC. There's no migration: timestamps were stored in UTC already, and only read wrong.

- `Hold` and `CallPosting` read their timestamps as UTC. East of UTC, the sweeper could release a subject's hold that a call had just extended. West of UTC, it left expired holds open for hours.
- The audit for accepted calls without a charge checks the UTC day it's given. It was off by the app's UTC offset, so it missed calls and reported ones from another day.

## 0.1.0 - 2026-12-28

First release.

- `LedgerGate`, a `UsageGate` for the cost tracker: authorize holds the estimated price, settle charges the real price and gives back the rest in one posting, void releases the hold.
- Holds per call or per subject, with a sweeper for holds no call settled or voided.
- A price above the hold overdraws the wallet, so a served reply is always charged.
- Every charge and cost keyed on the call id, and linked to its ledger transaction in `ai_call_postings`.
- Provider costs posted to a house ledger in nanos of the provider's currency.
- `RatePricer` with rates per million tokens, a markup in basis points, a flat amount per call and a minimum, or your own `Pricer`.
- Refusals for an empty wallet with a message for users, an unpriced model or a call without an actor, and an inner gate for caps.
- Audits for accepted calls without a charge and charges for calls that weren't accepted.
