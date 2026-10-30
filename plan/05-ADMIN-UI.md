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
item — not nested under Settings; a super admin manages enough
network-wide state here that it earns its own menu entry rather than
competing for attention inside Settings' own submenu list)

- DigitalOcean Spaces connection form: region, access key, secret key.
  Each field has a short inline explanation of what it is and where to
  find it in the DigitalOcean dashboard. There's no separate "endpoint"
  field — DigitalOcean Spaces endpoints always follow
  `https://{region}.digitaloceanspaces.com`, so asking for both risks
  the two silently disagreeing (e.g. an endpoint left over from a
  different region than the one currently selected). The endpoint is
  derived from region, not entered.
- **Test Connection** button — calls the bucket, reports success/
  failure in plain language before anything else can be configured.
  In dedicated mode it checks every configured dedicated bucket, not
  just the first one.
  Disabled/greyed with a tooltip explaining why until credentials are
  filled in.
- Bucket mode choice: **Shared bucket** vs. **Dedicated bucket per
  site**, shown as two clearly explained cards, not a dropdown —
  each card states in one sentence what it means and shows the
  resulting example file path.
- Per-mode configuration appears only once a mode is chosen:
  - Shared mode: the one bucket name, plus a **delivery domain**
    field, defaulted to "Use the DigitalOcean-provided domain" with an
    option to switch to a custom domain. A live example URL updates as
    these fields change.
  - Dedicated mode: the per-site bucket list, each row with its own
    bucket name field and its own delivery domain field (same default/
    override choice, per site).
- Inline help on the delivery domain field explains what it's for in
  plain language: "This is the web address used to serve your files.
  By default it's the one DigitalOcean gives your bucket. You can
  switch to a custom domain later without affecting any files already
  pushed to the bucket."
- A visible warning wherever a change would affect where *future*
  files go: "This does not move any files that are already offloaded.
  It only affects new pushes from now on."
- **"When a media file is deleted in WordPress" checkbox**, off by
  default: *"Also delete it from the bucket."* Plain-language helper
  text right under it explains the tradeoff either way — leaving it
  off means deleted files' bucket copies stick around with no
  built-in cleanup tool; turning it on means deleting a file in
  WordPress permanently deletes it from the bucket too, network-wide,
  with no undo. Turning it **on** requires an explicit one-time
  confirmation dialog restating exactly that before it takes effect.
- **Process queue now** button — no confirmation, no review table
  (there's nothing to select; it just runs the same dispatcher the
  cron schedule uses). Opens straight to a progress popup that keeps
  ticking until the network-wide queue is empty or **Stop** is
  clicked. Stop only stops the popup from watching — it never undoes a
  job already processed. See `plan/07-OPEN-QUESTIONS.md` #30 and #33.
- **Backup section (Phase 7)**: a backup bucket name field, a retention
  period in days (default 30), and an optional scheduled hour for the
  automated sweep (blank means no automatic schedule). Plain-language
  note on what this covers: new files are mirrored and superseded files
  are archived-then-removed from the live bucket, both on the same
  sweep — a file is never removed from the live bucket until its backup
  copy exists, but that happens at the next sweep, not instantly.
  A **"Back up now"** button — same shape as **Process queue now** (no
  review table; nothing to select), a progress popup that keeps running
  the same sweep until there's nothing left or the admin stops watching
  — but **only shown when no scheduled hour is set**. A configured
  schedule is trusted to be enough on its own, unlike the queue's own
  button, which stays useful even with cron configured. See
  `plan/07-OPEN-QUESTIONS.md` #53.
  The name and note fields sit next to the button (both optional), and
  the popup's Stop only stops watching: cron finishes the run.
  The backup bucket must be in the same region as the live buckets
  (DigitalOcean only copies between buckets in one region); its help
  text says so, **Test Connection** checks it when one is entered, and
  saving shows a one-time error if it can't be reached or is one of the
  live buckets (the save still goes through).
  Settings fields: the backup bucket name (blank turns backup off), a
  retention period in days (minimum 1), and a "Run a backup every day
  at" dropdown of hours in the network's timezone, with "No schedule"
  as its blank option, so "no schedule" can never be saved as midnight.
