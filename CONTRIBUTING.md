# Workflow for this repo (agent-operated)

## Pull requests
- One PR per feature, one PR per bug fix. Never bundle multiple
  features/fixes into a single PR or a single commit to `main`.
- Branch naming: `feat/<short-description>` for features, `fix/<short-description>`
  for bug fixes.
- Every PR description includes a test plan — what was actually run/verified,
  not just "should work".
- `main` is always deployable; nothing lands there except via a merged PR.
- **The agent never merges a PR.** It opens the PR, verifies/tests its own
  work, and reports — @MarcSteinebrunner-sys reviews and merges himself.

## Issues
- Checked after every work session on this repo, and at minimum once a day
  via a scheduled check even when nothing else is happening.
- Label `bug` vs. `feature` on triage.
- **Bug fixes**: built and PR'd as soon as they're found/confirmed — no
  approval gate.
- **Feature requests**: wait for an explicit `ok` comment from
  @MarcSteinebrunner-sys on the issue before any code is written. Labeled
  `needs-approval` until that comment appears, then `approved`.

## Versioning
- Semantic Versioning (https://semver.org): `MAJOR.MINOR.PATCH`.
  - MAJOR: breaking change (existing installs' behavior changes in an
    incompatible way).
  - MINOR: new backward-compatible feature.
  - PATCH: backward-compatible bug fix.
- Bump `Version:` in `stripe-woo-sync.php` and `Stable tag:` in `readme.txt`
  together, and add a changelog entry, in the same PR as the change.
