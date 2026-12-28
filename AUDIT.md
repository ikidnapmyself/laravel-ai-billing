# Pre-0.1.0 security and money-correctness audit

Eight findings, each with a regression test. All eight are fixed. Severity is the impact under the stated preconditions.

## Medium

### H2. Zero-price settlements had no idempotency marker

- **Was:** `src/Holds/Holds.php` `settle()` wrote no charge link when the hold and the price were both 0. A replay after a price change charged the new price.
- **Fix:** A free settlement writes a charge link of 0 with no ledger transaction. `ai_call_postings.transaction_id` is nullable for it.
- **Test:** `tests/Feature/LedgerGateTest.php`, "does not charge a replay after a zero-price settlement".

### M2. The sweeper could release a hold that was just extended

- **Was:** `sweep()` picked expired holds, then released them under lock without rechecking expiry. A call for the same subject could extend the hold in between and lose its reservation.
- **Fix:** The sweep rechecks `expires_at` against its cutoff under the hold's lock.
- **Test:** `tests/Feature/HoldSweeperTest.php`, "does not sweep a subject hold extended after the expired holds were selected".

### M3. The inner gate's reference was dropped

- **Was:** `LedgerGate` replaced the inner gate's reference with the hold id and passed `null` back on settle and void.
- **Fix:** The authorization's reference is the hold id. The inner gate's reference is stored by call id in `ai_billing_inner_references` and handed back on settle and void, so retries keep it.
- **Test:** `tests/Feature/LedgerGateTest.php`, "preserves the inner gate reference until settlement".

### M4. An inner reservation could outlive a refused authorization

- **Was:** The inner gate authorized before the hold was placed, so a failed hold left the inner reservation open.
- **Fix:** The hold is placed first. If the inner gate then refuses, a hold placed for this call is released.
- **Test:** `tests/Feature/LedgerGateTest.php`, "does not leave an inner reservation when hold placement fails".

### M5. A zero-value subject hold skipped the empty-wallet check

- **Was:** An open subject hold of 0 let later calls for that subject through with an empty wallet.
- **Fix:** Reusing a hold of 0 checks the wallet under the hold's lock, whatever the estimate.
- **Test:** `tests/Feature/LedgerGateTest.php`, "refuses to reuse a zero-value subject hold when the wallet is empty".

## Low

### H1. Pricing could overflow when the final price fits

- **Was:** `RatePricer` multiplied the token cost by the markup before dividing, so a large but representable price threw a `TypeError`. It took about 9×10¹⁴ minor units of raw cost.
- **Fix:** Checked integer arithmetic, with the division split so only an unrepresentable price fails, as an `OverflowException`.
- **Test:** `tests/Unit/RatePricerTest.php`, "prices a representable result without overflowing intermediate arithmetic".

### M1. A swapped reference could settle against another payer's hold

- **Was:** Settle and void used whatever hold the reference named. Authorizations are server-side state, so this needed an app that lets callers supply them.
- **Fix:** Settle and void refuse a call whose id isn't the authorization's, or a hold placed for another payer or subject.
- **Test:** `tests/Feature/LedgerGateTest.php`, "refuses to settle an authorization against another payer hold".

### L1. The audit reported free calls as uncharged

- **Was:** A free call had no charge link, so `ai-billing:audit` flagged it.
- **Fix:** The H2 link covers it.
- **Test:** `tests/Feature/AuditTest.php`, "does not report a successfully settled zero-price call as uncharged".

## Scope

- Reviewed source, migrations, config, commands, docs and tests for injection, mass assignment, deserialization, secrets, ownership, currency, rounding, integer bounds, idempotency and the hold lifecycle. Queries use the query builder. The package has no HTTP routes. Models are unguarded, so apps mustn't mass-assign request data into them.
- Every posting balances per currency, and user and house amounts live in separate ledgers.
- Before the fixes, the eight tests failed and all others passed on SQLite, MySQL and PostgreSQL in CI. After them, the full suite and Larastan pass on SQLite, and CI runs MySQL and PostgreSQL.
