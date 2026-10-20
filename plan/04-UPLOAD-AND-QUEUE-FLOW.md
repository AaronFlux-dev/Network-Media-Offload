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
network gets visited, the whole network's queue moves forward. Worth
telling the user in the UI: pointing a real server cron at
`wp-cron.php` on any one site (even the main site) keeps offloading
running reliably even if some sites get little traffic.

**AJAX batch loop**, used for the "push existing media" button (see
below) — doesn't wait for cron ticks, processes immediately while the
admin is watching the progress popup. This is the faster, interactive
path.

The two aren't separate systems — they both work off the same
`network_media_jobs` queue and both call the exact same
`PushAttachmentService::push()`. The AJAX loop just claims and
processes jobs faster than waiting for the next cron tick. If nothing
is actively driving the queue via AJAX (the progress popup isn't
open), the cron dispatcher keeps working through whatever's still
`pending` — see §3 for what that means for the bulk-push flow
specifically.

## 2. New upload (automatic path)

This path only creates jobs for connected sites: shared mode requires a
shared bucket, and dedicated mode requires the current site to have a
dedicated bucket assigned in Network Settings. An unconfigured
dedicated-bucket site no-ops at the hook boundary instead of creating a
job that can only fail later.

```text
File uploaded through WordPress on Site X
        ↓
WordPress finishes generating attachment metadata (original + derivatives)
        ↓
Plugin creates a Media Object row + Object File rows (one per file)
        ↓
Plugin creates one 'push_attachment' job, status = pending
        ↓
Media Library shows this attachment as "Queued"
        ↓
(next cron tick, could be seconds to a few minutes later)
        ↓
Job claimed → files uploaded to bucket → each file verified
        ↓
All verified → Media Object marked "Offloaded"
        ↓
Retention policy checked for this site
        ↓
If "remove after verified": local files deleted, state → done
If "keep local files": local files stay, state → done
```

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
Site admin clicks "Push existing media to bucket"
        ↓
Confirmation dialog:
  "This will push N files (X GB) to your bucket. Files already
   offloaded are skipped. If your retention policy is 'remove after
   verified,' local copies will be deleted once each file is
   confirmed safe in the bucket. Once started, this keeps running in
   the background even if you close this window — press Stop to
   actually cancel it."
        ↓
Admin confirms
        ↓
Plugin creates a 'push_attachment' job for every un-offloaded
attachment on this site
        ↓
Popup opens and drives an AJAX loop: process a small batch → update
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
removed from the queue. A file that's mid-upload when Stop is pressed
finishes that one file first (its result is recorded normally,
success or failure) rather than being aborted partway through — this
keeps the "retries never corrupt state" rule intact. Nothing already
offloaded is touched by stopping.

## 4. Failure handling

A file that fails to upload or fails verification:

- Is marked `failed` with a plain-language reason (not a raw
  exception string).
- Does **not** trigger local deletion under any retention policy.
- Shows up in a "Needs attention" list with a **Retry** button.
- Retrying re-runs the same `PushAttachmentService::push()` — because
  it's idempotent (safety rule #6), retrying a job that partially
  succeeded doesn't re-upload files that already verified, and doesn't
  create duplicate records.

## 5. Changed/replaced attachments

If an attachment already offloaded gets replaced (new file uploaded to
the same attachment ID, or derivatives regenerated by a thumbnail
plugin):

