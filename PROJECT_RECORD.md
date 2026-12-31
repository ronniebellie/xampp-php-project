# Project record

This file distinguishes completed, tested, pending-review, merged, and deployed
work. Independently verified results are listed separately from another agent's
reports.

Last updated: 2026-12-31. This revision is the P1 complimentary Premium branch.
It is not merged and not deployed.

## Independently verified in this revision

- Branched from PR #5 head `81b790d` (`cursor/m3c-privacy-fixes`).
- P1 complimentary Calculator Premium and Journey Premium grants implemented on
  `cursor/p1-complimentary-premium-70f6`.
- `php -l` on this branch: 279 files, 0 failures.
- New P1 tests: `dev/test-p1-complimentary-guard.php` (5 checks) and
  `dev/test-p1-complimentary-premium.php` (95 checks), both passed.
- Local HTTP exercise of admin lookup, grant, independent revoke, account
  complimentary labeling, Journey checkout skip, Roth vault gating, admin 403
  for non-admin, and CSRF rejection.
- Homepage files were not edited: `index.php`, `css/homepage-design.css`,
  `js/homepage-directory.js`.

## Pending review

- PR #4 `cursor/m3b-tax-test-ci-57be` — open, not merged.
- PR #5 `cursor/m3c-privacy-fixes` — open, not merged. GitHub reported no check
  runs on `81b790d` when inspected for this P1 work.
- P1 complimentary Premium PR — stacked on PR #5, not merged.

## Merged

- `main` is at `aeb1a51` (`Merge pull request #3`).

## Deployed

- This P1 work is not deployed. Production was not accessed.
- Complimentary grants must not be activated for a real account until the later
  privacy requirement is met. P1 alone does not prevent administrators from
  reading saved financial data. P3–P6 remain.

## Another agent's reports, not re-verified here

- ChatGPT/Gemini Sage & Sand homepage implementation reported on branch
  `codex/sage-sand-homepage`, commit `3f7fad8520593dab224b25cb79e7007cd537a70a`,
  base `aeb1a5134a82d573983418aa8c3a27a8a151785c`. That commit was not assumed
  to be on GitHub. Deployment success was not confirmed.
- Earlier PR #4 tax verification and CI reports remain pending review.

## Test notes from this environment

See the P1 pull request for suite totals. Failures that also occur on `main` in
this environment include Journey analytics homepage tracking assertions, the
stale Roth `$16,884.615` cash-flow assertion, Playwright vault tests without
Playwright installed, Safari vault tests off macOS, and phase1 HTTP tests that
do not copy `roth_vault_routes.php`.
