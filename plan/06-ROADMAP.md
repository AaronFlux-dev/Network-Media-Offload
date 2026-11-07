# Roadmap

Eight phases, all built. Each one produced something you could click on
and see working before moving to the next. Later phases sometimes
changed what an earlier one delivered; where that happened, the current
behavior is in `04-UPLOAD-AND-QUEUE-FLOW.md` and `05-ADMIN-UI.md`, and
the phase below says so in one line.

## Phase 1 — Foundation + connection

- Plugin scaffold, Composer autoload, activation/migrations for the
  four Phase 1 tables.
- DigitalOcean Spaces client wrapper (connect, put, head, delete).
- Network Settings screen: credentials form, bucket mode choice
  (shared vs. dedicated) with a real bucket name, delivery domain
  field(s) (defaulted to the DigitalOcean-provided domain, overridable),
  the "delete from bucket on attachment delete" checkbox (setting only;
  the hook came in Phase 2), and **Test Connection**.

Bucket configuration came this early because Test Connection and
Phase 2's single-file push both need a real bucket. Phase 5 is where
the full per-site bucket list was exercised across many sites.

Exit condition: a network admin can enter DO Spaces credentials,
choose a bucket mode, name a real bucket, hit Test Connection, and get
a real pass/fail against that actual bucket. No media handling yet.

## Phase 2 — One attachment, proven end to end

- `PushAttachmentService`: build the file list for one attachment from
  WordPress's own metadata, upload original + derivatives, verify
  each, mark the Media Object offloaded.
- Manual trigger only (a "Push to bucket" action on one attachment),
  no queue or cron yet.
- Local retention rule enforced (no deletion before verification).
- Serving files from the bucket once the local copy is gone: filters
  on `wp_get_attachment_url()` and the derivative/srcset URL functions,
  computed from the stored object key + delivery domain
  (`03-MULTISITE-AND-STORAGE.md` §5). Part of Phase 2 because shipping
  local-file deletion without it would break image display. See
  `plan/07-OPEN-QUESTIONS.md` #12.
- `delete_attachment` hook wired to the Phase 1 setting
  (`delete_remote_on_attachment_delete`, off by default).