```text
Revision number increments
        ↓
New Object File rows created for the new revision
        ↓
New job created for the new revision
        ↓
Upload + verify the new files
        ↓
Only after the new files verify: old revision's files marked obsolete
        ↓
(if retention allows) old local files removed, old remote files
optionally cleaned up later — never before the replacement is verified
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
knows those bucket files exist and belong to something — this plan
doesn't include a cleanup/reconciliation tool to find and remove
orphaned files later, so know that turning this off means orphaned
files can accumulate in the bucket over time with no built-in way to
clear them in v1.

**Setting on:** deleting a WordPress attachment enqueues a
`delete_remote_files` job for every verified file across every
revision, then lets WordPress's own deletion continue immediately —
not a synchronous bucket call inside the `delete_attachment` hook.
Revised from the original "same request, no separate queued job"
design (Phase 2) once Phase 6 needed this to actually retry: the
original synchronous call had no way to retry a failed delete beyond
whatever `recordRemoteDeleteFailure()` could record on a
`network_media_objects` row that, after deletion, no screen ever read
again. Routing it through the real queue instead gives it the same
attempt-limited retry (`RetryPolicy`, `JobDispatcher`) every other job
type already has, for free. The job needs no local file and no
WordPress post to still exist — it only acts on object keys already
stored in `network_media_object_files` — so it runs correctly whether
it's claimed a second later or after the post (and its postmeta) are
long gone. If every attempt fails, the failure is recorded on the
`network_media_objects` row (now `deleted_locally`) and surfaced in the
per-site "Needs attention" section (`05-ADMIN-UI.md` §3) with its own
**Retry delete** action, alongside ordinary failed pushes — see
`07-OPEN-QUESTIONS.md` #46.

Turning this setting on shows a one-time confirmation explaining
exactly what it means: "From now on, deleting a media file in
WordPress will also permanently delete it from the bucket on every
site in this network. This cannot be undone once a file is deleted."

## 7. Reconciliation and recovery (Phase 6)

Three per-site, on-demand actions, none of them automatic — each is a
button the site admin presses, per `02-SAFETY.md` rule 8 (no silent
destructive action) and rule 10 (when uncertain, do nothing
destructive on your own). See `07-OPEN-QUESTIONS.md` #45–#48 for the
full reasoning.

### Audit this site

Checks every currently-`offloaded` attachment's **main file only**
(not derivatives — see #47) against both local disk and the bucket:

```text
For each offloaded attachment on this site:
  Local file exists?  Bucket object exists?
        yes                   yes             → nothing to do
        no                    yes             → silently correct has_local_copy to false
                                                 (AttachmentUrlResolver already serves the
                                                 bucket copy automatically — nothing was broken)
        yes                   no              → reset to local_only, reset this object's
                                                 file rows off 'verified' → "Push to bucket"
                                                 reappears everywhere it normally does
        no                    no              → status becomes 'missing'; surfaced with a
                                                 "Remove attachment" action (the one case this
                                                 plugin cannot repair, since there's no copy
                                                 anywhere to recover from)
```

Runs as an `audit_attachment` job per attachment, through the same
queue/`BatchJobRunner` review-table-then-progress-popup every other
bulk action here uses. No scheduled cron run — on demand only, and
every run checks every offloaded attachment, not just ones touched
since a previous run (there is no previous-run state to compare
against).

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
   for the attachment. This does **not** regenerate only the missing
   size(s) — `wp_create_image_subsizes()` always starts from a fresh,
   empty `sizes` array before generating (confirmed by reading
   `wp-admin/includes/image.php` directly, not assumed), so calling it
   recreates every currently-registered size from the original,
   including ones that were already fine. There is no core entry point
   for "regenerate only this one missing size" short of reimplementing
   `_wp_make_subsizes()`'s internals — not something this plugin takes
   on. Accepted as a real but bounded cost: only triggered when at
   least one derivative is confirmed missing and unrecoverable from the
   bucket, and the result (every current size, freshly generated) is
   still correct, just not minimal. That call's own
   `wp_update_attachment_metadata` write is already hooked by
   `AttachmentEditedSubscriber` (Phase 3/5), which bumps the revision
   and enqueues a fresh `push_attachment` job for the whole attachment
   automatically — regenerating does not need its own re-sync logic.

Step 1 is preferred over step 2 whenever possible: a verified bucket
copy is a guaranteed byte-identical restore, where regenerating is a
best-effort re-creation that can differ from what was previously
verified. Scoped to attachments this plugin tracks as offloaded, not a
general "fix any attachment's missing thumbnails" tool — see
`07-OPEN-QUESTIONS.md` #48.
