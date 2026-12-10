# Changelog

All notable changes to this plugin are logged here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). See
[`plan/08-WORKING-RULES.md`](plan/08-WORKING-RULES.md) for what gets
logged and when.

## [Unreleased]

## [0.2.6] - 2026-12-10

### Fixed
- On sites set to "remove local copy after verified", files added by
  "Push to bucket" on an offloaded attachment (such as the pre-edit
  originals of an edited image) now leave the server too: right away
  with no backup bucket, or once the backup has copied them. Before,
  they stayed when the edited image itself was already off the server.

## [0.2.5] - 2026-12-10

### Added
- `scripts/stop-using-buckets.php`: moves every site back to serving
  media from its own server (settings, pull, checksum check, rewrite of
  bucket URLs saved in content, Elementor CSS and caches). Dry run by
  default.
- `NETWORK_MEDIA_OFFLOAD_REMOVE_DATA_ON_UNINSTALL` in wp-config.php
  chooses data removal on delete after the plugin is deactivated.

### Removed
- The one-off repair scripts (`repair-elementor-bucket-upload-links`,
  `repair-moovnation-icon-2-svg`, `repair-no-local-file-failures`,
  `repair-reused-filename`, `repair-scaled-original-images`,
  `repair-unconfigured-site-push-jobs`). Each fixed a past state that
  no longer exists; they remain in the git history.

### Fixed
- "Restore original image" now works after an edit once local copies
  are removed: the pre-edit files WordPress keeps are pushed and stay
  in the bucket instead of being removed as superseded.
- "Push to bucket" on an offloaded attachment whose cleanup kept files
  now pushes just those files, as the attachment's note asks, without
  changing what's already in the bucket.
- Deactivating or deleting the plugin removes its scheduled tasks from
  every site, and they are only scheduled on the main site.

## [0.2.4] - 2026-12-10

### Fixed
- An image edited in WordPress's image editor after its local copy was
  removed is now pushed as a new version. Before, the edit was never
  recorded, so the edited file stayed only on the server until a
  cleanup deleted it.
