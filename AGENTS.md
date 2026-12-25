# laravel-ai-billing

Composer package `ikidnapmyself/laravel-ai-billing`, MIT. Charges end users for AI calls by joining `laravel-ai-cost-tracker` to `laravel-double-entry-ledger`.

## What this package is

- One of three sibling packages, each in its own repo under `ikidnapmyself`:
  - `laravel-double-entry-ledger`: the ledger. It has no AI dependency.
  - `laravel-ai-cost-tracker`: records, prices, caps and reconciles AI calls. It has no ledger dependency.
  - `laravel-ai-billing`: this one, the bridge. It requires both by version.
- The siblings are cloned next to each other under `~/Projects/`. During development, require them with Composer `path` repositories (`../laravel-ai-cost-tracker`, `../laravel-double-entry-ledger`), never with copied code. Releases require tagged versions.
- Logic that belongs in either sibling goes there, through a PR in that repo. This package holds only what needs both.

## Decisions already made

- **`LedgerGate`** implements the cost tracker's `UsageGate` contract:
  - `authorize` places a hold on the user's credits for the call's estimated price.
  - `settle` posts the real price, user credits to AI revenue in the user's currency, and releases the rest of the hold.
  - `void` releases the hold, so a failed call costs the user nothing.
- The house side posts AI cost to a provider payable in the provider's currency. User and house sides are separate ledgers, so no FX happens inside one posting.
- A hold sweeper releases holds whose call never settled or voided.
- `ai_call_postings` links each model call to its ledger transaction, with the call id as the idempotency key.
- Markup and the user's price per call are config the adopter sets. No app concepts are hardcoded.
- Holds are ordinary postings, wallet to a per-user `ai.held` account and back, since the ledger has no hold primitive. A hold row in `ai_billing_holds` tracks whether it's open, and is locked before the ledger head so the sweeper and a late settle can't both close it.
- A hold covers one call, or with `holds.per` = `subject` every call for one subject until one succeeds.
- A settle above the hold overdraws the wallet, so a served reply is never lost. A positive wallet holds what it has unless `holds.require_full` is set.
- Charges and costs are keyed on the call id, which is the authorization id. Holds are keyed on their own id, carried as the authorization's reference.
- There's no default currency. `ai-billing.currency` must be set.
- House costs are posted in nanos of the provider's currency, the tracker's unit, to a ledger kept for them. Posting refuses the user ledger, and a house ledger with any other account in it, so nanos and minor units never share a ledger.
- `RatePricer` prices by provider and model. Apps that price by kind of work bring their own `Pricer`.
- Billing tables live on the ledger's connection, so a hold and its posting commit together.

## Wording

- Packagist keywords: `ai, billing, credits, usage-based-billing, metering, llm, ledger, laravel`.
- The README's first heading repeats the search phrase, for example: "Laravel AI billing: charge users credits for AI usage".
- The same wording rules as the ledger apply: "tamper-evident", no compliance claims.

## Stack and checks

- PHP ^8.4, Laravel 13 (`illuminate/*`). Tests use Pest and Orchestra Testbench.
- CI runs the tests on SQLite, MySQL and PostgreSQL, once against the siblings' tagged versions and once against their `main` branches.
- Release order: cost tracker, then ledger, then this package.

## Git

- Work on `feat/…` or `fix/…` branches and open PRs with `gh pr create`. Never push to `main`, and never merge without the owner's go-ahead.
