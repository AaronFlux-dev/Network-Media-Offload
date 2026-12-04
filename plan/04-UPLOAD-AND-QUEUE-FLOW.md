# Upload and Queue Flow

## 1. Background processing without WP-CLI

No CLI. Two things drive the queue:

**Network-wide cron dispatcher.** Registered once, checked from
whichever site's `wp-cron.php` happens to fire (WordPress triggers
this on visits). The dispatcher doesn't care which site triggered it —
it pulls the next batch of pending jobs across the *entire* network
and, for each job, switches into that job's site context to run it.
This solves the real multisite problem where a low-traffic site might
almost never get its own cron triggered: as long as *any* site on the
network gets visited, the whole network's queue moves forward. When
jobs wait too long anyway, the queue health notice
(`05-ADMIN-UI.md` §6) tells the admin to set up a real server cron.

**Server cron on a live install.** The plugin itself never needs
WP-CLI, but the host's server cron can use it. Any host works the same
way: set `DISABLE_WP_CRON` so visits stop triggering cron, then have
the server run each site's due events on a schedule (for example
`wp cron event run --due-now --url=<site>` for every URL from
`wp site list`). Every 5 minutes matches `CRON_SCHEDULE`. Prefer the
host's own built-in tool over a hand-written job when there is one.

On gonsd.com (Cloudways app `rqtdtedqkj`), as of 2026-11-06, this is
Cloudways' **Cron Optimizer** (Application Settings > WordPress):

- It runs every 5 minutes and works through every subsite in turn.
- It added `define( 'DISABLE_WP_CRON', true );` to `wp-config.php`.
- Its log is `/home/master/applications/rqtdtedqkj/logs/wp-cron.log`.
- It adds nothing to the app's Cron Job Management list, which holds
  only the PATH and `WP_CLI_PHP` lines Cloudways puts there.
- An earlier hand-written job (`private_html/wp-cron.sh`) was removed
  when the optimizer was turned on, so events don't run twice. Don't
  add one back.

To check it: read that log, or run
`wp cron event list --url=<site> --fields=hook,next_run_gmt` per site
and look for anything due more than one cycle ago. With `WP_DEBUG` on,
the log also fills with an unrelated MCP Adapter deprecation notice on
every run.

