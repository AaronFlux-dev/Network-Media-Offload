# Admin UI

## 1. Guiding rule

Every screen, every button, every setting must answer, without the
user having to ask: **what does this do, and what is happening right
now?** No jargon (no "manifest," "revision," "idempotent" in the UI —
those are implementation words, not user words). No silent waiting —
if something is running, show a progress bar or a status word, not a
blank screen.

## 2. Network Admin screen (super admin only)

**Network Admin → Network Media Offload** (its own top-level menu
item, not nested under Settings, since a super admin manages a lot of
network-wide state here).

- DigitalOcean Spaces connection form: region, access key, secret key.
  Each field has a short inline explanation of what it is and where to
  find it in the DigitalOcean dashboard. There's no separate "endpoint"
  field: the endpoint is always derived from the region
  (`https://{region}.digitaloceanspaces.com`), so the two can't
  disagree. The region must be a plain region code such as `nyc3`;
  anything else is refused by the save and by Test Connection. Saved
  keys are shown masked, with a **Replace** button. If the database
  rejects a save, the page says so instead of "Settings saved" (the
  per-site screen does the same).
- **Test Connection** button: tests whatever is currently in the form,
  saved or not, and reports success or failure in plain language. In
  dedicated mode it checks every configured dedicated bucket, not just
  the first one. If the keys, region or a bucket name are missing, it
  says which to enter first.
- Bucket mode choice: **Shared bucket** vs. **Dedicated bucket per
  site**, shown as two clearly explained cards, not a dropdown —
  each card states in one sentence what it means and shows the
  resulting example file path.
- Per-mode configuration shows the panel for the chosen mode:
  - Shared mode: the one bucket name, plus a **delivery domain** text
    field (blank means the DigitalOcean-provided domain; a custom
    domain overrides it). A live example URL updates as these fields
    change.
  - Dedicated mode: the per-site bucket list, each row with its own
    bucket name field and its own delivery domain field (same blank
    default, per site). A blank bucket name leaves that site
    unconnected.
- Inline help on the delivery domain field explains what it's for in
  plain language: "This is the web address used to serve your files.
  By default it is the one DigitalOcean gives your bucket. You can
  switch to a custom domain later without affecting any files already
  pushed to the bucket."
- A visible warning under the mode cards: "Changing bucket mode or a
  bucket name does not move any files that are already offloaded. It
  only affects new pushes from now on."
- **"When a media file is deleted in WordPress" checkbox**, off by
  default: *"Also delete it from the bucket."* Plain-language helper
  text right under it explains the tradeoff either way — leaving it
  off means deleted files' bucket copies stick around with no
  built-in cleanup tool; turning it on means deleting a file in
  WordPress permanently deletes it from the bucket too, network-wide,
  with no undo. Turning it **on** requires an explicit one-time
  confirmation dialog restating exactly that before it takes effect.
- **"When this plugin is deleted" checkbox**, off by default: *"Remove
  all plugin data if this plugin is deleted."* Turning it on needs a
  one-time confirmation. When on, `uninstall.php` drops the plugin's
  tables and options; nothing in any bucket is touched either way.
- **Process queue now** button: no confirmation, no review table
  (there's nothing to select; it runs the same dispatcher the cron
  schedule uses). Opens straight to a progress popup that keeps
  ticking until the network-wide queue is empty or **Stop** is
  clicked. Stop only stops the popup from watching; it never undoes a
  job already processed. See `plan/07-OPEN-QUESTIONS.md` #30 and #33.
- **Backup section (Phase 7)**: settings fields for the backup bucket
  name (blank turns backup off), a retention period in days (default
  30, minimum 1), and a "Run a backup every day at" dropdown of hours
  in the network's timezone, with "No schedule" as its blank option so
  "no schedule" can never be saved as midnight. A plain-language note
  explains that new files are mirrored and superseded files are
  archived, then removed from the live bucket, on the same sweep, so a
  file never leaves the live bucket before its backup copy exists. The
  backup bucket must be in the same region as the live buckets
  (DigitalOcean only copies between buckets in one region); its help
  text says so, and **Test Connection** checks it when one is entered.
  If the backup bucket is one of the live buckets, it isn't saved and
  backup stays off; the rest of the form still saves, with a one-time
  error. If it can't be reached, everything saves and the same error
  explains that backups will fail until it's fixed.
- **Back up now (Phase 7)**: only shown when a backup bucket is set and
  no scheduled hour is. Optional name and note fields, and a button
  that opens the shared no-review-table progress popup running the
  sweep until nothing is left. The popup's Stop only stops watching:
  cron finishes the run. See `plan/07-OPEN-QUESTIONS.md` #53.
