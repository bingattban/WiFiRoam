# GAP-016 — Frontend build/test dependency audit

Date: 2026-12-27 (Asia/Aden). Scope: dev/build dependency exposure, not a claim that the deployed SPA contained these vulnerabilities.

## Verified remediation

Registry audit of the previous lockfile: 14 affected package entries (4 critical, 10 moderate, 0 high). The direct development dependencies were updated and pinned as follows:

| Dependency | Previous locked version | Candidate version |
| --- | --- | --- |
| vite | 5.4.21 | 6.4.6 |
| vitest | 2.1.9 | 4.1.12 |
| happy-dom | 15.11.7 | 21.0.4 |
| vue-tsc | 2.2.12 | 3.4.5 |

The Vite Vue plugin remains 5.2.4 and supports Vite 6. Node CI/runtime remains 22.24.0; @types/node 22.20.8 is explicitly pinned for Node fixture imports and matching runtime type definitions. Registry peer/engine metadata was checked; changes were resolved by npm without force, and no production dependency version changed. The actual Hotspot templates are still read and asserted in the existing UI test, using Node file access rather than relaxing Vite's filesystem security. The existing print assertion uses a browser-dialog stub because the updated simulated DOM no longer implements it; no functional assertions were removed.

Full audit of the candidate lockfile: 0 critical, 0 high, 5 moderate. Both existing production audits remain mandatory. Core and Release also fail on high/critical findings in the full dependency tree and retain JSON audit evidence for 14 days; no audit failures are ignored.

## Open moderate advisories

- GHSA-g3hv-75wg-m249 and GHSA-c859-jr93-m5j4: minimatch in glob/editorconfig, indirect via js-beautify and @vue/test-utils.
- GHSA-qxr8-q827-836c: glob, indirect via js-beautify and @vue/test-utils.

The five affected package entries are @vue/test-utils, js-beautify, editorconfig, glob and minimatch. Current js-beautify 2.0.3 depends on glob ^13.0.6 and editorconfig ^3.0.2; current @vue/test-utils 2.6.0 depends on js-beautify ^2.0.0. The patched newer transitive major versions exceed these declared ranges. Do not force overrides without verifying their API compatibility. Reassess compatible upstream updates in the next dependency maintenance batch. No high/critical exception is authorized.

These tools are development-only; keep build and test execution isolated from untrusted inputs. No production or field qualification is implied.

## References

- https://v6.vite.dev/guide/migration
- https://vitest.dev/guide/migration
- https://github.com/capricorn86/happy-dom/releases/tag/v21.0.4
- https://github.com/advisories/GHSA-p4f5-76q4-ffq7
- https://github.com/advisories/GHSA-82fw-gwwq-j7x9
- https://github.com/advisories/GHSA-qxg6-89mg-rqv8
- https://github.com/advisories/GHSA-85c8-ppgw-ccpr
- https://github.com/advisories/GHSA-37j7-fg3j-429f

Acceptance: existing frontend suite, type checking, lint/format and production build plus both repository CI gates on the candidate SHA. No additional frontend functional tests were added for this dependency update.

Local verification uses Node 24; the pinned Node 22 environment is verified by CI. The existing lint warnings and bundle-size warning remain tracked under GAP-017. The updated simulated DOM emitted localhost connection-refused diagnostics during existing unit tests; these are not evidence of a real browser integration pass (GAP-015 remains separate). No test failure is suppressed.