**AJAX batch loop**, used by the progress popup (for example "push
existing media", §3). It doesn't wait for cron ticks: each tick
processes a batch immediately while the admin watches. This is the
faster, interactive path.

The two aren't separate systems. Both work off the same
`network_media_jobs` queue: each tick of a queue-backed popup
(`BatchJobRunner`, `QueueDrainService`, `NetworkAuditService`) runs the
same `JobDispatcher::dispatch()` the cron hook runs. If no popup is
open, the cron dispatcher keeps working through whatever's still
`pending`. (The backup and restore popups tick their own sweep instead,
§8.) If a tick request gets no answer (a dropped connection or a proxy
error page), the popup retries it up to 5 times with a growing delay
before showing an error; every tick is safe to repeat. A popup run's
progress is kept in `RunState` (a network option with its own expiry,
not a transient), so an object-cache flush doesn't lose it.

## 2. New upload (automatic path)

```text
File uploaded through WordPress on Site X ('add_attachment' fires)
        ↓
Plugin creates a Media Object row (status local_only)
        ↓
Job only if: automatic offloading is on for this site, credentials are
set, the site is connected (shared bucket set, or in dedicated mode a
bucket assigned to this site), and the file is already on disk.
Otherwise it stays "Not yet pushed".
        ↓
Plugin creates one 'push_attachment' job (pending), object → "Queued"
        ↓
(next cron tick, could be seconds to a few minutes later)
        ↓
Job claimed → Object File rows written (one per file) → files uploaded
to the bucket → each file verified
        ↓
All verified → Media Object marked "Offloaded"
        ↓
Retention policy checked for this site
        ↓
"Keep local files": local files stay
"Remove after verified", no backup bucket: local files deleted now
"Remove after verified", backup bucket set: local files stay until
the backup sweep has mirrored every file, then the sweep queues a
'remove_local_copy' job (§8)
```

Before any of this, while WordPress names the file, names this plugin
still holds in that folder count as taken, so a re-upload of a file
whose local copy retention removed gets `-1` instead of the bucket
file's key (`UploadFilenameGuard`, #57).

The on-disk check matters because `add_attachment` can fire before the
file lands (importers, remote-URL imports), and a job with no local
file fails permanently. Metadata written later in the same upload
request is not treated as an edit (§5).

This is intentionally not synchronous — the person uploading the file
doesn't wait for the bucket push. They see the file "Queued" in the
Media Library and it updates to "Offloaded" once the background job
finishes.

## 3. Existing media ("push existing media" button)

This is a per-site action, run from that site's own Network Media
Offload screen — not a network-wide bulk action triggered by the super
admin. Each site admin pushes their own site's media.

The key requirement: **this keeps running even if the admin closes the
progress popup, closes the browser tab, or navigates away.** It only
ever stops when the admin explicitly presses **Stop** inside the
popup. Closing the popup just stops *watching* — it doesn't pause or
cancel the work.

```text
Screen shows "N file(s) (X MB) have not been pushed yet" (cached for a
few minutes; a Recalculate link refreshes it)
        ↓
Site admin clicks "Push existing media to bucket"
        ↓
Popup opens a review table: every un-offloaded attachment, pre-checked,
with file type and size. Its intro says the push keeps running in the
background if the window is closed, and that Stop is what cancels it.
        ↓
Admin unchecks anything to skip, clicks Start
        ↓
Plugin creates a 'push_attachment' job for each checked attachment
that is still un-offloaded
        ↓
Popup drives an AJAX loop: process a small batch → update
progress bar → repeat
```

**While the popup is open:** the AJAX loop processes batches
immediately, one after another — this is the fast, responsive path,
not paced by cron ticks.

**If the popup or tab is closed without pressing Stop:** the AJAX loop
stops running (nothing is driving it), but the jobs it already created
are still sitting in `network_media_jobs` as `pending`. The network-
wide cron dispatcher from §1 keeps working through them in the
background — slower than the AJAX loop, but it doesn't stop.

**If the site admin reopens the Network Media Offload screen:** if
there's still an in-progress batch for this site (pending or
processing `push_attachment` jobs from that push), the popup detects
it, shows the current progress immediately (computed from job/status
counts, so it's accurate even though nothing was watching in between),
and resumes the fast AJAX-driven loop. It does not start a second,
overlapping batch.

**Pressing Stop** is the only thing that actually halts remaining
work: any jobs from this batch still `pending` are cancelled and
removed from the queue, and those attachments go back to "Not yet
pushed". Only this batch's own jobs are cancelled, by the job ids it
saved when it started; other work on the same files (an edit's push, a
bucket delete, another batch) is left alone (#56, M6). A file that's mid-upload when Stop is pressed
finishes that one file first (its result is recorded normally,
success or failure) rather than being aborted partway through — this
keeps the "retries never corrupt state" rule intact. Nothing already
offloaded is touched by stopping.

## 4. Failure handling

A file that fails to upload or fails verification:

- Is marked `failed` with a plain-language reason (not a raw
  exception string).
- Does **not** trigger local deletion under any retention policy.
- Shows up in the per-site "Needs attention" list with a **Retry**
  link, plus **Retry all** (`05-ADMIN-UI.md` §3).
- Retrying re-runs the same `PushAttachmentService::push()` — because
  it's idempotent (safety rule #6), retrying a job that partially
  succeeded doesn't re-upload files that already verified, and doesn't
  create duplicate records.

## 5. Changed/replaced attachments

If a tracked attachment's metadata is rewritten after its upload
request (`wp_update_attachment_metadata`, for example an image edit or
derivatives regenerated by a thumbnail plugin) and its files are on
disk (`AttachmentEditedSubscriber`):

```text
Revision number increments
        ↓
Automatic offloading on and site connected?
  YES → new 'push_attachment' job for the new revision, object → "Queued"
  NO  → object reset to "Not yet pushed"
        ↓
Job runs: Object File rows for the new revision, upload + verify
        ↓
Only after the new files verify: the old revision's verified bucket
files are removed from the live bucket (or, with a backup bucket set,
marked 'obsolete' for the next backup sweep, §8). A key the new
revision also uses is never removed.
```

A job created for an old revision that's since changed is skipped, not
run — this is the stale-job protection from `02-SAFETY.md`.

## 6. Attachment deletion

Controlled by the network-wide `delete_remote_on_attachment_delete`
setting (`01-ARCHITECTURE-AND-DATA.md`, `05-ADMIN-UI.md` §2). Default
is off.

**Setting off (default):** deleting a WordPress attachment removes it
from the Media Library as normal. Its bucket files are left in place,
untouched. The `network_media_objects` / `network_media_object_files`
rows for it are kept, marked `deleted_locally`, so the plugin still
knows those bucket files exist and belong to something. There is no
tool to find and remove such orphaned files later, so with this off
they accumulate in the bucket.

Either way, any of the attachment's still-`pending` jobs are cancelled
first.

**Setting on:** deleting a WordPress attachment enqueues one
`delete_remote_files` job covering every verified file across every
revision, then lets WordPress's own deletion continue immediately. It
is a queued job rather than a bucket call inside the
`delete_attachment` hook so a failed delete gets the same
attempt-limited retry (`RetryPolicy`, `JobDispatcher`) as every other
job. The job needs no local file and no WordPress post, only the
object keys stored in `network_media_object_files`. If every attempt
fails, the failure is recorded on the `network_media_objects` row (now
`deleted_locally`) and shown in the per-site "Needs attention" section
(`05-ADMIN-UI.md` §3) with a **Retry delete** action. See
`07-OPEN-QUESTIONS.md` #46.

With a Phase 7 backup bucket configured, that job doesn't delete
anything itself: it marks the files `obsolete`, and the next backup
sweep archives them before removing them from the live bucket (§8).

Turning this setting on shows a one-time confirmation: "From now on,
deleting a media file in WordPress will also permanently delete it
from the bucket on every site in this network. This cannot be undone
once a file is deleted. Continue?"

## 7. Reconciliation and recovery (Phase 6)

Three per-site, on-demand actions, none of them automatic — each is a
button the site admin presses, per `02-SAFETY.md` rule 8 (no silent
destructive action) and rule 10 (when uncertain, do nothing
destructive on your own). See `07-OPEN-QUESTIONS.md` #45–#48 for the
full reasoning.

### Audit this site

Checks every current-revision file (original and derivatives) of each
`offloaded` or `missing` attachment against the bucket by ETag, and
against local disk (`AttachmentAuditor`). It confirms the bucket
exists before trusting any 404; if a bucket can't be read, nothing
changes and the job retries. Per file:

```text
Bucket object             Result
matches the row        →  ok
missing                →  copied back from the backup bucket if it holds
                          a matching copy (current/, then archive/);
                          otherwise uploaded again from this server's
                          copy, on its own, and verified like a push;
                          otherwise lost
a different file       →  never overwritten; reported as different
```

The attachment then ends up:

- **ok**: stays (or returns to) `offloaded`; `has_local_copy` corrected
  to match the original on disk.
- **any file different**: `missing` with reason `different_file`. With
  a backup bucket set, the Missing section offers a confirmed
  **Restore from backup** (`AttachmentAuditor::restoreFromBackup()`,
  the audit again with overwriting allowed).
- **otherwise, any file lost**: `missing` with reason `not_found` (the
  original is lost; **Remove attachment** offered) or `sizes_lost`
  (only some sizes; the rest is still served, and the message points to
  Pull then Regenerate).

Only the lost or different files leave `verified`; every other file of
a `missing` attachment is still served from the bucket. Full design and
reasoning: `12-STAGING-AND-DISASTER-RECOVERY.md` Part A (A8's
"Changed after the independent review" list replaces A2's table) and
`07-OPEN-QUESTIONS.md` #47.

Runs as an `audit_attachment` job per attachment, through the same
review-table-then-progress-popup and `BatchJobRunner` as every other
per-site bulk action. On demand only, no scheduled run, and every run
checks every eligible attachment. **Audit all sites using this bucket**
(network screen, `NetworkAuditService`) queues the same job for every
attachment with a current file in one bucket.

### Pull media back to server

The reverse of "push existing media": for every offloaded attachment
on the site, downloads any file (original or derivative) that's
verified in the bucket but missing locally, writing it back to its
original relative path. The bucket copy is never touched — this is
restore-only, matching "Free local disk space"'s own bucket-safety
promise in reverse. Since a pulled file's bytes are identical to what
local disk already dropped, its existing `network_media_object_files`
row needs no change; `has_local_copy` is corrected to reflect the
restored original.

### Regenerate missing derivatives

For an attachment whose original is present locally, checks for
derivative sizes WordPress currently expects but that aren't on disk.
For each one missing:

1. If a verified bucket copy exists at that relative path, pull it
   down (exact bytes, no processing) — same download path "Pull media
   back to server" uses.
2. Otherwise, call WordPress's own `wp_generate_attachment_metadata()`
   and save the result. This recreates **every** registered size, not
   only the missing ones: `wp_create_image_subsizes()` always starts
   from an empty `sizes` array, and core has no "regenerate one size"
   entry point. Accepted because it only runs when a derivative is
   missing and not recoverable from the bucket, and the result is
   still correct. The metadata write goes through
   `AttachmentEditedSubscriber` (§5), which bumps the revision and
   queues a fresh push when automatic offloading is on, so regenerating
   needs no re-sync logic of its own.

Step 1 is preferred over step 2 whenever possible: a verified bucket
copy is a guaranteed byte-identical restore, where regenerating is a
best-effort re-creation that can differ from what was previously
verified. Scoped to attachments this plugin tracks as offloaded, not a
general "fix any attachment's missing thumbnails" tool — see
`07-OPEN-QUESTIONS.md` #48.

## 8. Backup (Phase 7)

One trigger, a sweep (scheduled or manual), handles everything.
`02-SAFETY.md` rule 3 ("replace before delete") still governs a
superseded file. It is satisfied because the sweep backs a file up
*before* the same sweep deletes it, so the backup never has to run
ahead of schedule. See `07-OPEN-QUESTIONS.md` #53.

### Backup is entirely conditional on being configured

```text
A file leaves use: its revision is superseded (an edit, a regenerate),
or its attachment is deleted with "also delete from the bucket" on (§6)
        ↓
Is a backup bucket configured?
  NO  → delete the files directly (after checking the object is
        this row's file), mark 'deleted'. Nothing else in this
        section applies.
  YES → mark 'obsolete' instead of deleting; no bucket action yet
```

Both cases go through the same method,
`DeleteRemoteFilesService::removeFromLiveBucket()`. With backup off,
this phase changes nothing about existing behavior at all.

### The sweep: scheduled, or "Back up now"

```text
Scheduled hour arrives, OR an admin clicks "Back up now"
        ↓
A network_media_backup_runs row created (status: running)
        ↓
Repeat in batches of 25, same shape as the queue dispatcher:
  - First, every 'obsolete' file:
      CopyObject → backup-bucket/{source}/archive/{today}/{row id}/{key}
      ETag matches the recorded MD5 → set archived_at = now,
      delete live copy, mark 'deleted', remove its current/ mirror
  - Then, every 'verified' file with backed_up_at IS NULL:
      CopyObject → backup-bucket/{source}/current/{key}
      ETag matches → set backed_up_at = now
      Once every current file of an attachment is mirrored, queue its
      held 'remove_local_copy' job (retention "remove", §2)
        ↓
Nothing left in either category
        ↓
Prune archive/{date}/ folders older than the configured retention
        ↓
Mark the backup_runs row completed (or completed_with_errors)
```

A copy is only trusted once the new object's ETag equals the MD5 this
plugin recorded when it first verified the file, the same check a push
uses (Safety Rule 1). A file whose copy fails stays exactly as it was
and is retried by the next run. Within one run, each category is paged
by row id, so a failing file is visited once per run instead of being
retried in an endless loop.

`BackupFileCopier` owns the three per-file operations (mirror, archive,
bring back); the sweep and the restore both call it, so neither has its
own copy of how a file moves in or out of the backup bucket. Rules it
enforces, from the independent review (`07-OPEN-QUESTIONS.md` #54):

- **An archive record is re-checked before it's trusted.** A row that
  already has `archived_at` has its archive object looked up and its
  ETag compared; if it's gone (pruned), differs, or belongs to a backup
  bucket that has since changed, the file is archived again before the
  live copy is deleted. `markVerified` also clears `archived_at` and
  `backed_up_at`, since a row that returns to `verified` has new bytes.
- **The archive write must succeed before the live delete.** If
  `archived_at` can't be recorded, a restore could never find the copy,
  so the live file is left alone.
- **A key another live row owns is never deleted or overwritten.** Keys
  come from the file's path, not the row, so a re-uploaded file can share
  a key with an older row. Archiving the older row then only retires it,
  and a restore skips bringing it back.
- **Archive keys include the row id**
  (`archive/<date>/<row id>/<key>`), so two versions of one file
  archived on the same day can't overwrite each other.
- **One request works a sweep or a restore at a time**, via a MySQL
  `GET_LOCK` (`NamedLock`) that is released automatically if the
  request dies. A request that finds it busy does no work. A sweep won't
  start during a restore or the reverse, and a restore's progress
  expires after 30 idle minutes instead of holding the scheduled backup
  off for a day.

"Back up now" only appears when no schedule is configured
(`05-ADMIN-UI.md` §2). The sweep has the same plain start/tick/stop
shape as "Process queue now" (`QueueDrainService`): no job rows and no
admin-selected list, just the same queries run until nothing matches.

Driving it: a second cron hook on the plugin's existing 5-minute
schedule (`network_media_offload_backup_sweep`) continues whatever run
is active, manual or scheduled, for up to 20 seconds per visit, and
starts the day's scheduled run once its hour has passed. That is why
Stop in the "Back up now" popup only stops watching: the run lives in
the database, not the popup, and cron finishes it. The scheduled sweep
holds off while a restore is in progress.

### Restoring to any past point, for one bucket

On the network screen (`05-ADMIN-UI.md` §2): pick a bucket, then a
row from `network_media_backup_runs` (date, name, note, counts). Any
listed run, not only the most recent: each file row already records
when it was live, so any point costs the same two queries:

```text
Admin picks a bucket and a past run (restore point = that run's completed_at)
        ↓
Query 1 — remove: rows for this bucket, live now ('verified', or
'obsolete' and not yet archived), created_at > restore point
(didn't exist yet at that moment)
        ↓
Query 2 — bring back: rows for this bucket, 'deleted' with
archived_at set, created_at <= restore point < archived_at
(this was in the live bucket at that exact instant)
        ↓
Confirmation with the real counts, and the order rule below
        ↓
Progress popup: each Query 1 file goes through the sweep's own
archive-then-delete step; each Query 2 file is copied from its
archive/<date of archived_at>/<row id>/ copy back to its key, public-read,
ETag checked, row marked 'verified' (archived_at and backed_up_at
cleared, so the next sweep mirrors it again)
```

Details settled while building it (`07-OPEN-QUESTIONS.md` #53):

- **Removing archives first, never deletes outright.** A file "added
  since" may have no backup copy at all yet, so it's archived before it
  leaves the live bucket, the same as anything else. A restore never
  permanently loses a file either.
- **Removes run before bring-backs**, so a key reused across versions is
  never deleted right after it returns.
- **Only runs inside the retention window are offered.** Any archive
  copy a restore to that run needs was made after it, so it's still
  there. Runs older than the window aren't shown rather than shown and
  then only partly restorable. Runs made with a different backup bucket,
  or from before the backup bucket was last found emptied, aren't shown
  either.
- **Stop really stops** (unlike the backup sweep's Stop). Both queries
  shrink as they're worked, so running the same restore again resumes
  it, and repeating a finished restore finds nothing to do.
- A restore won't start while a backup run is active.

This restores the **bucket only**. The matching WordPress/database
state for that same point comes from the admin's own separate server
backup restore. **The order matters: the bucket restore has to run
first.** This plugin's own records, including file history,
`archived_at`, and the backup-runs list, are stored in that same
WordPress database. Restore the database first and those records go
back to the restore point too, leaving the bucket restore nothing to
work from. The confirmation dialog and the screen both say so.