- Freeing local disk space (and the automatic removal after "remove
  after verified") now deletes a file only when the bucket holds a
  verified copy with the same size and checksum. Files that were never
  pushed, or whose bytes changed, are kept and noted on the attachment
  instead of being deleted.

## [0.2.3] - 2026-12-04

### Added
- `scripts/repair-reused-filename.php` repairs an attachment that was
  saved under an offloaded file's name before this fix. It renames the
  newer attachment's files to `-1` and pushes them, leaving the older
  attachment untouched. Dry run by default.

### Fixed
- A new upload is no longer given the same file name as an offloaded
  file whose local copy was removed. WordPress only checked the local
  folder, so a re-uploaded file could reuse the old name, fail to push
  as a collision, and be left with no other copy. It now gets `-1`,
  `-2` and so on, as it would if the old file were still on disk.

## [0.2.2] - 2026-11-06

### Fixed
- "Remove all plugin data" now also removes each site's setup-notice
  flag, each attachment's recorded bucket location, and the plugin's
  short-lived messages and caches. Before, these stayed in the database
  after the plugin was deleted.
- Saving the network settings with the credential fields left blank no
  longer risks erasing the stored access and secret keys. If they could
  not be decrypted (for example after the encryption key was lost),
  the save used to overwrite them with empty values.
- A settings save the database rejects now says so, on both the
  network and per-site screens, instead of showing "Settings saved".
- The region must be a DigitalOcean region code such as "nyc3"; any
  other value is refused by the save and by Test Connection.
- Bucket assignments are no longer saved for site IDs that don't exist.
- With no backup bucket, retrying a failed bucket delete for a removed
  attachment could delete the bucket file of a newer attachment that had
  been uploaded with the same file. That file is now left alone.
- Stopping a progress popup cancels only that popup's own work. Before,
  stopping an audit, pull, regenerate or free-disk-space run could also
  cancel a pending push from an edit or a pending bucket delete for the
  same files, and stopping one push run could leave another one stuck
  short of 100%.
- If the database refuses to record a new push job, the attachment now
  stays "Not yet pushed" instead of showing "Queued" with nothing behind
  it, and progress popups and the network audit still finish.
- File paths from attachment metadata that point outside the uploads
  folder (`..`, absolute paths) are ignored, so they can never decide
  which local file is removed, where a pulled file is written, or what
  bucket key is used.
- Delivery URLs now encode each part of the file's bucket path, so a
  file name with a space, `#` or `?` still loads.
- The "Push to bucket" link only works for the attachment it was made
  for, and its result notice can no longer be made to show arbitrary
  text through the page address.

## [0.2.1] - 2026-11-06

### Fixed
- "Back up now", "Audit all sites using this bucket" and the other
  progress popups no longer stop with "Something went wrong" when one
  request is dropped: a tick that gets no answer is tried again, for
  about 30 seconds, before the popup gives up.
- The progress of a running batch, audit, restore or backup is kept in
  the database instead of a transient. On a site with a persistent
  object cache (Redis), any plugin that flushed the cache erased it, so
  the popup reported that nothing was running and a restore could lose
  its place.

## [0.2.0] - 2026-11-02

### Added
- Phase 8: only the live install changes the buckets (Safety Rule 13).
  Each install has an ID from its own server's database connection,
  table prefix and path; the database records which install owns the
  buckets, and each bucket holds a private ownership marker with a
  sequence number. Database version 1.10.0.
- Phase 8: a staging site, a local copy, or a backup restored on another
  server shows media from the buckets but never uploads, deletes, backs
  up or restores; its storage and backup settings are read only, and
  every admin screen says so. Queued jobs wait there instead of failing.
- Phase 8: live running on an older database (a staging push, a restored
  backup) keeps uploading, but pauses deletes, backups and restores
  until "Audit all sites using this bucket" has run and a network admin
  clicks "Mark this database as current".
- Phase 8: "This install" on the network screen: claim the buckets (once,
  on live, after deploying), make this the live install after a move,
  and each bucket's state. An hourly check reads every marker.
- Phase 8: a warning when a delivery domain or bucket name contains the
  site's own domain, which a staging search-replace would rewrite.
- A browser test (`tests/Browser/`) drives the recovery and ownership
  screens in Chrome, and `tests/Integration/ownership-e2e.php` covers
  Phase 8 against real buckets.
- Phase 7: "Audit this site" copies a file missing from the bucket back
  from the backup bucket, from its current copy or any archived copy
  still kept, instead of marking the attachment Missing. It now checks
  every size of every attachment by content, and re-checks attachments
  an earlier audit marked Missing.
- Phase 7: "Audit all sites using this bucket" on the network settings
  screen runs the audit for every site with files in one bucket, to
  recover from a bulk delete outside WordPress or a lost bucket.
- Phase 7: when the bucket holds a different file where an attachment's
  file should be, the audit leaves it alone and lists the attachment as
  Missing with a "Restore from backup" button that replaces it only
  after confirmation.
- Phase 7: a notice when the backup bucket's history was reset because
  it was found emptied or replaced.
- Schema (database version 1.9.2, applied automatically): each backup
  run records the backup bucket it used.
- Phase 7: a network-wide Backup section. Name a separate backup
  bucket, how many days to keep archived files (default 30), and an
  optional daily backup hour. Each backup copies new files into the
  backup bucket, and archives replaced or deleted files before removing
  them from the live bucket. All copying happens on DigitalOcean's
  side, never through this server.
- Phase 7: "Back up now", shown when no daily schedule is set, with an
  optional name and note for the backup.
- Phase 7: "Restore from backup" puts one bucket back to how it was when
  any past backup (within the retention period) finished, after showing
  exactly how many files will be put back and removed. It restores the
  bucket only and must be run before restoring the site's own database
  backup for the same point.
- Phase 7: the queue health notice also warns when a daily backup
  schedule is set but no backup has finished in over 26 hours, and when
  the last backup couldn't copy some files.
- Phase 7: Test Connection also checks the backup bucket, and saving
  settings warns right away if the backup bucket can't be reached or is
  one of the live buckets. The backup bucket must be in the same region
  as the live buckets, since DigitalOcean can't copy between regions.
- Phase 7 schema (database version 1.9.1, applied automatically): new
  `network_media_backup_runs` table; backup settings columns; per-file
  `backed_up_at` and `archived_at`.
- Phase 6: a per-site "Audit this site" action checks every offloaded
  attachment's main file against both this server and the bucket.
  Correcting a stale "has a local copy" flag happens silently; an
  attachment whose bucket copy is gone but local file isn't reverts to
  "Not yet pushed" so it can be pushed again; an attachment with
  neither copy anywhere becomes "Missing," listed in its own section
  with a "Remove attachment" action.
- Phase 6: a per-site "Pull media back to server" action — the reverse
  of "Push existing media" — downloads any file verified in the bucket
  but missing from this server, without ever touching the bucket copy.
- Phase 6: a per-site "Regenerate missing derivatives" action restores
  a missing derivative size from a verified bucket copy first, falling
  back to WordPress's own image regeneration only when no verified
  copy exists for that file.
- Phase 6: the per-site "Needs attention" section now also lists an
  attachment whose deletion failed to remove its files from the
  bucket, with its own "Retry delete" action.
- Post-Phase-5: Media Library Grid view cards now show a small colored
  offload-status marker in the top-right corner for at-a-glance status
  scanning.
- Post-Phase-5: added a dry-run-by-default WP-CLI eval-file repair
  script for pending push jobs that were created for sites before
  those sites had a configured bucket.
- Post-Phase-5: added a dry-run-by-default WP-CLI eval-file repair
  script for already-offloaded scaled images whose retained
  `original_image` file needs to be pushed and tracked.
- Post-Phase-5: added a dry-run-by-default WP-CLI eval-file repair
  script for Elementor button/link settings that had already saved
  bucket URLs into `_elementor_data`.
- Post-Phase-5: added a dry-run-by-default WP-CLI eval-file repair
  script for the specific `2025/09/Icon-2.svg` object-key collision
  case.
- Phase 1: plugin scaffold with Composer/PSR-4 autoloading, and the
  four Phase 1 database tables (network settings, site settings,
  media objects, object files), created on network activation.
- Phase 1: Network Admin → Settings → Network Media Offload screen —
  DigitalOcean Spaces connection form (region, access key, secret
  key), Shared bucket vs. Dedicated bucket per site choice with live
  example paths, delivery domain fields, and the "delete from bucket
  on attachment delete" checkbox (setting only — not wired to an
  action yet).
