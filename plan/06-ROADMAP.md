# Roadmap

Eight phases. Each one produces something you can actually click on and
see working before moving to the next.

## Phase 1 — Foundation + connection

- Plugin scaffold, Composer autoload, activation/migrations for the
  four tables.
- DigitalOcean Spaces client wrapper (connect, put, head, delete).
- Network Settings screen: credentials form, bucket mode choice
  (shared vs. dedicated) with at least one real bucket name entered,
  delivery domain field(s) (defaulted to the DigitalOcean-provided
  domain, overridable), the "delete from bucket on attachment delete"
  checkbox (setting only — the hook itself is wired in Phase 2), and
  **Test Connection**.

Bucket configuration has to exist this early because Test Connection
and Phase 2's single-file push both need a real bucket to point at —
it can't wait until Phase 5. Phase 5 is where the *full* per-site
bucket list gets exercised across many real sites, not where the
concept is introduced.

Exit condition: a network admin can enter DO Spaces credentials,
choose a bucket mode, name a real bucket, hit Test Connection, and get
a real pass/fail against that actual bucket. No media handling yet.

## Phase 2 — One attachment, proven end to end

- `PushAttachmentService`: build the file list for one attachment from
  WordPress's own metadata, upload original + derivatives, verify
  each, mark the Media Object offloaded.
- Manual trigger only (a "Push this file" action on one attachment) —
  no queue, no cron yet, just prove the core loop is correct and safe.
- Local retention rule enforced (no deletion before verification).
- Serving files from the bucket once the local copy is gone: filters
  on `wp_get_attachment_url()` and the derivative/srcset URL functions
  so an attachment whose local files were removed under "remove after
  verified" still displays correctly, computed from the stored object
  key + delivery domain at render time (`03-MULTISITE-AND-STORAGE.md`
  §5) — added to Phase 2 because shipping local-file deletion without
  this would break image display the moment retention removes a file.
  See `plan/07-OPEN-QUESTIONS.md` #12.
- `delete_attachment` hook wired to the network setting from Phase 1:
  respects `delete_remote_on_attachment_delete`, off by default.
- A **Bulk Actions** entry ("Push to bucket") in the Media Library
  list table, alongside the per-attachment row action — select several
  attachments and push them in one request. Still synchronous, still
  no queue: this loops the same `PushAttachmentService::push()` call
  over the selected IDs in a single page load, so a very large
  selection can time out. That's an accepted, explicitly-known limit
  of Phase 2, not a bug — Phase 3's queue and Phase 4's "push existing
  media" progress popup are the safe way to push a whole library at
  once. See `plan/07-OPEN-QUESTIONS.md` #18.
- **Status display** for the current offload state — plain-language
  (Not yet pushed / Offloaded / Failed: *reason*), read from the
  already-existing, already-populated `network_media_objects.status`
  row. Shown in three places: a column in the Media Library list view,
  and (via the same underlying WordPress mechanism —
  `attachment_fields_to_edit`) the Grid view attachment details popup
  and the single attachment edit screen. Those last two also get the
  "Push to bucket" button they were missing. This is a display concern
  over data Phase 2 already produces, not a processing concern — it
  doesn't need Phase 3's queue to exist first. See
  `plan/07-OPEN-QUESTIONS.md` #19.

Exit condition: one real attachment on one real site can be pushed,
verified, and (if retention says so) has its local copy safely
removed — and still displays correctly on the front end afterward —
with every safety rule from `02-SAFETY.md` holding.

## Phase 3 — Queue + automatic new uploads

- `network_media_jobs` table, network-wide cron dispatcher, atomic
  job locking, stale-lock reclaim, stale-job protection.
- New WordPress uploads automatically enqueue and process in the
  background.
- Retries are instant (no backoff delay) up to a configurable attempt
  limit — decided directly rather than a default, see
  `plan/07-OPEN-QUESTIONS.md` #21.
- The status display Phase 2 already built starts reflecting real
  `queued` / `pushing` states as jobs actually move through the
  queue, instead of only ever showing the instantaneous end result of
  a synchronous Phase 2 push. No separate `verifying` state — see
  `plan/07-OPEN-QUESTIONS.md` #21 for why.
- A queue-health admin notice for network admins when jobs have been
  waiting past a threshold without being picked up — WordPress's own
  cron only fires on a site visit, so this doesn't fix that on a truly
  quiet network, it just makes sure the condition is never silently
  invisible. See `plan/07-OPEN-QUESTIONS.md` #22.

Exit condition: uploading a file on any site results in it becoming
"Offloaded" on its own, survives a cron/worker restart, and a retried
job never duplicates or corrupts anything.

## Phase 4 — Existing media + per-site UI

- Per-site "Network Media Offload" screen: status summary, retention
  choice, on/off toggle.
- "Push existing media" button: confirmation dialog, job creation,
  AJAX-driven progress popup that survives the popup/tab being closed
  and resumes on reopen, Stop button that actually cancels remaining
  work, failed-file retry.

Exit condition: a site admin can see their site's status, choose
retention, and push their entire existing library with a visible,
resumable, stoppable progress popup and clear failure recovery.