- **Restore (Phase 7)**: a **Restore from backup** section, shown once
  a backup bucket is set. A bucket dropdown (every source bucket the
  backup holds copies for — one site, in dedicated mode) and, below it,
  a table of every finished run still inside the retention window
  (`network_media_backup_runs`) — finish time, name, note, and file
  counts ("14 new, 3 archived, 0 failed") — not just the most recent
  one, picked with a radio button. Built on the page rather than in the
  shared popup, since the popup's review table is a multi-select
  checkbox list and this is a single choice. **Restore this
  bucket…** fetches the real counts, then shows a plain-language
  confirmation: how many files will be put back, how many added since
  will be removed (and that removed files stay in the backup's archive
  for the retention period), and that this must run **before**
  restoring the site's own database backup for the same point. Then the
  shared progress popup runs the restore; its Stop really stops, and
  running the same restore again resumes it. Restoring the matching
  site/database backup is a separate step outside this plugin; this
  only ever restores the bucket. See `plan/07-OPEN-QUESTIONS.md` #53.
  Only runs made with the current backup bucket, and none from before
  it was last found emptied, are listed (Phase 7 completion).
- **Audit all sites using a bucket (Phase 7 completion)**: shown once
  any bucket has tracked files, with or without backup. A bucket
  dropdown and a button that queues the per-site audit for every site
  with files in that bucket, then the shared no-review-table progress
  popup ("Checked N of M"). Stop only stops watching. This is the
  recovery action after files were deleted from a bucket outside
  WordPress, or a bucket was re-created empty. See
  `12-STAGING-AND-DISASTER-RECOVERY.md` A4.
- Above the form: the "This install" ownership section (§7), any
  one-time backup-bucket save error, and the domain warnings (§7).

## 3. Per-Site screen (each connected site's own admin)

**Site Admin → Media → Network Media Offload** (a submenu of the
site's own Media menu, next to the Media Library it acts on; needs
`manage_options`). In shared mode, sites are
connected only when a shared bucket is configured; in dedicated mode,
only sites with a dedicated bucket assigned in Network Settings show
this menu and related Media Library controls.

- Read-only "Where your files go" box: current bucket/mode, inherited
  from network settings, with a note that only the network admin can
  change this.
- Retention policy choice, plain language:
  - "Keep local files as a backup after pushing to the bucket" vs.
  - "Remove local files once they're confirmed safe in the bucket
    (saves server disk space)."
  - Changing this **shows a confirmation dialog** the first time it's
    switched to "remove," explaining exactly what will start
    happening to future and already-queued files.
- On/off toggle for automatic offloading of new uploads on this site,
  with a one-line explanation of what turning it off means (existing
  offloaded files stay offloaded; new uploads just won't be pushed
  automatically).
- Status summary: counts of Local only / Queued / Pushing / Offloaded /
  Failed / Missing for this site.
- **Push existing media to bucket** button, with a line showing how
  many files and how much data aren't pushed yet (cached for a few
  minutes, with a **Recalculate** link). Clicking
  it opens a **review table** listing every un-offloaded file (each
  pre-checked, with its size) rather than starting immediately —
  unchecking a row excludes it from this run. **Start** begins the
  push; **Cancel** on this screen closes the popup with no server-side
  effect at all, since nothing has been queued yet.
- Live progress popup once started: "X of N files pushed" with a
  **Stop** button that's the only way to actually cancel it. Closing
  the popup (or navigating away, or closing the tab) does not stop the
  push — reopening this screen while one is still in progress
  reconnects to it and shows current progress automatically, it
  doesn't start over.
- **Needs attention** section: failed files, plain-language reason for
  each, a **Retry** link per file, and a **Retry all** button that
  opens the same shape of review table — every currently-failed file,
  pre-checked, with its failure reason shown instead of a size — before
  re-queuing whatever's still checked through the real queue. Also
  includes (Phase 6) any attachment whose deletion failed to clean up
  its bucket files, with a **Retry delete** action in place of
  **Retry** for that row — the attachment itself is already gone, so
  the row's label makes that explicit rather than implying it still
  exists. See `plan/07-OPEN-QUESTIONS.md` #46.