- Phase 1: Test Connection — makes a real call against the configured
  bucket and reports a plain-language pass/fail, without requiring the
  form to be saved first.
- Phase 1: access key and secret key are encrypted at rest
  (`sodium_crypto_secretbox`, dedicated key) and shown only as a
  masked value after the first save.
- Phase 2: a "Push to bucket" row action in the Media Library list —
  uploads an attachment's original and every derivative, verifies each
  one (size and checksum) actually landed correctly, and marks it
  offloaded.
- Phase 2: if a site's retention policy is "remove after verified,"
  local files are deleted only after every file verifies — and the
  attachment keeps displaying correctly afterward (original and named
  sizes are served from the bucket instead).
- Phase 2: deleting a WordPress attachment respects the "also delete
  from the bucket" network setting from Phase 1 — off by default.
- Phase 2: pushing never overwrites a file in the bucket the plugin
  doesn't recognize as its own; pushing the same attachment twice
  skips whatever's already verified instead of re-uploading it.
- Phase 2: a "Push to bucket" Bulk Actions entry in the Media Library
  list, alongside the row action — select several attachments and
  push them in one request. Still synchronous, no queue yet, so a
  very large selection can time out (accepted Phase 2 limit; see
  `plan/07-OPEN-QUESTIONS.md` #18).
- Phase 2: a plain-language offload status column in the Media
  Library list view (Not yet pushed / Offloaded / Failed: *reason*),
  and the same status plus a "Push to bucket" button in the Grid view
  attachment details popup and the single attachment edit screen —
  those last two were previously missing the push button entirely.
  See `plan/07-OPEN-QUESTIONS.md` #19.
- Phase 3: a `network_media_jobs` queue table, a network-wide cron
  dispatcher (checked from whichever site's `wp-cron.php` happens to
  fire, since the queue itself is network-wide, not per-site), and
  automatic enqueueing of every new upload — no manual trigger needed
  for new files to reach "Offloaded" on their own. Retries are
  instant (no backoff delay) up to a configurable attempt limit
  (`network_media_offload_max_attempts`, default 3), after which the
  job gives up and the attachment shows `Failed: <reason>`. Batch
  size per dispatch is also configurable
  (`network_media_offload_batch_size`, default 5). A job whose
  attachment changed since it was created is discarded rather than
  run, and a job left `processing` by a crashed worker is
  automatically reclaimed rather than stuck forever. See
  `plan/07-OPEN-QUESTIONS.md` #21.
- Phase 3: the offload status display now shows `Queued` and
  `Pushing…` as real, observed states while a queued job is waiting
  for or being run by the dispatcher, not just the eventual
  `Offloaded`/`Failed` result.
- Phase 3: a queue-health admin notice for network admins — since
  WordPress's own cron only runs on a real site visit, a genuinely
  low-traffic network could leave queued jobs sitting untouched with
  nothing visibly wrong. If jobs have been waiting past a threshold
  (30 minutes by default, filterable via
  `network_media_offload_stale_queue_minutes`) without being picked
  up, a notice explains why in plain language and points at setting
  up a real server-level cron job instead of relying on visits. See
  `plan/07-OPEN-QUESTIONS.md` #22.
- Phase 4: a per-site "Network Media Offload" screen — a read-only
  "where your files go" summary, retention policy choice (with a
  confirmation dialog the first time it's switched to "remove"),
  an on/off toggle for automatic offloading, and a status summary
  (Local only / Queued / Pushing / Offloaded / Failed) for the site.
- Phase 4: a "Push existing media to bucket" button — shows the real
  un-pushed file count and total size before a confirmation dialog,
  then drives an AJAX progress popup with a working Stop button.
  Closing the popup or the tab doesn't stop the push; reopening the
  screen while one is still running resumes watching it rather than
  starting a second one. Uses the same job queue and dispatcher Phase
  3 already built — no separate bulk-push mechanism. See
  `plan/07-OPEN-QUESTIONS.md` #23.
- Phase 4: a "Needs attention" list of failed attachments with a
  per-file Retry link (the same "Push to bucket" trigger Phase 2
  built) and a "Retry all" button that re-queues every failed
  attachment on the site through the queue rather than pushing them
  synchronously.
- Phase 5: an opt-in network setting, "Remove all plugin data if this
  plugin is deleted" (off by default, one-time confirmation dialog the
  first time it's turned on) — `uninstall.php` only drops this
  plugin's own tables/options if this was explicitly turned on first;
  it never touches anything in the bucket either way. See
  `plan/07-OPEN-QUESTIONS.md` #9.
- Phase 5: the per-site screen's "Where your files go" now also shows
  whether a custom delivery domain is in effect, or the default
  DigitalOcean-provided one — previously only the bucket name was
  shown, leaving no way to know what hostname actually serves the
  site's files. See `plan/07-OPEN-QUESTIONS.md` #26.
- Post-Phase-5: `wp_calculate_image_srcset` is now filtered the same
  way `wp_get_attachment_url`/`image_downsize` already are — WordPress
  core rebuilds every responsive size's URL straight from the local
  uploads path regardless of what those two filters already resolved,
  so the `srcset` attribute on a locally-removed image used to still
  point at files that no longer existed. Verified live: every URL in a
  real image's `srcset` attribute resolved to the bucket, confirmed by
  an actual public fetch.
- Post-Phase-5: worked through the rest of the audit's findings —
  full detail in `plan/07-OPEN-QUESTIONS.md` #30–#31:
  - A "Process queue now" button on the network settings screen —
    runs one dispatch cycle immediately instead of waiting for the
    next automatic check, and reports back how many jobs it actually
    processed.
  - A dismissible notice on a newly created site's dashboard
    explaining that automatic offloading is on, the first time an
    admin sees that site.
  - The Bulk Actions "Push to bucket" action now warns before
    submitting a selection of more than 20 files, pointing at "push
    existing media" as the safer way to push a whole site's backlog.
  - The "push existing media" file-count/size estimate is now cached
    for a few minutes instead of scanning the filesystem on every page
    load, with a "Recalculate" link to force a fresh count.
- Post-Phase-5: a shared review-table-then-progress-popup component
  (`assets/admin-bulk-action-popup.js`, `BatchJobRunner`), adopted by
  every bulk action in the plugin after comparing this plugin's queue
  design against a much larger sibling plugin
  (`plan/10-BUCKET-SYNC-COMPARISON.md`) — see
  `plan/07-OPEN-QUESTIONS.md` #32–#33.
- Post-Phase-5: every pushed file now carries `x-amz-meta-attachment-id`
  and `x-amz-meta-blog-id` in the bucket, so a bucket object can be
  identified without needing this plugin's own database — see
  `plan/07-OPEN-QUESTIONS.md` #34. Applies to new pushes only, not
  backfilled onto anything already uploaded.
- Post-Phase-5: a new durable marker on the WordPress attachment itself
  (`_network_media_offload_location` postmeta) records where its
  original file lives in the bucket, independent of this plugin's own
  tracking tables — backfilled for everything already offloaded.
- Post-Phase-5: a "Filter by offload status" dropdown in the Media
  Library, in both the List view and the Grid view — Not yet pushed /
  Queued / Pushing… / Offloaded / Failed. See
  `plan/07-OPEN-QUESTIONS.md` #35.
- Post-Phase-5: a `has_local_copy` column on every tracked attachment
  (backfilled for everything already offloaded), a "Free local disk
  space" button on the per-site screen, and a matching "Remove local
  copy from server" Bulk Actions entry — both retroactively remove
  local copies retention alone can't reach, since a policy switch only
  ever affects future pushes. See `plan/07-OPEN-QUESTIONS.md` #36.
- Post-Phase-5: a new "Offloaded, local copy intact" status, distinct
  from plain "Offloaded" — shown in the list view, the status filter,
  the Grid popup, and the single edit screen.
- Post-Phase-5: arbitrary `[width, height]` image size requests are
  now resolved through WordPress's own intermediate-size selection and
  served from verified bucket rows once local copies are gone.
- Post-Phase-5: every review/confirmation table shown before a bulk
  action now includes a File type column.

### Changed
- Phase 7: with a backup bucket set, "remove local copy after verified"
  keeps a new file's local copy until the backup has copied it, so no
  file is ever in only one place. The backup then removes it, and "Free
  local disk space" skips files not yet backed up.
- Phase 7: restore only offers backups made with the current backup
  bucket, and none from before that bucket was found emptied.
- Phase 7: saving a live bucket as the backup bucket is refused (backup
  stays off, with the reason shown), and changing the backup bucket
  makes the next backup copy every file into the new one.
- Phase 7: only one request at a time works a backup or a restore, a
  backup won't start during a restore (or the reverse), and an abandoned
  restore no longer holds the scheduled backup off for a day.
- Phase 7: with a backup bucket configured, files from an edited
  attachment's previous version, and files of a deleted attachment
  (with "also delete from the bucket" on), are no longer removed from
  the live bucket right away. They're removed by the next backup, after
  being archived. With no backup bucket set, nothing changes.
- Phase 6: deleting a WordPress attachment with "also delete from the
  bucket" turned on now removes its bucket files through the same
  background job queue every push uses (retrying automatically on
  failure) instead of a single synchronous attempt made during the
  deletion request itself.
- Phase 6: the Media Library "Filter by offload status" dropdown (both
  views) now has a "Missing" option.
- Post-Phase-5: bumped the plugin asset version to `0.1.4` so browsers
  fetch the Grid view status-marker CSS/JS.
- Post-Phase-5: bucket object keys now use WordPress's actual
  attachment-relative upload path as the source of truth, so
  imported/backdated files keep their real uploads directory in the
  bucket instead of being re-bucketed by attachment post date.
- Post-Phase-5: the network settings screen moved from a submenu of
  Network Admin → Settings into its own top-level Network Admin menu
  item; the per-site settings screen moved from its own top-level
  site-admin menu item into a submenu of that site's Media menu.
  Redirects after saving on either screen were updated to match
  (`network/admin.php` and `upload.php` respectively, not
  `network/settings.php` or `admin.php`).
- Post-Phase-5: the offload status shown in the list view column, the
  Grid view popup, and the single attachment edit screen is now a
  colored pill (grey/blue/amber/green/red for not-pushed/queued/
  pushing/offloaded/failed) instead of plain text — one shared
  `OffloadStatusPresenter::pill()` implementation, so all three
  surfaces stay visually consistent.
- Phase 1: removed the separate "endpoint" field from network settings
  — DigitalOcean Spaces endpoints are always derived from the region
  (`https://{region}.digitaloceanspaces.com`), so keeping both let them
  silently disagree. Only region is entered now.
- Phase 2: the "Push to bucket" row action, and the Grid popup/edit
  screen button, are now hidden once an attachment is already
  offloaded — there's nothing left to trigger. The Bulk Actions entry
  stays visible regardless (it applies to a selection, not one
  attachment), but its result notice now reports already-offloaded
  attachments separately from ones it actually pushed. See
  `plan/07-OPEN-QUESTIONS.md` #20.
- Phase 5: `bucket_name`/`delivery_domain` are now recorded per file at
  push time instead of being recomputed from current settings on every
  request — see the URL-pinning fix below for why. Existing rows were
  backfilled once using current settings, matching what they'd always
  effectively shown before this change.
- Post-Phase-5: access key and secret key encryption switched from
  `sodium_crypto_secretbox` to AES-256-GCM via OpenSSL — see
  `plan/07-OPEN-QUESTIONS.md` #29. A one-time migration re-encrypts
  anything already stored under the old scheme; nothing already saved
  needs to be re-entered.
- Post-Phase-5: sites that are archived, marked spam, or otherwise
  disabled (but not fully deleted) no longer appear in the network
  settings dedicated-bucket table.
- Post-Phase-5: a retry that can never succeed (no bucket configured,
  no local file, a genuine collision) now gives up immediately instead
  of burning through the full retry limit first. Every other kind of
  failure still retries exactly as before.
- Post-Phase-5: "push existing media" and "retry all" now open a
  review table (every candidate, pre-checked, uncheck to skip) before
  starting, instead of going straight from a confirm() dialog into the
  queue.
- Post-Phase-5: the Media Library "Push to bucket" Bulk Actions entry
  no longer pushes the selection synchronously in one request — it now
  enqueues it through the real background queue behind the same
  review-table-then-progress-popup as the other bulk actions, removing
  the timeout risk on a large selection instead of just warning about
  it (the old 20-file warning threshold and its confirm() dialog are
  gone).
- Post-Phase-5: "Process queue now" no longer runs one batch and
  redirects with a count — it opens a progress popup that keeps
  running the dispatcher until the network-wide queue is empty or the
  admin stops it.
- Post-Phase-5: the Media Library bulk-action popup script is no
  longer hardcoded to a single action — every bulk action that opens
  the shared popup now contributes its own config via a
  `network_media_offload_bulk_actions` filter, collected once in
  `Plugin::registerBulkActionsScript()`, so a second bulk action
  didn't mean a second near-identical script.
- Post-Phase-5: the "still on disk" note on a failed local-copy
  removal is no longer driven purely by a stored flag that nothing
  ever cleared — it's now gated on the same live-reconciled
  `has_local_copy` value as the new "local copy intact" status, so a
  file removed by anything other than this plugin retrying can't keep
  being reported as still there.
- Post-Phase-5: `LocalCleanupService` (the "Free local disk space"
  button and the "Remove local copy from server" Bulk Actions entry)
  now creates real `remove_local_copy` jobs in the same
  `network_media_jobs` queue every other bulk action already uses,
  run by `JobDispatcher`/`LocalCopyRemover`, instead of its own
  separate transient-tracked chunk loop — a DRY fix that also closes a
  real gap: a cleanup run now keeps advancing via the network-wide cron
  dispatcher even if the browser tab that started it is closed, the
  same as every other bulk action here. See
  `plan/07-OPEN-QUESTIONS.md` #36.
- Post-Phase-5: both Bulk Actions entries ("Push to bucket" and
  "Remove local copy from server") now also appear in the Media
  Library Grid view's "Bulk Select" toolbar, not just the List view
  dropdown — Grid view's bulk toolbar is JS-only with no PHP filter,
  so `assets/admin-media-grid-bulk-actions.js` adds a button per
  action there. The shared popup engine (`NMOBulkPopup`) gained a new
  `openForIds()` method so both trigger surfaces call the same
  function instead of duplicating the "resolve candidates, then open
  the review popup" logic. See `plan/07-OPEN-QUESTIONS.md` #37.

### Fixed
- Phase 7: a backup no longer copies a live file that doesn't match its
  record into the backup, where it would have replaced a good copy.
- Phase 7: a restore no longer overwrites a different file already at a
  file's location.
- Phase 7: with backup off, deleting a file from the bucket first
  checks the object there is that file, and leaves anything else alone.
- Phase 7: a replaced or deleted file already gone from the bucket no
  longer fails on every backup forever. It is recorded from its backup
  copy if one exists, or marked missing.
- Phase 7: an attachment the audit marks Missing because one size is
  lost keeps serving its original and every other size from the
  bucket. Only "original lost" offers "Remove attachment".
- Phase 7: a file gone from the bucket but still on this server is
  uploaded again on its own by the audit, instead of resetting the
  whole attachment to "Local only".
- Phase 7: archiving checks the live object before copying and again
  before deleting, so a different file put at the key is never deleted
  or copied into the archive, and such a row no longer fails every
  backup.
- Phase 7: a backup bucket found emptied only hides that bucket's
  restore points. Restore points from before database version 1.9.2
  are offered again when backup was off during the upgrade.
- Phase 7: "Push existing media" no longer counts or pushes Missing
  attachments. A push could only fail for them (no local file) or
  collide (a different file at the key), which would have replaced the
  Missing finding and its "Restore from backup" button with Failed.
  Found by the browser test.
- Phase 6: a misnamed or deleted bucket no longer makes the audit mark
  every file Missing. The audit now changes nothing and retries.
- Phase 7, from an independent review before release: a backup could
  remove a file from the live bucket while trusting an archive copy
  that no longer existed; two versions of one file archived on the same
  day could overwrite each other; and a file sharing its bucket path
  with a newer one could be deleted or overwritten by a backup or
  restore. Backups now check the archive copy first, archive copies
  are stored per file, and a path still in use by another file is left
  alone. Failed backup copies are now logged with the reason.
- Saving a blank delivery domain now stores "none" instead of an empty
  value. No visible change; found while making sure a blank backup
  schedule can't be saved as midnight.
- "Process queue now": pressing Stop now shows its own explanation
  ("Stopped watching. Any jobs already processed stay processed")
  instead of a bare "Stopped."
- Phase 6: the "Push to bucket" row action, Grid popup button, and
  single edit screen button were still shown for an attachment marked
  "Missing" — clicking any of them always failed harmlessly ("no local
  file to push"), since a Missing attachment has nothing local either,
  but showing an action that can never succeed next to that status was
  confusing. Now hidden for "Missing" the same way it already was for
  "Offloaded."
- Phase 6: a job left over from before an attachment was deleted (most
  commonly: auto-queued on upload, never consumed because the file was
  pushed manually first) could run afterward and silently overwrite the
  attachment's "deleted" status back to "failed," turning its "Needs
  attention" row into a dead link (a push action for a post that no
  longer exists) instead of the correct "Retry delete." Any job still
  pending for an attachment is now cancelled the moment it's deleted.
- Phase 6: a "Retry delete" that eventually succeeded didn't clear the
  note from its earlier failed attempt, so a fully-resolved deletion
  kept showing in "Needs attention" forever.
- Post-Phase-5: Elementor Pro's Custom Fonts feature prints its
  `@font-face` CSS as one inline stylesheet
  (`elementor-pro-custom-fonts-inline-css`) built once when a font is
  saved, rather than calling `wp_get_attachment_url()` again on every
  render — so once local retention removed a font file, the URL
  filters already in place never got a chance to run and the browser
  404'd on the stale local path. Now rewritten the same way other
  embedded `/wp-content/uploads/` links already are, via the existing
  "Rewrite embedded uploads links" setting. Also closes a related gap
  in that same rewriter: an unquoted CSS `url(...)` reference (no
  surrounding quotes) was not matched before this fix, only quoted or
  whitespace/HTML-delimited ones.
- Post-Phase-5: a direct request for an original or derivative file's
  raw `/wp-content/uploads/...` URL — one that never passes through any
  of this plugin's render-time filters at all, such as a link already
  sent in an old email — now redirects (302) to the verified bucket
  copy once WordPress's own routing has already determined the local
  file is a 404, instead of just showing that 404. On an Apache
  Multisite install, this also needs a one-line `.htaccess` addition —
  WordPress core's own standard Multisite rewrite rule for
  `wp-content`/`wp-admin`/`wp-includes` never reaches `index.php` for a
  path that doesn't physically exist, so the redirect above can't run
  without it. See `.htaccess-example` in the plugin root and
  `plan/07-OPEN-QUESTIONS.md` #52.
- Post-Phase-5: dedicated-mode Test Connection now falls back to saved
  per-site bucket names when the AJAX request does not include the
  dedicated bucket table, instead of treating the missing POST key as
  an empty bucket list.
- Post-Phase-5: dedicated-bucket sites without an assigned bucket no
  longer show site-level offload UI or enqueue upload jobs, and Test
  Connection now checks every configured dedicated bucket instead of
  only the first one.
- Post-Phase-5: scaled images now include WordPress's retained
  `original_image` file in the pushed and verified file set, so the
  Media Library "Original image" link has a bucket object after local
  retention.
- Post-Phase-5: embedded uploads URL rewriting no longer runs in
  admin, AJAX, REST, or Elementor editor/preview contexts, preventing
  bucket URLs from being saved back into editor data.
- Post-Phase-5: direct `/wp-content/uploads/` URLs embedded in post
  content, text widgets, Elementor-rendered content, and escaped inline
  JS/JSON strings are rewritten at render time when the exact media
  file is verified offloaded and the local copy is gone; site admins
  can disable this broad content rewrite with a per-site setting.
- Post-Phase-5: Elementor Icon and Icon Box widgets can render
  uploaded SVG icons after retention removes the local file; the
  resolver now supplies Elementor's inline SVG metadata from the
  verified offloaded object.
- Post-Phase-5: the shared bulk-action popup no longer shows an
  empty third footer button in the review step, and terminal progress
  states now show a single Close action instead of leaving Stop visible
  after the task is already complete.
- Post-Phase-5: bumped the plugin asset version so browsers fetch the
  updated admin popup JavaScript/CSS for the new confirmation-table
  "File type" column instead of reusing stale `0.1.0` assets.
- Phase 1: the network settings "Save Changes" button silently
  redirected to the Network Dashboard without saving anything —
  WordPress's own `network/edit.php` reads the target action from the
  URL query string, not the POST body, so the form was never actually
  reaching the save handler.
- Phase 2: uploaded files were not actually viewable on the public web
  — DigitalOcean Spaces defaults new objects to private, and nothing
  set them to public-read on upload, silently defeating the point of
  serving media from the bucket at all.
- Phase 2: pushing an attachment that was already offloaded silently
  reported "Pushed and verified N file(s)" even though nothing was
  re-uploaded — `PushAttachmentService` now recognizes an
  already-offloaded attachment up front and reports that plainly
  instead, rather than re-running the whole push flow just to
  rediscover everything was already verified.
- Phase 3: found during real end-to-end testing of the new queue —
  the status display got stuck showing "Pushing…" forever when a
  queued push failed, because several of `PushAttachmentService`'s
  earlier validation failures (site disabled, not configured, no
  local file) never updated the object's status at all, only the
  one file-level failure path did. The dispatcher now resolves the
  object's status on every failure path, not just that one.
- Phase 4: found during real end-to-end testing of the per-site status
  summary — a `deleted_locally` tracking row (kept forever for a
  WordPress attachment that's since been deleted, per
  `04-UPLOAD-AND-QUEUE-FLOW.md` §6) was being counted against the
  site's *current* attachment total, undercounting "Local only" by
  one for every deleted attachment on the site. Fixed to exclude rows
  that no longer correspond to an existing post.
- Phase 5: found via real fault-injection testing against the live
  bucket — several real bugs, none caught by any earlier phase because
  nothing before Phase 5 forced the specific condition that exposed
  them. Full detail in `plan/07-OPEN-QUESTIONS.md` #24; summarized here:
  - `PushAttachmentService`'s two `head()` calls had no try/catch (one
    predates Phase 5 entirely, from the original Phase 2 code) — a
    real credential or connection failure crashed the whole request
    with a fatal error instead of failing that one push gracefully.
    Both are now guarded.
  - A previous attempt that uploaded successfully and then crashed
    before recording it looked like a permanent collision with itself
    on retry. Now recovered as verified when the content actually
    matches; still correctly rejected as a collision when it doesn't
    (verified live against the real bucket both ways).
  - `current_revision` was never incremented anywhere, so the
    stale-job protection Phase 3 built could never actually fire.
    Wired to WordPress's own attachment-metadata-update event, with a
    request-scoped guard so a single new upload's own internal
    metadata writes aren't mistaken for a later edit (this exact
    mistake was caught live before shipping it).
  - Changing bucket mode, bucket name, or delivery domain after a file
    was offloaded and its local copy removed could silently point that
    file's URL at the wrong place. Fixed by pinning the bucket/domain
    actually used to each file at push time instead of recomputing it
    from current settings.
  - Switching retention back to "keep permanently" after files were
    already removed broke image display for them (falling through to
    a local file that no longer existed). Fixed by checking whether
    the local file is actually still there, not the current setting.
  - A leftover auto-enqueued job for an attachment already pushed
    manually could get claimed later and silently turn that real
    success into a false failure. The dispatcher now checks whether
    the object is already offloaded before touching its status.
  - Turning off "automatic offloading" for a site silently blocked
    every *manual* push too (the button, Bulk Actions, Retry, "push
    existing media") — contradicting what that setting is documented
    to do. The automatic-only check now lives only where new uploads
    are enqueued, not in the shared push method every trigger calls.
  - A failed local file deletion after successful verification was
    completely invisible — `wp_delete_file()` doesn't report failure.
    Now detected and shown as "Offloaded (local copy could not be
    removed — still on disk)" instead of silently leaving the "remove
    after verified" promise unfulfilled with no sign anything was
    wrong.