- **Restore (Phase 7)**: a **Restore from backup** section, shown once
  a backup bucket is set. A bucket dropdown (every source bucket the
  backup holds copies for — one site, in dedicated mode) and, below it,
  a table of every finished run still inside the retention window
  (`network_media_backup_runs`) — finish time, name, note, and file
  counts ("14 new, 3 archived, 0 failed") — not just the most recent
  one, picked with a radio button. Any listed run can be picked, at the
  same cost regardless of how far back it is. Built on the page rather
  than inside the shared popup, since the popup's review table is a
  multi-select checkbox list and this is a single choice. **Restore this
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
- **Backup history reset notice (Phase 7 completion)**: for seven days
  after the backup bucket was found emptied or replaced, a warning
  explains that everything is being copied into it again and older
  restore points are gone.

## 3. Per-Site screen (each connected site's own admin)

**Site Admin → Media → Network Media Offload** (a submenu of the
site's own Media menu, alongside Library and Add Media File — this
screen is fundamentally about media the site already has, so it
belongs next to the rest of the Media Library rather than cluttering
the top level of every site's admin menu). In shared mode, sites are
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
- **Push existing media to bucket** button — always shows exactly how
  many files and roughly how much data will be affected first. Clicking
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
    actually wrong, and copying a file lost from the bucket back from
    the backup bucket when one holds it (Phase 7 completion: the one
    repair it does on its own, since it only ever writes into an empty
    location and is checked by ETag). Otherwise it surfaces a **Push to
    bucket**-eligible row (reverted to "Not yet pushed") when the local
    file is still there, and a **Remove attachment** row (status
    "Missing") when no copy exists anywhere. The **Missing** section
    shows what the audit found for each row. Where the bucket holds a
    different file at the attachment's location, the row offers
    **Restore from backup** (a `confirm()` first; the only action in
    this plugin that overwrites a bucket object) instead of Remove.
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
  attachment URL filters and Elementor SVG metadata fix remain active
  serving behavior for offloaded media.

All of the above (including Phase 6's reconciliation actions) share
one implementation: a single review-table-then-progress-popup
component (`assets/admin-bulk-action-popup.js`) and a single
job-creation/polling engine (`BatchJobRunner`), reused by every bulk
action in this plugin — see §4 below and
`plan/10-BUCKET-SYNC-COMPARISON.md` §2 for why a review step before
running was added, and `plan/07-OPEN-QUESTIONS.md` #33 for the decision
to share one component instead of building it four times.

## 4. Media Library integration

**Phase 2 (what's actually there right now):** a plain "Push to
bucket" row action on each attachment in the Media Library **list**
view (not the grid view — WordPress row actions only exist in the
list table). Clicking it redirects back with a plain-language success/
failure notice — a single file, still a deliberately minimal trigger,
not the real UI described below.

**The Bulk Actions "Push to bucket" entry** originally looped the same
synchronous push over the whole selection in one request (accepted as
a real timeout risk on a large selection, only ever warned about above
20 files). It now opens the same review-table-then-progress-popup
component §3 uses: the selection is checked against current status
first (already-offloaded attachments are excluded from the table, with
a count shown instead), then **Start** enqueues whatever's left
through the real background queue instead of pushing synchronously —
removing the timeout risk instead of just warning about it. See
`plan/07-OPEN-QUESTIONS.md` #18 and #33.

**A second Bulk Actions entry, "Remove local copy from server,"**
does the same retroactive cleanup as §3's "Free local disk space"
button, over the admin's selection instead of every eligible file on
the site — attachments in the selection that aren't offloaded, or
already have no local copy, are excluded from the review table the
same way already-offloaded ones are excluded from the push entry
above. Both Bulk Actions entries share one popup script
(`assets/admin-media-library-bulk-actions.js`), which reads a list of
registered action configs rather than being hardcoded to one — see
`plan/07-OPEN-QUESTIONS.md` #36.

**Both actions also appear in the Grid view's "Bulk Select" toolbar**,
not just the List view dropdown — Grid view has no PHP filter for bulk
actions (its toolbar is JS-only, the same reason the status filter
dropdown below needed its own script), so
`assets/admin-media-grid-bulk-actions.js` adds one button per
registered action there, shown/enabled the same way core's own
"Delete permanently" button is. Both trigger surfaces call the same
shared function (`NMOBulkPopup.openForIds()`) — this is a second
*trigger* for the same two actions, not a second implementation of
them. See `plan/07-OPEN-QUESTIONS.md` #37.

**A "Filter by offload status" dropdown** exists in both views, next
to WordPress's own filters (mime type, date):

- **List view**: a native filter dropdown (`restrict_manage_posts` +
  `pre_get_posts`), exactly the same mechanism WordPress's own filters
  use — submits with the rest of the form when "Filter" is clicked.
- **Grid view**: WordPress has no PHP hook for adding a Grid view
  filter (its queries run through `wp_ajax_query_attachments()`, not a
  page-load `WP_Query`), so this one is added to the attachments-
  browser toolbar via JS (`assets/admin-media-grid-status-filter.js`,
  extending `wp.media.view.AttachmentsBrowser`/`AttachmentFilters`),
  reading the same option list from `OffloadStatusFilter` so the
  wording never drifts between the two views.

Options: Not yet pushed / Queued / Pushing… / Offloaded / Offloaded,
local copy intact / Failed / Missing — the same vocabulary
`OffloadStatusPresenter` already uses elsewhere, minus the
per-attachment failure reason (a dropdown option can't show a
different one per row). See `plan/07-OPEN-QUESTIONS.md` #35. The two
offloaded options split in #36 once "does it still have a local
copy" became its own tracked, filterable fact.

Also Phase 2: a plain-language **status column** in the Media Library
list view (Not yet pushed / Offloaded / Failed: *reason*), and the
same status plus a "Push to bucket" button in the **Grid view
attachment details popup** and the **single attachment edit screen** —
both of those render from the same underlying WordPress mechanism
(`attachment_fields_to_edit`), so one implementation covers both.
Grid view attachment cards also show a small top-right colored marker
using the same status slug, so the grid can be scanned without opening
each attachment popup.
Values shown are read directly from `network_media_objects.status`;
in Phase 2's synchronous flow the only statuses ever actually seen are
"not yet pushed," "offloaded," or "failed" — `queued`/`pushing`/
`verifying` exist in the data model but nothing produces them as an
observable state until Phase 3's queue does.

The row action and the Grid popup/edit screen button are only shown
for an attachment that **isn't** already offloaded — once it is,
there's nothing left to trigger, so the button disappears rather than
sitting there able to re-run a no-op push. The Bulk Actions entry
itself stays visible regardless (it's a selection-level menu item, not
tied to one attachment's status), but pushing a selection that
includes already-offloaded attachments reports them separately in the
resulting notice ("N pushed, N already offloaded, N failed") rather
than counting them as freshly pushed. `PushAttachmentService` enforces
the "nothing to push" outcome itself, not just the UI, so this holds
even if the action is triggered directly. See
`plan/07-OPEN-QUESTIONS.md` #20.

**Phase 3 (what's actually there now):** the same three surfaces above
start showing real `Queued` / `Pushing…` states — still plain text,
same as Phase 2, as jobs actually move through the queue instead of
only ever showing the instantaneous end result of a synchronous push.
No separate `Uploading`/`Verifying` split and no status-badge styling
— both were in this section's original wording but turned out not to
be needed for the roadmap's actual exit condition, and adding either
would have been scope beyond what was asked for. See
`plan/07-OPEN-QUESTIONS.md` #21. A failed attachment shows
`Failed: <reason>` exactly as it already did in Phase 2 — there's no
"Needs attention" list yet; that's still Phase 4's per-site screen, and
until it exists, the existing manual "Push to bucket" trigger is the
only recovery path for a failed attachment.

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
pointing at Test Connection. See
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
