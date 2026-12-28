# Changelog

All notable changes to this package are listed here. It follows [Semantic Versioning](https://semver.org).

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
