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
- WP-CLI commands. (The repair scripts in `scripts/` run through
  `wp eval-file`; the plugin registers no commands.)
- REST API.
- A generalized "Operation" system for arbitrary bulk actions.
- Migration between buckets. Moving already-offloaded files to a
  different bucket would be a distinct, explicitly confirmed action if
  it's ever wanted. See `07-OPEN-QUESTIONS.md` #45.
- Private/signed media delivery.

Reconciliation and restoration were added later as Phase 6 of
`06-ROADMAP.md`, after real usage turned up files deleted outside the
plugin on one or both sides (`07-OPEN-QUESTIONS.md` #45). Backup to a
separate bucket, with restore to any past backup within the retention
period, is Phase 7, because once retention removes a local copy that
file otherwise has exactly one copy anywhere (`07-OPEN-QUESTIONS.md`
#53). Phase 8 makes sure only the owning install changes a bucket, so a
copied or older database can't (`12-STAGING-AND-DISASTER-RECOVERY.md`
Part B).

## Core promise

For every attachment pushed to the bucket:

1. It's uploaded.
2. It's verified as actually present and correct in the bucket.
3. Only a verified remote copy is ever treated as trusted.
4. The local file is never removed before that verification succeeds.
5. Failed pushes are retryable without corrupting anything.
6. Nothing is silently overwritten or silently deleted.

## Document map

- `01-ARCHITECTURE-AND-DATA.md`: code layout, database tables,
  options, run state and cron hooks.
- `02-SAFETY.md`: the non-negotiable rules (kept short: rules, not
  a design discussion).
- `03-MULTISITE-AND-STORAGE.md`: how network vs. per-site settings
  work, the bucket-per-site / shared-bucket-with-folders choice, object
  keys and delivery domains.
- `04-UPLOAD-AND-QUEUE-FLOW.md`: what happens on a new upload, on
  "push existing media", on edits and deletes, and in the Phase 6 audit
  and recovery and Phase 7 backup flows.
- `05-ADMIN-UI.md`: the actual screens, what's on them, and the
  self-explanatory/progress-bar requirements.
- `06-ROADMAP.md`: build phases, each one shippable on its own.
- `07-OPEN-QUESTIONS.md`: running list of decisions that come up
  during implementation, resolved as they're answered.
- `08-WORKING-RULES.md`: how this plan, the plugin's `README.md`, and
  its `CHANGELOG.md` stay accurate throughout development.
- `09-CODING-STANDARDS.md`: technical identity (namespace, text
  domain, prefixes) and code-level rules.
- `10-BUCKET-SYNC-COMPARISON.md`: reference only, how a sibling
  plugin (`media-r2-offload`) handles the same problems; not a plan.
- `11-AUDIT-2026-09-18.md`: a dated security and bug audit of the
  plugin at version 0.1.4, kept as a record.
- `12-STAGING-AND-DISASTER-RECOVERY.md`: recovering files from the
  backup (Phase 7 completion), staging copies and older databases
  (Phase 8), and the disaster-recovery runbooks.