- A Media Library **Bulk Actions** "Push to bucket" entry. Delivered
  as a synchronous loop with a known timeout risk on large selections;
  it now queues through the shared popup instead (`05-ADMIN-UI.md` §4,
  `plan/07-OPEN-QUESTIONS.md` #18 and #33).
- **Status display** (Not yet pushed / Offloaded / Failed: *reason*),
  read from `network_media_objects.status`, in the List view column,
  the Grid view attachment details popup and the single attachment edit
  screen (the last two via `attachment_fields_to_edit`, which also got
  the "Push to bucket" button). See `plan/07-OPEN-QUESTIONS.md` #19.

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
  limit. See `plan/07-OPEN-QUESTIONS.md` #21.
- The status display shows real `Queued` / `Pushing…` states as jobs
  move through the queue. No separate `verifying` state (#21).
- A queue-health admin notice for network admins when jobs have been
  waiting past a threshold. It doesn't make cron fire on a quiet
  network; it makes sure the condition is never invisible. See
  `plan/07-OPEN-QUESTIONS.md` #22.

Exit condition: uploading a file on any site results in it becoming
"Offloaded" on its own, survives a cron/worker restart, and a retried
job never duplicates or corrupts anything.

## Phase 4 — Existing media + per-site UI

- Per-site "Network Media Offload" screen: status summary, retention
  choice, on/off toggle.
- "Push existing media" button: review table, job creation,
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

Real usage after Phase 5 showed nothing detected or recovered from a
file disappearing from either side outside the plugin's control (a
bucket object deleted in the DigitalOcean dashboard, a local file
deleted by something else, or both). See `07-OPEN-QUESTIONS.md` #45.

- Attachment deletion's remote cleanup moved from a synchronous call
  in the `delete_attachment` hook to a queued `delete_remote_files`
  job with the usual attempt-limited retry. A failed cleanup shows in
  "Needs attention" with **Retry delete**. See
  `04-UPLOAD-AND-QUEUE-FLOW.md` §6 and `07-OPEN-QUESTIONS.md` #46.
- **Audit this site**: an on-demand, per-site check of offloaded
  attachments against local disk and the bucket (delivered for the
  main file only; Phase 7 completion widened it to every file). See
  `04-UPLOAD-AND-QUEUE-FLOW.md` §7 and `07-OPEN-QUESTIONS.md` #47.
- **Pull media back to server**: restores any file verified in the
  bucket but missing locally, never touching the bucket copy. See
  `07-OPEN-QUESTIONS.md` #47.
- **Regenerate missing derivatives**: for an attachment with a local
  original, restores (from a verified bucket copy) or regenerates (via
  WordPress's own image-sizing) any missing size. See
  `07-OPEN-QUESTIONS.md` #48.

All four reuse the existing queue and the shared
review-table-then-progress-popup (`BatchJobRunner`,
`assets/admin-bulk-action-popup.js`): no new UI pattern, no new
background mechanism, no new tables.

Exit condition: a site admin can run an audit and get an honest,
plain-language account of every offloaded attachment's actual state
on both sides, repair whatever's repairable with an explicit button
press, and the one case that's genuinely unrecoverable (missing
everywhere) is named as such rather than silently left showing
"Offloaded."

## Phase 7 — Backup and point-in-time recovery

Once retention removes a local file, the bucket holds the only copy,
and the site's own server backup doesn't cover the bucket. See
`07-OPEN-QUESTIONS.md` #53 for the design reasoning, including why this
is a plugin feature rather than rclone or bucket versioning. Current
behavior: `04-UPLOAD-AND-QUEUE-FLOW.md` §8 and `05-ADMIN-UI.md` §2.

Delivered:

- A network-wide **Backup** section: backup bucket name, retention in
  days (default 30), optional daily hour.
- `SpacesClient::copy()` (server-side `CopyObject`), plus
  `listFolders()` and `deletePrefix()` for retention pruning.
- With backup configured, a file leaving use (superseded revision, or
  a deleted attachment's files) is marked `obsolete` and left for the
  next sweep, which archives it and then deletes it. With backup off,
  nothing changed.
- Newly verified files are mirrored by the same sweep, tracked by a
  new `backed_up_at` column.
- One sweep, scheduled or **Back up now** (shown only with no
  schedule), on the `QueueDrainService` start/tick/stop shape rather
  than a job type. Retention pruning runs inside the sweep.
- Backup bucket layout: `<backup-bucket>/<source-bucket>/current/...`
  and `.../archive/<date>/<row id>/...`.
- Restore: a `network_media_backup_runs` table (one row per sweep)
  feeds an on-page picker of one bucket and any run in the retention
  window. The bucket restore must run before the site's database
  restore, since this plugin's records live in that database.

No WP-CLI command, consistent with the rest of the plugin: a button
plus a schedule.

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

Phase 7 as first built could only undo removals the plugin made
itself; a file lost from the live bucket outside the plugin, with no
local copy, stayed Missing even when the backup held it. Full design in
`12-STAGING-AND-DISASTER-RECOVERY.md` Part A.

- The audit checks every current-revision file by ETag, confirms the
  bucket is reachable before treating a 404 as missing, and re-checks
  attachments already marked missing.
- A file missing from the live bucket is copied back from `current/`
  or any `archive/` folder within retention (verified by ETag, only
  into an empty key), or else uploaded again from this server's copy.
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
where the build differed from the plan. The exit condition is covered
by `tests/Integration/ownership-e2e.php` and the browser test
(`tests/Browser/`).

Before this phase, a copy of the database (staging, a backup plugin
import, a LocalWP pull) carried the credentials and bucket settings and
could push, delete, back up and restore against the live buckets. Live
itself, after its database was replaced by an older one, acted on
records that no longer matched the bucket. Full design in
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