- Post-Phase-5: found via a blind code audit (code only, no plan
  document given) and fixed live against real infrastructure:
  - Non-image attachments (PDFs, and anything else WordPress generates
    preview thumbnails for) never had their thumbnail URL resolved to
    the bucket — only real images did, because the filter handling
    named image sizes was incorrectly gated on the attachment being a
    real image, when WordPress applies that filter, and stores those
    previews, the same way regardless of mime type.
  - Editing an attachment (which moves it to a new revision) never
    cleaned up the previous revision's files from the bucket, and
    deleting the attachment outright afterward still didn't catch
    them, since that cleanup only ever looked at the current revision
    too. Both now cover every revision, grouped by each file's own
    bucket at the time it was pushed.
  - Deleting a site from the network left every job still queued for
    it erroring forever against a site that no longer exists. A new
    listener now cancels that site's queued work and removes this
    plugin's own tracking rows for it the moment the site is deleted —
    never touching that site's bucket files, same as every other
    destructive action in this plugin defaulting to off.
  - The "also delete from the bucket" setting's help text said, in the
    same breath, that turning it on both "permanently deletes it from
    the bucket too, network-wide, with no undo" and that "the hook
    that actually performs the remote delete is wired up in a later
    phase" — the second half was true in Phase 1 and never removed
    once Phase 2 actually wired it up, contradicting the real warning
    right above it.
