# Pre-0.1.0 security and money-correctness audit

This is a report, not a fix. No production code or public API was changed. Severity reflects the potential impact under the stated preconditions; the security finding requires an application to expose or trust attacker-controlled authorization objects.

## High

### H1. Pricing can overflow even when the final price fits

- **Location:** `src/Pricing/RatePricer.php:47-56`.
- **Scenario:** One million input tokens at a rate of 1,000,000,000 minor units per million, with zero markup, should cost 1,000,000,000. The intermediate multiplication by 10,000 becomes a float; `intdiv()` throws instead. The same issue affects sums, markup and the final addition. A successful provider call can therefore fail settlement.
- **Proposed fix:** Use checked integer arithmetic or exact arbitrary-precision arithmetic for all intermediate operations, including the final addition; preserve the documented single upward rounding and explicitly reject an unrepresentable result.
- **Regression:** `tests/Unit/RatePricerTest.php:26`. Direct invocation of the actual pricing method with minimal type stubs reproduced the `TypeError` on PHP 8.3; the Pest test has not been run.

### H2. Zero-price settlements have no durable idempotency marker

- **Location:** `src/Holds/Holds.php:91-119`.
- **Scenario:** With a zero estimate and zero price, the hold closes but the `held !== 0 || price !== 0` branch creates neither a posting nor a call link. If pricing changes before that call is replayed, the missing charge link lets the retry charge the new price, despite the original successful settlement.
- **Proposed fix:** Persist an atomic, unique settlement marker for every call, including zero-value settlements, and use the original settled result on replay. Keep the marker and hold transition on the ledger connection.
- **Regression:** `tests/Feature/LedgerGateTest.php:219` (added, not run).

## Medium

### M1. A substituted authorization reference can charge or release another payer's hold

- **Location:** `src/LedgerGate.php:56-80`, `src/Holds/Holds.php:91-115` and `src/Holds/Holds.php:298-314`.
- **Scenario:** If an application accepts a caller-supplied or deserialized authorization, the caller can replace its reference with another payer's hold ID. Settlement uses the referenced hold's accounts without comparing its payer or subject to the authorization, and keys the charge on the supplied call ID without checking it against the authorization ID. Void likewise releases the referenced per-call hold. This is not a claim that the package itself exposes an unauthenticated endpoint.
- **Proposed fix:** Treat authorizations as trusted server-side state; additionally verify the call ID, payer, subject and hold association before settlement or release, and reject mismatches. Document the trust boundary and use an authenticated or server-stored binding if references cross it.
- **Regression:** `tests/Feature/LedgerGateTest.php:236` (added, not run).

### M2. A sweeper can release a freshly extended subject hold

- **Location:** `src/Holds/Holds.php:127-147`, `src/Holds/Holds.php:163-168`, `src/Holds/Holds.php:231-241`.
- **Scenario:** The sweeper selects an expired hold. Before it locks the row, another authorization reuses the subject hold and extends its expiration. The sweeper subsequently locks and releases it without rechecking the expiration. The new in-flight call loses its reservation, so another call can spend those credits; the late settlement may overdraw the wallet.
- **Proposed fix:** Recheck expiration against the sweep cutoff while holding the row lock, before posting the release; preserve explicit `release()` and `releaseFor()` semantics.
- **Regression:** `tests/Feature/HoldSweeperTest.php:71` uses a query listener to interleave extension after selection (added, not run).

### M3. Inner-gate authorization references are discarded

- **Location:** `src/LedgerGate.php:51-53`, `src/LedgerGate.php:56-60`, `src/LedgerGate.php:66-75`.
- **Scenario:** A custom inner gate reserves quota and returns its reservation ID as the authorization reference. Billing replaces that reference with its hold ID, then passes `null` to the inner gate on settle or void. The inner gate cannot find its reservation to settle or release it. The README documents that the reference is not kept, but the configurable `UsageGate` integration permits gates that need it.
- **Proposed fix:** Persist the inner reference alongside the billing hold or authorization and restore it for both callbacks, including retries. Consider durable recovery and compensation if hold placement fails after inner authorization.
- **Regression:** `tests/Feature/LedgerGateTest.php:150` (added, not run).

