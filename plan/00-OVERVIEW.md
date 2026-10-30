# Network Media Offload — Technical Plan

## What this plan is

A focused, buildable technical plan for a WordPress Multisite plugin
that pushes media to DigitalOcean Spaces:

- One provider: DigitalOcean Spaces.
- Multisite, from day one — not deferred.
- Push both existing media and future uploads to a bucket.
- Per-site bucket, or one shared bucket with a folder per site —
  configurable.
- No destructive action ever happens without the user being told what
  it does first.
- Every button/setting explains itself in plain language.
- Every in-progress action is visible (progress bar, status), not a
  silent background process.

Things intentionally left out of this plan (not because they're bad
ideas, just because they're not what you asked for):

- Multiple storage providers / provider abstraction beyond what's
  needed to talk to an S3-compatible API.
- WP-CLI.
- REST API.
- A generalized "Operation" system for arbitrary bulk actions.
- Migration between buckets.
- Private/signed media delivery.

Reconciliation and restoration were originally on this list too. Real
usage surfaced concrete, recurring cases this plan had no answer for —
a bucket file deleted outside the plugin, a local file deleted outside
the plugin, an attachment with files missing on both sides, a
derivative lost without the original — so these moved from "left out"
to Phase 6 of `06-ROADMAP.md`. Migration between buckets stays out:
nothing about the reconciliation/restoration work needs it, and moving
already-offloaded files to a *different* bucket remains a distinct,
unbuilt, explicitly-confirmed action if it's ever wanted. See
`07-OPEN-QUESTIONS.md` #45.

Backup was never on this exclusion list, but it wasn't in the original
plan either: once retention removes a local copy, that file has exactly
one copy anywhere. Raised once offloaded media was live on production
and now built as Phase 7 of `06-ROADMAP.md`: a separate backup bucket,
and restore of one bucket to any past backup within the retention
period. See `07-OPEN-QUESTIONS.md` #53.

## Core promise

For every attachment pushed to the bucket:

1. It's uploaded.
2. It's verified as actually present and correct in the bucket.
3. Only a verified remote copy is ever treated as trusted.
4. The local file is never removed before that verification succeeds.
5. Failed pushes are retryable without corrupting anything.
6. Nothing is silently overwritten or silently deleted.

## Document map

- `01-ARCHITECTURE-AND-DATA.md` — code layout and database tables.
- `02-SAFETY.md` — the non-negotiable rules. Short, because they're
  rules, not a design discussion.
- `03-MULTISITE-AND-STORAGE.md` — how network vs. per-site settings
  work, and how the bucket-per-site / shared-bucket-with-folders
  choice works.
- `04-UPLOAD-AND-QUEUE-FLOW.md` — what happens on a new upload, and
  what happens when you click "push existing media."
- `05-ADMIN-UI.md` — the actual screens, what's on them, and the
  self-explanatory/progress-bar requirements.
- `06-ROADMAP.md` — build phases, each one shippable on its own.
- `07-OPEN-QUESTIONS.md` — running list of decisions that come up
  during implementation, resolved as they're answered.
- `08-WORKING-RULES.md` — how this plan, the plugin's `README.md`, and
  its `CHANGELOG.md` stay accurate throughout development.
- `09-CODING-STANDARDS.md` — technical identity (namespace, text
  domain, DB prefix) and code-level rules.
- `12-STAGING-AND-DISASTER-RECOVERY.md` — recovering files from the
  backup (Phase 7 completion), staging copies and older databases
  (Phase 8), and the disaster-recovery runbooks.