- Post-Phase-5: a large or slow upload had no bound on how long it
  could tie up a cron batch slot — the SDK's own connect/request
  timeouts were left unconfigured. Now set to 10s / 60s respectively.
  The retention confirmation dialog also now names the specific kinds
  of tools (backup plugins, malware scanners, image editors) that stop
  working on a file once its local copy is removed, rather than
  leaving that failure mode undocumented.
- Post-Phase-5: a full-codebase blind audit (run by a reviewer with no
  prior context on this project) found and fixed 8 real correctness
  gaps and 7 DRY violations — full detail in
  `plan/07-OPEN-QUESTIONS.md` #38. Most notably: `AttachmentEditedSubscriber`
  could flip a correctly-offloaded attachment (whose local copy
  retention had already removed) to a permanent, unrecoverable
  `Failed` state on any incidental metadata write, not just a genuine
  edit — now checks a local file actually exists before re-queuing
  anything (Safety Rule 11). `network_media_network_settings` had no
  uniqueness constraint and was written with a non-atomic
  look-then-insert-or-update — two near-simultaneous first-time saves
  could create two rows; now backed by a real `UNIQUE KEY` (DB version
  1.7.0) and an atomic upsert, the same fix applied to
  `SiteSettingsRepository`'s per-site row and (as a new
  `MediaJobRepository` behavior) duplicate job creation for the same
  attachment/revision/job-type. `Secrets`' first-use encryption key
  generation had a similar narrow race, now closed the same way
  (`add_network_option`'s built-in "only if absent" semantics). The
  network-settings object-key live preview now uses the same fixed
  relative-path format as the real generator.
- Post-Phase-5: a follow-up independent audit (`plan/11-AUDIT-2026-09-18.md`)
  found `NewAttachmentSubscriber` had the exact same missing-local-file
  bug `AttachmentEditedSubscriber` was already fixed for above, just
  never applied to this sibling class — `add_attachment` fires as soon
  as the post row exists, not necessarily after the binary file lands
  on disk (deferred importers, remote-URL imports, some page-builder
  upload flows), and enqueuing a push job before that flipped a
  perfectly fine, still-arriving upload to a permanent, unretryable
  `Failed`. Fixed with the same precondition check, still tracking the
  attachment (so a later edit, once the file exists, correctly picks
  it up) without ever queuing a doomed job. A one-off
  `scripts/repair-no-local-file-failures.php` re-queues any attachment
  already stuck in that exact broken state whose file has since
  arrived.
- Post-Phase-5: the same audit found a real race in
  `JobDispatcher`: `reclaimStaleLocks()` resets a job stuck
  `processing` past 15 minutes back to `pending` purely on elapsed
  time, with nothing stopping a second worker from then claiming and
  finishing it while the first, slow worker is still actually running.
  If the first worker's own push then finishes — successfully — after
  the second worker's, its final `markFailed()` call used to
  unconditionally overwrite the object's already-correct `offloaded`
  status back to `failed`, with no bucket-side problem at all. Fixed
  two ways: `MediaJobRepository::markDone()`/`markFailed()` now only
  apply if the caller still holds the job's current `lock_token`
  (a no-op otherwise, rather than overwriting whatever the worker that
  actually still owns the row already recorded), and `JobDispatcher`
  re-checks the object's live status — both immediately before
  starting a push and again immediately before recording a failure —
  instead of trusting a copy read earlier that a long push may have
  outlived.