## Phase 5 — Multisite hardening

- Full per-site bucket list UI exercised across multiple real sites
  and buckets (both shared and dedicated modes), including at least
  one delivery-domain override.
- Full self-explanatory pass on every screen/tooltip.
- Secret handling review (nothing in logs, masked after save).
- Failure-path testing, at minimum:
  - Provider connection failure / 5xx during upload.
  - Upload timeout.
  - Authentication failure (bad/revoked credentials mid-operation).
  - File missing from the bucket after an upload reported success.
  - Checksum mismatch on verification.
  - Worker/cron crash mid-upload, and mid-verification.
  - The same job run twice (duplicate execution).
  - An attachment changed while its job was still pending (stale
    revision).
  - Remote object collision (bucket path already claimed by something
    else).
  - Local file deletion failing after verification succeeded.

Exit condition: both bucket modes work correctly across multiple
sites, and the plugin survives every scenario in that failure-path
list without violating any rule in `02-SAFETY.md`.

## Phase 6 — Reconciliation and recovery

Real usage after Phase 5 surfaced a gap this plan originally ruled
out on purpose (`00-OVERVIEW.md`'s original scope list): nothing
detects or recovers from a file disappearing from either side
*outside* this plugin's own control — a bucket object deleted directly
through the DigitalOcean dashboard, a local file deleted by something
else on the server, or both at once. See `07-OPEN-QUESTIONS.md` #45
for why this moved from "deliberately out of scope" to its own phase
instead of staying excluded.

- Attachment deletion's remote cleanup (`04-UPLOAD-AND-QUEUE-FLOW.md`
  §6) moves from a synchronous bucket call inside the `delete_attachment`
  hook to a queued `delete_remote_files` job, giving it the same
  attempt-limited retry every other job type already has. A failed
  cleanup surfaces in the per-site "Needs attention" section with its
  own **Retry delete** action, instead of being recorded somewhere no
  screen ever reads again. See `07-OPEN-QUESTIONS.md` #46.
- **Audit this site**: an on-demand, per-site action checking every
  offloaded attachment's main file against local disk and the bucket,
  correcting `has_local_copy` where nothing's actually broken, and
  surfacing a manual action (push again, or remove the attachment) for
  the two cases that are. See `04-UPLOAD-AND-QUEUE-FLOW.md` §7 and
  `07-OPEN-QUESTIONS.md` #47.
- **Pull media back to server**: the reverse of "push existing media"
  — restores any file verified in the bucket but missing locally,
  never touching the bucket copy. See `07-OPEN-QUESTIONS.md` #47.
- **Regenerate missing derivatives**: for an attachment with a local
  original, restores (preferred, from a verified bucket copy) or
  regenerates (via WordPress's own image-sizing, as a fallback) any
  derivative size missing on disk. See `07-OPEN-QUESTIONS.md` #48.

All four reuse the existing queue (`network_media_jobs`,
`JobDispatcher`) and the existing review-table-then-progress-popup
component (`BatchJobRunner`, `assets/admin-bulk-action-popup.js`) — no
new UI pattern, no new background-processing mechanism, no new tables.

Exit condition: a site admin can run an audit and get an honest,
plain-language account of every offloaded attachment's actual state
on both sides, repair whatever's repairable with an explicit button
press, and the one case that's genuinely unrecoverable (missing
everywhere) is named as such rather than silently left showing
"Offloaded."

## Phase 7 — Backup and point-in-time recovery

Raised directly: once retention removes a local file, that file has
exactly one copy anywhere — the bucket. The live site's own server
backup covers local disk and the database, not the bucket, so there is
currently no way to restore a past state of offloaded media the way a
server backup already restores everything else. See
`07-OPEN-QUESTIONS.md` #53 for the full design reasoning, including why
this is a plugin feature rather than external infrastructure (rclone
and S3 versioning were both considered and rejected for that reason),
and why bucket versioning alone doesn't solve "restore to yesterday."

- A new network-wide **Backup** section (network settings only, same
  reasoning as credentials/bucket mode): a backup bucket name, a
  retention period in days (default 30), and an optional scheduled
  hour.
- `SpacesClient` gains `copy()` (a server-side `CopyObject` call;
  nothing routes through the WordPress server), plus `listFolders()`
  and `deletePrefix()` for retention pruning.
- A file leaving use (a superseded revision, or a deleted attachment's
  files with "also delete from the bucket" on) is no longer deleted
  from the bucket directly — but only once backup is actually
  configured. With backup off, nothing changes: the file is deleted
  exactly as it is today. With backup on, it's marked `obsolete` (a
  status already named in the schema, never previously set) instead,
  and left alone until the next sweep backs it up and deletes it as one
  step — "replace before delete" satisfied by the sweep being what
  performs the delete, not by rushing the backup ahead of a schedule.
  One trigger, not an immediate one plus a scheduled one.
- A newly-verified file is mirrored (not archived) by the same sweep,
  tracked by a new `backed_up_at` column so an unchanged file is never
  re-copied on a later sweep.