- **Local disk space** section: a plain-language note on how many
  already-offloaded files still have a local copy (retention was
  "keep," or a switch to "remove" only ever applies going forward —
  this is the retroactive cleanup neither of those cover), and a
  **Free local disk space** button that opens the same shape of
  review table — every eligible file, pre-checked, with how much
  local space it uses — before removing whatever's still checked. The
  bucket copy is never touched by this. See
  `plan/07-OPEN-QUESTIONS.md` #36.
- **Reconciliation** section (Phase 6): three on-demand buttons, each
  opening the same shape of review-table-then-progress-popup as every
  other action on this screen —
  - **Audit this site** — checks every file of every offloaded (or
    previously missing) attachment against local disk and the bucket
    by content, silently correcting `has_local_copy` where nothing's
    actually wrong. A file lost from the bucket is copied back from the
    backup bucket when it holds one, or else uploaded again from this
    server's copy; both only write into an empty location and are
    checked by ETag. Anything left becomes "Missing" and is listed in
    a **Missing** section showing what the audit found per attachment:
    **Remove attachment** (with a `confirm()`) when the original is
    gone everywhere, no action when only some sizes are lost (the
    message points to Pull then Regenerate), and, where the bucket
    holds a different file at the attachment's location and a backup
    bucket is set, **Restore from backup** (a `confirm()` first; the
    only action in this plugin that overwrites a bucket object).
  - **Pull media back to server** — downloads any file verified in the
    bucket but missing locally, back to its original path. Never
    touches the bucket copy.
  - **Regenerate missing derivatives** — for attachments with a local
    original, restores or recreates any derivative size currently
    missing on disk (pulled from the bucket if a verified copy exists
    there, regenerated via WordPress's own image-sizing otherwise).
  See `plan/04-UPLOAD-AND-QUEUE-FLOW.md` §7 and
  `plan/07-OPEN-QUESTIONS.md` #45–#48.
- **Serving** section: a default-on **Rewrite embedded uploads links**
  checkbox. This controls only the broad public rendered-content scan
  for literal `/wp-content/uploads/` links described in
  `plan/07-OPEN-QUESTIONS.md` #42; it does not run in admin, AJAX,
  REST, or Elementor editor/preview contexts. The normal WordPress
  attachment URL filters, the Elementor SVG metadata fix, and the
  redirect of a direct request for a removed uploads file to its bucket
  copy (`plan/07-OPEN-QUESTIONS.md` #52) stay active regardless of
  this setting.

All of the above (including Phase 6's reconciliation actions) share
one implementation: a single review-table-then-progress-popup
component (`assets/admin-bulk-action-popup.js`) and a single
job-creation/polling engine (`BatchJobRunner`), reused by every bulk
action in this plugin, including the Media Library ones in §4. See
`plan/07-OPEN-QUESTIONS.md` #33 for why a review step comes before
running and why every bulk action shares one component. The popup's resilience to dropped ticks and
cache flushes is in `plan/04-UPLOAD-AND-QUEUE-FLOW.md` §1.

## 4. Media Library integration

Everything here appears only on a connected site (§3).

**Status display.** A plain-language **Offload status** column in the
List view, and the same status in the **Grid view attachment details
popup** and the **single attachment edit screen** (both rendered from
`attachment_fields_to_edit`, so one implementation covers both). Labels
come from `OffloadStatusPresenter`: Not yet pushed / Queued / Pushing… /
Offloaded (or "Offloaded, local copy intact") / Failed: *reason* /
Missing. There is no separate
`Uploading`/`Verifying` state or badge styling (see
`plan/07-OPEN-QUESTIONS.md` #21). Grid view attachment cards also show
a small colored dot in the top-right corner for the same status, so
the grid can be scanned without opening each attachment.

**Single-attachment "Push to bucket".** A row action in the List view,
and a button next to the status in the Grid popup and edit screen.
Shown only while the attachment can still be pushed (not `offloaded`
or `missing`); `PushAttachmentService` also refuses a no-op push
itself, so this holds even if the action is triggered directly
(`plan/07-OPEN-QUESTIONS.md` #20).
It pushes synchronously in that request and redirects back with a
plain-language success/failure notice.

**Bulk Actions: "Push to bucket" and "Remove local copy from
server."** Both open the shared review-table-then-progress popup (§3).
The selection is checked against current status first: attachments
already offloaded (push), or not offloaded or with no local copy
(remove), are left out of the table with a count shown instead.
**Start** queues the rest through the real background queue. "Remove
local copy from server" is the same retroactive cleanup as §3's
**Free local disk space**, over the selection instead of the whole
site. Both entries share one script
(`assets/admin-media-library-bulk-actions.js`), which reads a list of
action configs registered through the
`network_media_offload_bulk_actions` filter. See
`plan/07-OPEN-QUESTIONS.md` #18, #33 and #36.

Both actions also appear in the **Grid view's "Bulk Select" toolbar**.
Grid view has no PHP filter for bulk actions, so
`assets/admin-media-grid-bulk-actions.js` adds one button per
registered action, shown and enabled the same way core's "Delete
permanently" button is. Both surfaces call the same
`NMOBulkPopup.openForIds()`. See `plan/07-OPEN-QUESTIONS.md` #37.

**"Filter by offload status" dropdown** in both views, next to
WordPress's own filters:

- **List view**: a native filter dropdown (`restrict_manage_posts` +
  `pre_get_posts`), submitted with the rest of the form.
- **Grid view**: WordPress has no PHP hook for a Grid view filter, so
  it is added to the attachments-browser toolbar via JS
  (`assets/admin-media-grid-status-filter.js`), with the query
  narrowed through `ajax_query_attachments_args`. It reads the same
  option list from `OffloadStatusFilter`, so the wording matches the
  List view.

Options: Not yet pushed / Queued / Pushing… / Offloaded / Offloaded,
local copy intact / Failed / Missing (no per-row failure reason, since
a dropdown option can't show one). See `plan/07-OPEN-QUESTIONS.md` #35
and #36.

## 5. What's explicitly not built in v1

- No dry-run mode.
- No detailed job/queue internals screen (lock tokens, attempt counts,
  raw timestamps) — that's implementation detail, not something the
  target user needs to see. If you need that for debugging later, it
  can be a hidden/advanced screen, not part of the core UI.
- No operation history log screen. Current state (what's offloaded,
  what's failed) is shown; a historical audit trail of every past
  operation is not part of this plan.

## 6. Queue health notice

Not tied to any one screen — a plain admin notice (network admin
screens and every site's wp-admin, since the queue itself is
network-wide) shown only to users who can `manage_network_options`.
WordPress's own cron only runs on a real site visit, so a genuinely
low-traffic network could leave queued jobs sitting untouched with
nothing visibly wrong. If jobs have been waiting past a threshold (30
minutes by default) without being picked up, the notice says so in
plain language and points at setting up a real server-level cron job
instead of relying on visits — see `plan/07-OPEN-QUESTIONS.md` #22 for
why an admin notice, not a bigger fix, was the answer here.

Phase 7 adds a second check to the same notice class, same audience:
when a daily backup schedule is set and no backup has finished in the
last 26 hours (measured from the last finished run, or from when the
settings were last saved if there has never been one), it says so and
points at the same server-level cron fix. With or without a schedule,
it also warns when the latest finished backup had failed copies,
pointing at Test Connection, and, for seven days after the backup
bucket was found emptied, that everything is being copied into it
again and older restore points are gone (Phase 7 completion). See
`plan/07-OPEN-QUESTIONS.md` #53.

On a copy of the database, or a network nothing has claimed yet, these
queue and backup notices are not shown (Phase 8, E17): the ownership
notice below says why nothing runs instead.

## 7. Install ownership (Phase 8)

See `12-STAGING-AND-DISASTER-RECOVERY.md` Part B.

- **"This install" section**, at the top of the network screen: this
  install's short ID and server, a recommendation to set
  `NETWORK_MEDIA_OFFLOAD_INSTALL_ID` on live when it isn't set, and one
  of three views:
  - **Unclaimed**: **Claim these buckets for this install**, with a
    confirmation naming the install and every bucket, and saying to do
    it on live only.
  - **Copy or Conflict**: who owns the buckets, and **Make this the
    live install**. If the other install wrote within the last day, the
    network domain must be typed to confirm.
  - **Owner**: each bucket's state. A bucket whose marker is ahead of
    this database says to run "Audit all sites using this bucket", and
    offers **Mark this database as current** once that audit has
    finished without failures.
- **Read-only settings on a copy (D3):** the settings form is disabled,
  and a save is refused on the server too.
- **Notices on every admin screen:** a copy (to site admins too: their
  uploads stay on that server), unclaimed, a bucket that is behind, owned
  by another install, or emptied. They read only the database; the
  network screen refreshes the markers first.
- **Refused actions say why.** Back up now, restore, the network audit
  and every site action that would write to a bucket refuse at the start
  with the same plain reason (`BucketOwnership::refusal()`); the shared
  popup shows it.
- **Domain warning (E21):** when a delivery domain or bucket name
  contains one of the network's domains.
