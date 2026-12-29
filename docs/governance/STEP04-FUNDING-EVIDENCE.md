# Closure step 04 — funding evidence and wallet integrity

Baseline: `04b7e84b8b89bb04af4ead35402462b324155e51`, previous PR #75 merged.
Scope: R-010, R-011, R-012 (GAP-013 / GAP-006; canonical 03.07, 11.08, 16.04–16.09, 18.02, 21.04).

- R-010 IMPLEMENTED: required explicit accepted receipt confirmation at the API boundary; service defaults to false; staff UI requires manual acknowledgement. Existing permission/evidence gates remain mandatory.
- R-011 IMPLEMENTED: versioned canonical approval fingerprint covers request, normalized amount, currency, verified reference, funding identity, ordered evidence checksums/IDs, actor, review notes, acknowledgement. The nullable unique hash is written with the original financial transaction. Legacy approved rows retain NULL, original credit and audit; approval retries without provable original payload fail closed (409), not a fabricated backfill. Exact retries recover the original transaction, registry and journal. Existing request/registry uniqueness remains.
- R-012 IMPLEMENTED, verification pending: direct funding and new recharge approval serialize on the same customer row as account lifecycle transitions. Existing purchase and gift locks retained. Added focused MariaDB lock-barrier tests for closure/funding commit ordering, suspension/approval, parallel recharge replay and recipient closure/gifting; existing purchase and funding rollback tests remain.
- Local frontend check: CustomerPortalAndAccounting.spec.ts (8 passed), Prettier (unchanged), vue-tsc (passed), ESLint (0 errors, 13 warnings in existing Vue template formatting), using existing local dependencies/reference checkout with changed files overlaid. This is not exact candidate CI evidence.
- Full backend runtime and mandatory Linux Core / Linux Release, including MariaDB 10.11.19 and release artifact verification: pending GitHub Actions. No production acceptance or merge claimed.

Next closure step 05 is blocked until applicable gates pass. See this PR and exact head workflow runs for evidence.