### M4. A stateful inner reservation can survive a refused authorization

- **Location:** `src/LedgerGate.php:47-53`, `src/Holds/Holds.php:250-255`.
- **Scenario:** With `require_full`, a wallet can pass the initial positive-balance check but fail the locked estimate check. If the inner gate reserved quota during its authorization, billing throws without completing or compensating that reservation. Concurrent depletion or a database error can produce the same gap.
- **Proposed fix:** Coordinate the two authorization steps and compensate any successful reservation if the subsequent step fails, preserving the inner reference and handling compensation failures durably.
- **Regression:** `tests/Feature/LedgerGateTest.php:176` (added, not run). The default cap-only gate is stateless; the impact requires a stateful inner gate.

### M5. A zero-value subject hold bypasses the empty-wallet check

- **Location:** `src/LedgerGate.php:47-48`, `src/Holds/Holds.php:231-241` and `:250-263`.
- **Scenario:** A call with a zero estimate opens a subject hold for zero. Another call exhausts the wallet. A later call for the first subject bypasses the balance check solely because that zero-value hold is open, and may settle for a positive price by overdrawing the wallet without any credit reserved for it.
- **Proposed fix:** Define and enforce the reuse policy for zero-value holds; if an empty wallet must be refused without a positive reservation, recheck the balance under the appropriate locks before authorizing that reuse.
- **Regression:** `tests/Feature/LedgerGateTest.php:318` (added, not run).

## Low

### L1. The audit reports legitimate free calls as uncharged

- **Location:** `src/Holds/Holds.php:107-119`, `src/Audits/Audits.php:64-84`.
- **Scenario:** A call with zero estimate and price settles successfully without a charge link. The daily audit reports it as an accepted call with no charge, so a healthy free-tier call produces a false failure.
- **Proposed fix:** Record zero-value settlements distinctly from missing settlements and teach the audit to recognize them, without masking genuinely failed settlements.
- **Regression:** `tests/Feature/AuditTest.php:24` (added, not run).

## Scope, controls and limitations

- Reviewed package source, migrations, configuration, commands, documentation, and existing tests for query construction, model assignment, serialized inputs, secrets, ownership, currency, rounding, integer bounds, idempotency, and hold lifecycle. Queries use Laravel builders; configurable class and table names are deployment configuration, not demonstrated user input. The models are unguarded, so applications must not mass-assign untrusted request data into them. No package HTTP route or unauthenticated command entry point was found; applications must protect Artisan and their own integration.
- Posting line construction is algebraically balanced per currency for holds, releases, charges, and house costs (`src/Holds/Holds.php:190-200`, `:250-257`, `:298-317`); actual ledger validation and concurrency depend on the sibling ledger. User and house currencies use separate ledgers. The pricer documents rounding token charges upward once (`src/Pricing/RatePricer.php:12-14`, `:47-56`). Existing tests exercise insufficient funds, overdraws, normal retries, separate connections, subject holds, and sweep/settle races.
- Charge, cost, and inner callbacks are separate steps (`src/LedgerGate.php:56-60`); failures between them need reliable retries and idempotent downstream callbacks. Their crash-recovery guarantees and the tracker/ledger internals could not be verified without the sibling packages. House-ledger isolation also relies on other writers respecting its exclusive nanos use.
- **Execution:** Composer installation failed because `../laravel-ai-cost-tracker` and `../laravel-double-entry-ledger` are absent. The available PHP is 8.3, below the package's 8.4 minimum. SQLite, MySQL and PostgreSQL test invocations all stopped because Pest is absent; the MySQL and PostgreSQL servers are also not running. PHP syntax checks passed for the added tests. No database or concurrency test is claimed to have passed or failed here.
- The current PR CI run was `action_required` with no jobs or failed logs at review time. Run the added intentionally failing regressions and the complete matrix on PHP 8.4+ with both siblings available before release.