- The sweep itself — scheduled at the configured hour, or triggered by
  a **"Back up now"** button — queries `network_media_object_files`
  directly for what needs backing up, the same shape "Process queue
  now" already uses (`QueueDrainService`), not a new job type. The
  button only appears when no schedule is configured; a configured
  schedule is trusted on its own, unlike the queue's own always-visible
  button.
- Backup bucket layout: one shared bucket, namespaced per source bucket
  (`<backup-bucket>/<source-bucket>/current/...` and
  `.../archive/<date>/<row id>/...` for whatever `current/` held before being
  replaced or removed) — the dated-snapshot shape a restore applies
  against, built natively instead of via an external sync tool.
- Retention pruning of old dated archive folders is bucket-wide
  maintenance, not a per-attachment job — it runs directly from the
  same sweep, the same way `reclaimStaleLocks()` and
  `SiteDeletedSubscriber` already do maintenance outside the job queue
  where the work isn't about one media object.
- A real restore UI: a new `network_media_backup_runs` table (one row
  per sweep, scheduled or manual) feeds a review-table-style popup —
  pick one bucket, then any past run (not only the most recent), by
  date, name, note, and file counts. Restoring to an older run costs
  the same two queries as restoring to a recent one, since each file's
  own revision history already records exactly when it was live —
  nothing needs replaying day by day. The bucket restore must run
  before the site's database restore, since this plugin's records live
  in that database.

No WP-CLI command — confirmed this plugin has none anywhere, and
deliberately so (`NetworkSettingsController`'s own "Process queue now"
button exists for exactly this reason). A manual button plus a
configurable schedule, not a command line, consistent with everything
else here.

Exit condition: a network admin can configure a backup bucket, a
retention period, and an optional schedule; see newly-pushed media get
mirrored and superseded files get archived-then-removed on that
schedule or on demand; confirm a superseded file is never deleted from
the live bucket before its backup copy exists; and pick any one
bucket's past run and restore it from a real admin screen, not a
runbook alone — understanding that this restores the bucket only, paired
by the admin with their own separate site/database restore for the same
point in time, run after it.

### Phase 7 completion: recovery from backup (built)

The built Phase 7 can only undo removals the plugin made itself. A file
lost from the live bucket outside the plugin, with no local copy, is
still marked Missing even though the backup holds it. Full design in
`12-STAGING-AND-DISASTER-RECOVERY.md` Part A. Ships as its own commit,
before Phase 8.

- The audit checks every current-revision file (not only the main file)
  by size and ETag. It confirms the bucket is reachable before treating
  a 404 as missing, and re-checks attachments already marked missing.
- A file missing from the live bucket with no local copy is copied back
  from `current/` or, failing that, from any `archive/` folder within
  retention, verified by ETag, and only into an empty key.
- A different file at a key is never overwritten automatically. It is
  reported, with a confirmed per-attachment **Restore from backup**.
- **Audit all sites using this bucket** on the network screen, which is
  also the "recover a whole bucket" action.
- Hardening: mirror checks its source first; archive resolves a source
  that is already gone instead of failing forever; bring-back and the
  backup-off delete check the object before acting; an emptied backup
  bucket is detected.
- With backup configured, local copies are removed only after the file
  is also mirrored (decision D1).

Exit condition: deleting any offloaded file (or a whole bucket's
contents) outside the plugin, on a site with local copies removed, is
fully repaired by one audit, and no audit, sweep or restore ever
overwrites or deletes an object whose content doesn't match the row it
acts for.

## Phase 8 — Install ownership: staging copies and older databases (built)

Built 2026-10-30; see `12-STAGING-AND-DISASTER-RECOVERY.md` B10 for
where the build differed from this plan. The exit condition below is
covered by `tests/Integration/ownership-e2e.php` and the browser test
(`tests/Browser/`).

A copy of the database (staging from any host or tool, a backup plugin
import, a LocalWP pull) carries the
credentials and bucket settings, so today it can push, delete, back up
and restore against the live buckets. Live itself, after its database is
replaced by an older one (a staging push, a server backup restore), acts
on records that no longer match the bucket. Full design in
`12-STAGING-AND-DISASTER-RECOVERY.md` Part B. See
`07-OPEN-QUESTIONS.md` #55.

- An install fingerprint from `wp-config.php` values (never the
  database), and an owner recorded both in the database and in a private
  marker object in each bucket.
- A per-bucket sequence number, so a database older than the bucket is
  detected.
- Five states (owner current, owner behind, copy, unclaimed, conflict),
  each with a fixed list of allowed actions, enforced before work starts
  and again inside `SpacesClient`'s write methods.
- Claim, take over, and "mark this database as current" after a
  reconciliation audit.

Exit condition: a copy of the database makes no bucket writes from any
entry point. Live with an older database keeps serving and pushing but
pauses deletes, backups and restores until an audit reconciles it. Every
walkthrough in `12-STAGING-AND-DISASTER-RECOVERY.md` §4 B7 passes against
the test buckets.

## What's still deliberately not in this roadmap

Migration between buckets, private/signed media, WP-CLI, REST API. If
any of these become necessary later, they're additive — nothing in
this plan needs to be redesigned to add them.
