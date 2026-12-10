# Open Questions

The running list of decisions made during implementation. Each entry
records the question, the decision, the reason, and where it's
implemented or documented. Git history keeps the earlier deliberation.
Entry numbers are permanent; other files cite them as `#N`.

## Open

Nothing open.

## Resolved

**65. Files added by "push again" stayed on disk when the main file
was already gone.** Found 2026-12-10 on live (Motify 9708, 9543,
10201). After "push again" uploaded their 17 kept originals,
`has_local_copy` stayed 0 because the edited main file was already
removed, and `BackupSweepService::queueHeldLocalRemovals()` skipped
objects with `hasLocalCopy === false`. With backup off, the top-up
push left removal to "the usual cleanup", which also only looks at
attachments whose main file is on disk. Handled by hand on live first
(manual backup run, then `LocalCopyRemover::remove()`; all 17 verified
and removed).

*Fixed in 0.2.6:* the sweep skips an attachment only when
`AttachmentFiles::localFiles()` finds nothing on disk, not on
`has_local_copy` alone (`has_local_copy` keeps meaning "the main file
is on disk"). With backup off and `remove_after_verified`, the top-up
push calls `LocalCopyRemover` right away, as a first push removes its
files. Both delete only files matching their verified copy.

*Not covered, by design:* on a site set to keep local copies, push
again leaves the files, and "Free local disk space" lists only
attachments whose main file is on disk; widening that list means
checking every offloaded attachment's files on each settings page
load.

*Tests:* `tests/Integration/kept-originals-cleanup.php` (both paths,
on throwaway tables; fails 3 checks on 0.2.5).

**62. Bucket URLs end up stored in content.** After pulling all media
back on live, 321 distinct bucket URLs were still saved in post
content and Elementor data (Ditto, OnRamp, Motify) and Broken Link
Checker tables, and had to be rewritten with `wp search-replace` per
bucket. The editors store what `wp_get_attachment_url()` returns while
a file is offloaded: the bucket URL. Content then depends on the bucket
even after the files are local again.

*Considered:* returning local upload URLs in editor and REST contexts
(Elementor editor, block editor, media modal) so saved content always
holds local URLs, with the render-time rewrite
(`rewriteEmbeddedUploadUrls`) mapping them to the bucket.

*Decided (2026-12-10): not implementing.* Changing which URL the editors
receive touches every editor and REST path, and the regressions it
could cause in Elementor and the block editor are hard to predict.
Stored bucket URLs are handled when leaving the buckets instead:
`scripts/stop-using-buckets.php` (#63) rewrites them after verifying
every file is back on the server.


**59. Network deactivation left the plugin's cron events on every
site.** Found 2026-12-10 when the plugin was network-deactivated on
live: all 6 sites still had `network_media_offload_dispatch_queue`,
`network_media_offload_backup_sweep` and
`network_media_offload_owner_check`. `Plugin::boot()` scheduled them in
whichever site's cron ran, so each site held its own copies, and
`onDeactivate()` only cleared the current site. They were deleted by
hand per site.

*Fixed (0.2.5):* `boot()` schedules the three events on the main site
only (all three jobs are network-wide), and any other site that still
has copies clears them on its next request. `onDeactivate()` and
`uninstall.php` both call `Plugin::clearScheduledEventsOnAllSites()`.
This relies on the main site's cron running; on live the Cloudways cron
runs it every 5 minutes. Tests: `tests/Integration/cron-network.php`
(a temporary subsite with old copies clears them on boot, the main site
keeps its own, deactivation clears both) and `UninstallTest`.

**61. Uninstall left things outside the plugin's own storage.** Found
2026-12-10 when all plugin data was removed from live: cron events on
every site; data removal could only be chosen on the settings screen,
which is gone once the plugin is deactivated (live needed a direct
database edit); and a few leftovers nothing documented.

*Fixed (0.2.5):* uninstall always clears cron events on every site,
even with data removal off (they aren't data). Data removal can also be
chosen with `define('NETWORK_MEDIA_OFFLOAD_REMOVE_DATA_ON_UNINSTALL',
true);` in wp-config.php, which works after deactivation. README
"Deleting this plugin" lists what stays by design: the `.htaccess`
rule from `.htaccess-example` (#52), each bucket's ownership marker
and the backup bucket's copies (uninstall can't reach buckets), and
`_elementor_inline_svg` meta, which is Elementor's own valid cache.
Tests: `UninstallTest` (cron cleared on every site with the setting
off; the constant removes data with the setting off).

**63. There was no supported way to stop offloading.** Leaving the
buckets on live (2026-12-09/10) took, by hand: offloading off and keep
local files per site, "Pull media back" per site, a checksum check of
every file, `search-replace` of stored bucket URLs (#62), Elementor CSS
and cache flushes, deactivation, cron cleanup (#59) and uninstall with
the opt-in forced (#61).

*Fixed (0.2.5):* `scripts/stop-using-buckets.php`, dry run by default,
does those steps in order with `execute`: settings, pull, verify every
verified file by size and MD5 (and stops before touching any URL if
one is missing or different), rewrite stored bucket URLs (plain and
JSON-escaped, prefixes taken from the current files of offloaded
attachments only, the plugin's tables and `guid` skipped), Elementor
CSS and caches. Deactivation and data removal (#61) are printed as the
next steps rather than done, since they're a separate decision. Its
`search-replace` and Elementor calls run inside the same WP-CLI process
(a launched process fails on Windows when PHP's path has a space).
Test: `tests/Integration/stop-using-buckets.php` (a dry run changes
nothing; `execute` pulls the file back with the verified bytes and
rewrites plain and escaped URLs, the plugin's records untouched).

**64. After an edit was pushed, the pre-edit files left the live bucket,
so "Restore original image" couldn't work once local copies were
gone.** Found while fixing #58, then seen live: three edited images on
gomotify.com (9708, 9543, 10201) had their pre-edit originals only on
the server, 17 files the plugin never pushed, and they were nearly
deleted as orphans on 2026-12-10.

*Fixed (0.2.5):*
- `AttachmentFiles` lists the files WordPress keeps in
  `_wp_attachment_backup_sizes` (via
  `AttachmentRelativePath::backupSizeFiles()`), so they are pushed,
  verified and cleaned up with the attachment.
- `cleanupSupersededRevisions()` moves previous-revision files that
  WordPress still references into the current revision
  (`MediaObjectFileRepository::moveToRevision()`) instead of removing
  them, so a restore is served from the bucket without a push.
- Pushing an offloaded attachment pushes the local files that have no
  verified row at its current revision (`AttachmentFiles::localFiles()`,
  which also lists files when the main file is gone) without a new
  revision; a failure there never marks the attachment failed.
  `MediaObject::canBePushed()` offers the push when a cleanup kept
  files (#60's note), which its message already asked for.
- `LocalCopyRemover` also uses `localFiles()`, so kept originals are
  removed once verified even when the edited main file is already
  gone; #60's check still decides what may be deleted.

Tests: `AttachmentFilesTest`, `MediaObjectTest`, and
`tests/Integration/edit-offloaded-image.php` (the originals stay in the
bucket after an edit; pushing again adds a never-pushed file and clears
the note; `wp_restore_image()` with no local copies serves the original
and its thumbnail from the bucket).

**58. An image edited in WordPress's image editor was never recorded
as a new revision.** Found 2026-12-10 while pulling all media back to
live: gomotify.com attachment 10304 named an edited file
(`...-e1793308892421.jpg`) that existed nowhere; its rows were the
pre-edit files at revision 1.

*Cause:* `wp_save_image()` writes the edited file and updates
`_wp_attached_file` first, then calls `wp_update_attachment_metadata()`.
`AttachmentEditedSubscriber` runs inside that filter, before the save,
and asked `AttachmentFiles::forAttachment()` about the stored metadata,
which still named the pre-edit original. On a "remove after verified"
site that file was gone, so it saw no local files and returned without
bumping the revision. The edited files stayed only on the server until
a cleanup deleted them (#60).

*Fixed (0.2.4):* `forAttachment()` takes the metadata being saved, and
the subscriber passes it, so an edit is bumped and queued whenever its
new files are on disk. Tests: `AttachmentFilesTest` (incoming metadata
used; an unsafe incoming path falls back) and
`tests/Integration/edit-offloaded-image.php`, which pushes an image,
removes its local copy, edits it in `wp_save_image()`'s order and checks
the edit is pushed and verified as revision 2. Against 0.2.3 the same
test fails exactly as live did (revision 1, no push, files deleted).
Restoring after an edit was fixed in 0.2.5 (#64).

**60. Local cleanup deleted files it never verified.**
`LocalCopyRemover` deleted every file the attachment's metadata listed
once the object was offloaded (and backed up). It never checked that a
file had a verified row or matched it. This lost #58's edited image
and would have lost #57's re-uploaded PDF. It covers "remove after
verified", the backup sweep's queued removal, "Free local disk space"
and the Media Library bulk action.

*Fixed (0.2.4):* a file is deleted only when the current revision has a
`verified` row for its path with a checksum, and the file's size and
MD5 match that row (`LocalCopyRemover::matchesVerifiedCopy()`). Any
other file is kept; the job still succeeds (retrying can't change it),
`has_local_copy` stays true if the original was kept, and the record
notes how many files were kept and to push again. This is the check #57
considered and deferred. Tests: `LocalCopyRemoverTest` (no row, an
unverified row, no checksum, a size or MD5 mismatch and an unreadable
file are all kept) and the integration test above (an unpushed file
listed in the metadata and a file with changed bytes are kept, the
verified ones deleted).

**1. Deleting an attachment with a verified remote copy.** Decided: a
network setting, `delete_remote_on_attachment_delete`, default off, with
a one-time confirmation when it's turned on. Off: the bucket files stay
and the plugin's rows are kept as `deleted_locally`; there is no built-in
tool to clean those bucket files up later. On: the bucket files are
removed by a queued `delete_remote_files` job (#46), archived first when
a backup bucket is configured (#53). See `04-UPLOAD-AND-QUEUE-FLOW.md`
§6, `05-ADMIN-UI.md` §2.

**2. Credentials vs. buckets.** Decided: one DigitalOcean account, one
credential set network-wide. Shared mode = one bucket, per-site
folders. Dedicated mode = one bucket per site, same account. See
`03-MULTISITE-AND-STORAGE.md`.

**3. Site admin pause toggle.** Confirmed: kept, per-site, as
described in `03-MULTISITE-AND-STORAGE.md` and `05-ADMIN-UI.md`. It
pauses automatic offloading of new uploads only, not manual pushes
(#24).

**4. Per-site menu naming.** Decided: "Network Media Offload," used
consistently for both the network-level and per-site screens.

**5. Background processing model.** Decided: the "push existing media"
flow is driven by AJAX while its popup is open, but it must survive the
popup or tab being closed and resume on reopen. Only an explicit Stop
cancels remaining work. Implemented by keeping the job queue and the
network-wide cron dispatcher as the persistence layer, with the AJAX
loop as a faster way to drive the same queue. See
`04-UPLOAD-AND-QUEUE-FLOW.md` §3.

**6. Delivery domain.** Defaults to the DigitalOcean-provided domain for
each bucket, overridable with a custom domain per bucket (shared, or
per site in dedicated mode). Since #24, the bucket name and delivery
domain are pinned on each file row at push time, so a changed domain
applies to files pushed afterward; already-offloaded files keep the
domain they were pushed with. See `03-MULTISITE-AND-STORAGE.md` §5.

**7. S3-compatible client library for DigitalOcean Spaces.** Decided:
`aws/aws-sdk-php` (official AWS SDK, used against DO Spaces via
endpoint override). Handles SigV4 signing and retries instead of the
plugin owning that code. Wrapped by `Storage\SpacesClient`.

**8. Encryption approach for stored credentials (Safety Rule 9).**
Decided: a dedicated random key, generated once with `random_bytes()`
and stored as a network option (`Secrets::KEY_OPTION`), not derived from
`wp_salt()`, so decryption keeps working if WordPress salts are rotated
or the site is migrated without its `wp-config.php`. The cipher was
originally sodium `secretbox`; it is now AES-256-GCM via OpenSSL (#29).
After the first save, the settings screen shows only a masked value
(e.g. `••••ab12`) with a "Replace" action; the plaintext is never
redisplayed. Confirmed as not an exception to rule 9.

**9. Uninstall behavior.** Decided directly: an opt-in network setting,
**"Remove all plugin data if this plugin is deleted,"** off by default,
with the same confirm-before-enabling pattern as #1 (`02-SAFETY.md` rule
8). `uninstall.php` checks it before dropping anything, then drops the
plugin's own tables, options and saved run progress. It never touches
the bucket. Deactivation does nothing: wiping offload records on a
routine deactivate would contradict rule 8.

**10. Which bucket "Test Connection" checks in dedicated mode.** Every
non-empty dedicated bucket submitted from the network settings table,
or every stored dedicated bucket when the request has no submitted
values. The test passes only if all of them pass; failures name the
bucket(s). One test of only the first bucket was misleading on a
network with many sites.

The AJAX controller passes `null` when the `dedicated_bucket` POST key is
absent and an array when it's present. `null` means "use the saved
per-site buckets"; an empty array means "the form has no bucket names."
Treating both as `[]` produced a false "Enter at least one site's bucket
name first" error on saved dedicated-bucket networks.

**11. Separate "endpoint" field, alongside "region."** Removed in Phase
1: for DigitalOcean Spaces the endpoint is always
`https://{region}.digitaloceanspaces.com`, so two independent fields
could silently disagree. Only `region` is stored; the endpoint is
computed from it (`Storage\SpacesEndpoint`). See
`01-ARCHITECTURE-AND-DATA.md` §3 and `05-ADMIN-UI.md` §2.

**12. Serving files from the bucket once local copies are removed.**
Found while scoping Phase 2: removing local files without rewriting
WordPress's attachment URLs would break images the moment retention ran.
Decided: Phase 2 builds both together (the deletion mechanic and the
URL filters). See `06-ROADMAP.md` Phase 2.

**13. Date folders in the object key.** WordPress's stored relative path
(`_wp_attached_file`) is the source of truth for the object key. Keys
were first derived from the attachment's `post_date`, which caused a
real collision: an October attachment stored at `2025/09/Icon-2.svg` was
pushed to `2025/10/Icon-2.svg`, a key another file already used.
`ObjectKeyGenerator::generate()` now builds the fixed key directly from
bucket mode, blog ID and the relative path (`sites/{blog_id}/uploads/...`
shared, `uploads/...` dedicated). There are no stored prefix-pattern
settings. Already-offloaded files keep their stored object keys, so no
migration was needed.

**14. Checksum algorithm.** Decided: MD5. DigitalOcean Spaces (like S3)
returns an ETag equal to the MD5 hex digest for a single-part upload,
so comparing the local file's MD5 with the ETag verifies content, not
just presence and size, with no extra round-trip. This only holds for
single-part uploads, which is why multipart is not used (#30).

**15. Where the manual "Push this file" trigger lives.** Decided: a
"Push to bucket" row action in the Media Library list table. The Grid
popup and edit screen got the same button in #19.

**16. How much of "serving from the bucket" Phase 2 covers.** Decided
for Phase 2: `wp_get_attachment_url` and `image_downsize` for `'full'`
or a named registered size. Both gaps it left were closed later:
`wp_calculate_image_srcset` is now filtered
(`AttachmentUrlResolver::filterSrcset()`), and arbitrary
`[width, height]` sizes are handled by #39.

**17. Object ACL on upload.** DigitalOcean Spaces makes new objects
private by default, so the first live push produced URLs nobody could
fetch. Fixed: `SpacesClient::put()` sets `'ACL' => 'public-read'`.
Verification by API call alone (`head()`) can't catch this class of bug;
only an unauthenticated public fetch can.

**18. Where the Media Library "bulk push" belongs.** Added to Phase 2 as
WordPress's native Bulk Actions entry, looping
`PushAttachmentService::push()` synchronously in one request. That
risked timing out on a large selection, so it was documented as a
convenience for small-to-medium selections, not a substitute for Phase
4's "push existing media." Superseded by #33: the entry now enqueues
through the queue via `BulkPushService`, which removes the timeout risk.
See `06-ROADMAP.md` Phase 2.

**19. Splitting status display from status automation.** Requested
directly: show offload status in the list view, the Grid popup and the
single edit screen, with "Push to bucket" on the last two. Decided: the
*display* of `network_media_objects.status` moved to Phase 2, since the
column was already populated; Phase 3 kept the *automation* (the queue
producing `queued`/`pushing` as real observable states). The Grid popup
and edit screen share `attachment_fields_to_edit`, so it's one
implementation. See `06-ROADMAP.md` Phase 2/3 and `05-ADMIN-UI.md` §4.

**20. "Push to bucket" for an already-offloaded attachment.** It used to
re-run the push and report "Pushed and verified N file(s)" as if it had
done something. Decided, two changes: `PushAttachmentService::push()`
checks the stored status first and returns a distinct "already
offloaded, nothing to push" result (`PushResult::alreadyOffloaded()`),
so direct and bulk triggers are safe too; and the per-attachment buttons
are hidden once an attachment is offloaded. The Bulk Actions entry
can't be hidden per attachment, so it counts "already offloaded"
separately from pushed and failed. See `05-ADMIN-UI.md` §4.

**21. Queue tuning numbers.** Decided directly:
- **Cron interval**: 5 minutes (custom `cron_schedules` entry).
- **Retries are instant**: a failed job is eligible again immediately,
  no backoff delay.
- **Max attempts**: `network_media_offload_max_attempts` filter, default
  **3**. After that the job is `failed` and the attachment shows
  `Failed: <reason>`. Errors no retry can fix give up on the first
  attempt (#30).
- **Batch size per dispatch**: `network_media_offload_batch_size`
  filter, default **5**. A filter rather than a setting, because Phase
  3 had no admin screen to put it on.
- **No separate persisted `verifying` state.** `PushAttachmentService`
  uploads and verifies each file inline, with no natural point to
  record the difference. Phase 3 only added `queued` and `pushing` as
  observable states.

**22. WordPress cron only fires on a site visit.** A quiet network can
leave queued jobs untouched indefinitely. Options weighed: a real
server crontab hitting `wp-cron.php`, an external ping service, or an
admin notice. Decided directly: the notice only. If pending jobs sit
unclaimed past 30 minutes (`network_media_offload_stale_queue_minutes`
filter), `QueueHealthNotice` shows network admins (gated on
`manage_network_options`) a plain-language explanation that points at
the real-cron fix. It makes the condition visible; it doesn't make
pushing reliable on a quiet site. "Process queue now" (#30) was added
later for a same-visit nudge. See `05-ADMIN-UI.md` §6.

**23. Phase 4 implementation decisions.**
- **Capability for the per-site screen**: `manage_options`, the
  standard capability for a site's own Administrator. Covers the screen,
  saving its settings, starting/stopping a push, and Retry all.
- **How Stop and progress know which jobs belong to this push**: no new
  table or column (`01-ARCHITECTURE-AND-DATA.md` §4 rules out an
  Operation table). The confirmed attachment-ID list is saved per site
  and cleared when the batch finishes or is stopped. It is now a
  `RunState` entry (a network option with an expiry, so a cache flush
  can't lose it); it was a transient originally. The AJAX loop just
  drives the same `JobDispatcher` cron uses; only progress and Stop
  read the saved list.
- **"Retry all" re-enqueues through the queue**: it creates fresh
  `pending` jobs for every failed attachment on the site rather than
  pushing synchronously. A single file's Retry is the existing "Push to
  bucket" trigger.

**24. Real bugs found during Phase 5 live hardening.** Each needed a
real-world condition earlier phases never forced (real buckets, a real
credential failure, a crash then retry, a read-only file).

- **Unguarded `head()` calls could crash the request.** A credential
  failure threw an uncaught `S3Exception`. Both `head()` calls in
  `PushAttachmentService::pushOneFile()` now fail the push cleanly
  (`connection_failed` / `verification_connection_failed`).
- **A crashed-but-successful upload looked like a permanent
  collision** on retry, breaking Safety Rule 6. An existing object at
  the key is now a collision only if its size and checksum don't match
  this push (Safety Rules 4/5); a match is recorded as verified.
- **`current_revision` was never incremented**, so
  `JobDispatcher::isStale()` could never fire. Added
  `AttachmentEditedSubscriber` on `wp_update_attachment_metadata` to bump
  the revision and re-queue on a real edit. That filter also fires
  several times during one new upload, so `NewAttachmentSubscriber`
  marks an attachment "created this request" on `add_attachment` and
  the edit subscriber skips it. Residual known gap, not fixed: two truly
  concurrent triggers for the same attachment aren't fully serialized
  at the object-revision level; the specific cases seen are handled
  (dispatcher bullet below, and the H3 note after this list).
- **Changing bucket mode, name or domain broke URLs of files whose local
  copy was gone**, because `AttachmentUrlResolver` recomputed the bucket
  from current settings. `bucket_name` and `delivery_domain` are now
  pinned per file at push time (columns on `network_media_object_files`,
  schema 1.3.0, backfilled from the settings at the time). Region is
  treated as a network-wide constant.
- **The URL resolver gated on the current retention setting** instead
  of on whether the local file exists, so switching back to "keep"
  pointed at removed files. It now checks `file_exists()` (Safety Rule
  10).
- **The dispatcher could clobber a successful manual push.** A leftover
  auto-job claimed after a manual push called `markPushing()` and
  re-ran against a removed local file, producing a false "no local
  file" failure. The push-job path now checks `isOffloaded()` before
  `markPushing()` and marks the job done.
- **Turning off automatic offloading blocked manual pushes too**, because
  `doPush()` checked the flag. Removed: the automatic path is already
  gated in both subscribers before a job is created. A job already
  queued before the site was paused still runs.
- **A failed local delete after verification was invisible**
  (`wp_delete_file()` returns nothing). The plugin now re-checks
  `file_exists()` (`LocalFileRemover`) and records a non-blocking note
  (`recordLocalDeleteFailure`), shown as "Offloaded (local copy could
  not be removed, still on disk)". Status stays `offloaded`.

**Sharpened by the 2026-09-18 audit (`11-AUDIT-2026-09-18.md`, H3):**
`reclaimStaleLocks()` returns a job stuck `processing` for 15 minutes to
`pending`, so a second worker can finish it while the first is still
running. The first worker's late `markFailed()` used to overwrite a
verified `offloaded` status with `failed` (Safety Rule 6). Fixed two
ways: `MediaJobRepository::markDone()`/`markFailed()` only write if the
caller's `lock_token` still matches (`RepositoryWrites::touchedUpdateIfMatches()`),
and `JobDispatcher` re-reads the object right before pushing and again
right before recording a failure.

**25. Failure paths verified by code inspection only.** These can't be
forced through real infrastructure without modifying the running code:
- **File missing from the bucket right after a successful upload**
  (`head()` returns null → `markMissing` + `missing_after_upload`, nothing
  destructive). Strong read-after-write consistency means it doesn't
  occur naturally.
- **Checksum mismatch on verification**: needs corruption in transit or
  the local file changing mid-request.
- **Upload timeout**: shares the same catch block as the connection
  failure, which was forced live.

**26. The per-site screen didn't show the delivery domain.** "Where your
files go" now shows the custom domain or "the default
DigitalOcean-provided domain," so a site admin turning on local removal
knows what hostname will serve the files.

**27. Testing lesson: never mutate live credentials to force a
failure.** A test script overwrote the real stored access key with a
placeholder, then crashed (on a #24 bug) before restoring it. Nothing in
the bucket was affected, but the network's credentials were wrong until
re-entered by hand. A crash between corrupting and restoring is exactly
the failure under test. Force failures at a layer that can't take
production configuration down: a disposable bucket name, a throwaway
client instance. #51 shows a safe pattern when stored values must be
touched.

**28. Blind code audit (code only, no plan docs) found four gaps, all
fixed.**
- **Non-image thumbnails (PDF previews) never resolved to the bucket.**
  `filterImageDownsize()` gated named sizes on `wp_attachment_is_image()`,
  but WordPress stores PDF previews in the same `sizes` structure. The
  check now applies only to `full`.
- **Editing an attachment orphaned the previous revision's bucket
  files.** `PushAttachmentService::cleanupSupersededRevisions()` now
  removes earlier revisions' verified files once the new revision has
  verified (Safety Rule 3), and `DeleteAttachmentSubscriber` covers every
  revision. Files are grouped by their own stored `bucket_name` (#24). A
  key that matches a current-revision key is never removed, since
  `IMAGE_EDIT_OVERWRITE` can keep the same filename across edits. One
  edit can bump the revision several times in a request; the
  intermediate jobs are discarded as stale (Safety Rule 7). That's extra
  queue churn, not a correctness issue.
- **A deleted network site left its jobs erroring forever.** Added
  `SiteDeletedSubscriber` on `wp_delete_site`: removes that site's jobs
  and this plugin's rows for it. Decided directly: it never touches the
  bucket.
- **The "also delete from the bucket" help text contradicted itself**
  with leftover Phase 1 copy saying the delete wasn't wired up yet.
  Removed.

The audit also called the object-key preview "half-wired" (a preview
with no field to change the format). That's intentional: the key format
is fixed (#13) and the preview only shows it.

**29. Sodium replaced with OpenSSL for credential encryption** (Safety
Rule 9). Decided directly: a missing `sodium` extension made the whole
plugin unusable, and carrying a second scheme as a fallback wasn't worth
it. AES-256-GCM via OpenSSL is now the only scheme. `Schema::migrate()`
re-encrypted existing values once, decrypting with the old sodium logic
where possible and leaving anything it couldn't decrypt untouched.

**30. Remaining audit findings, worked through in one pass.**
- **Alternative queue trigger.** WP-CLI is out of scope, so a real
  crontab stays the fix for a quiet network, but admins had no way to
  move the queue now. Added "Process queue now" on the network screen;
  it became a progress popup in #33.
- **Archived, spam or deleted sites** are excluded from
  `SiteSettingsRepository::getAllForNetwork()`, so they don't appear
  where buckets are assigned.
- **Permanent failures retried like transient ones.**
  `RetryPolicy::nextStatus()` gives up immediately on `not_configured`,
  `no_local_file` and `collision`. (`site_disabled` was dropped from the
  list once #24 removed the only check that produced it.)
- **New sites got no explanation** for why uploads were offloading.
  Added a dismissible `NewSiteNotice` (on `wp_initialize_site`), shown
  only for sites created after it existed and only if offloading is
  actually active for that site.
- **The retention confirmation now names the direct-file-reader gap**
  (#31): backup plugins, malware scanners, image-editing tools.
- **Bulk push on a large selection** got a warning above 20 files; that
  warning went away when #33 moved bulk push onto the queue.
- **Unbounded upload time.** `SpacesClient` sets a 10s connect / 60s
  request timeout. Multipart upload was deliberately not adopted: a
  multipart ETag is not the file's MD5, so every file over the SDK's
  threshold would fail checksum verification (Safety Rule 1, #14).
- **The "push existing media" preview scanned the filesystem on every
  load.** It's cached for 5 minutes, with a "Recalculate" link, and the
  cache is cleared when a push starts. `start()` always computes the
  list fresh.
- **Domain mapping and moved installs are untested.** Nothing keys off
  site URL or `ABSPATH`, so it looks correct by construction, but no test
  covers it.

**31. The direct-file-reader gap is documented, not fixed.** Backup
plugins, malware scanners and image editors read local files directly
and won't find removed ones. Building on-demand re-download for
`get_attached_file()` would be a new capability with its own caching and
failure modes, for a plugin whose purpose is removing local copies.
Decided directly: state the limitation in the retention confirmation
dialog (#30) instead.

**32. Audited for the AJAX-poll-vs-cron progress race found in
`media-r2-offload`**, a sibling offload plugin reviewed for comparison
(that review is no longer kept), where a cron tick and a browser poll
overwrote each other's saved progress. Not
present here, structurally:
- `MediaJobRepository::claimBatch()` claims jobs with one atomic
  `UPDATE ... WHERE status = 'pending' ... LIMIT` tagged with a fresh
  `lock_token`, so cron, a popup tick and "Process queue now" can't claim
  the same row twice.
- Progress is recomputed from the database on every call
  (`BatchJobRunner::computeProgress()`), never stored and overwritten.
  The saved batch state holds only the batch's attachment and job IDs,
  written once at `start()`.
- The popup poller reschedules itself only after the previous request
  returns (`setTimeout`), not on a fixed `setInterval`.

The related #24 residual gap (two job rows for the same object) is a
different, already-accepted issue. No code changes came from this audit.

**33. One shared review-table-then-progress-popup component for every
bulk action.** Requested after #32, following the same comparison: a
review step before running, not just a confirm() dialog. Built once and
reused:
- `assets/admin-bulk-action-popup.js` (`NMOBulkPopup`): a review table
  (checkbox rows, Start/Cancel) and a progress screen (bar, Stop), with
  `resume()` for reconnecting to a batch already running. Cancelling an
  unstarted review makes no server call, since nothing is queued until
  Start.
- `BatchJobRunner`: start/tick/progress/stop over a saved list of
  attachment IDs, shared by "push existing media," "retry all" and the
  Media Library bulk push (`RetryFailedService`, `BulkPushService`), per
  `09-CODING-STANDARDS.md`'s no-duplication rule.
- **The Media Library "Push to bucket" bulk action now enqueues through
  the queue** instead of looping synchronously (#18), removing the
  timeout risk. The old synchronous `handle_bulk_actions-upload` handler
  and its confirm() warning script were deleted, so there is no
  no-JavaScript fallback, matching the rest of the admin UI.
- **"Process queue now" became a progress popup** (`QueueDrainService`)
  that keeps dispatching until the pending count reaches zero or the
  admin stops. Its Stop never cancels a job, since every job it processes
  existed before the popup opened.

Because every batch drains the same shared queue, a tick for one batch
can finish unrelated pending jobs. That's the intended "faster cron"
behavior.

**34. Attachment↔bucket-object identification, in both directions.**
Decided directly: add both halves, since they protect against different
failures.
- **Bucket side, forward only**: every push sets
  `x-amz-meta-attachment-id` and `x-amz-meta-blog-id` on the object
  (`SpacesClient::put()`'s `$metadata`). Not backfilled: that would mean
  re-uploading verified files for a purely diagnostic benefit.
- **WordPress side, backfilled**: `OffloadLocationMeta`
  (`_network_media_offload_location` postmeta: bucket, object key and
  delivery domain of the original file only), set on every successful
  push and backfilled in DB version 1.5.0
  (`Schema::backfillOffloadLocationPostmeta()`), since that costs no
  re-upload.
- Nothing in the admin UI reads either one yet. They are the
  identification layer a future reconciliation tool could use.

**35. Filter by offload status in the Media Library, both views.**
Requested directly. Options come from one place,
`OffloadStatusFilter::options()`: Not yet pushed, Queued, Pushing…,
Offloaded, "Offloaded, local copy intact" (#36), Failed, and Missing
(#47).
- **List view**: `restrict_manage_posts` renders the dropdown and
  `pre_get_posts` sets `post__in` from
  `MediaObjectRepository::findAttachmentIdsForStatusFilter()`, the same
  mechanism as WordPress's own filters.
- **Grid view** has no PHP hook for filters, so
  `assets/admin-media-grid-status-filter.js` adds a
  `wp.media.view.AttachmentFilters` subclass to the toolbar, read
  server-side in `ajax_query_attachments_args`. That filter reads the key
  from `$_REQUEST['query']`, because `wp_ajax_query_attachments()` only
  copies a whitelist of keys into `$query`. This is the standard
  technique for a custom Grid filter; the key actually set (`post__in`)
  is on the whitelist.
- "Not yet pushed" matches no tracking row, or `local_only`.

**36. Retroactive local-copy cleanup.** Retention only acted at push
time, so a site that switched from "keep" to "remove after verified"
kept every earlier local copy. Decided directly:
- **A stored `has_local_copy` column, not a live check.** A
  `file_exists()` per row on every list render is too expensive. It is
  set when known for free: after a push (`markOffloaded()`) and after
  retention runs (`removeLocalFiles()`). Backfilled in DB version 1.6.0.
- **Live correction only when viewing one attachment.**
  `LocalCopyReconciler`, called from
  `AttachmentStatusController::addStatusField()` (edit screen and Grid
  popup), checks the disk and fixes the stored value. The list view and
  status filter trust the stored value, which can drift until something
  touches that attachment. Decided directly: an acceptable tradeoff to
  keep list rendering cheap.
- **`OffloadStatusPresenter::offloadedLabel()` checks `hasLocalCopy`
  first**, so the "local copy could not be removed" note can't outlive a
  reconciliation that finds the file gone.
- **A per-site "Free local disk space" button and a Media Library
  "Remove local copy from server" bulk action**, both decided directly,
  sharing `LocalCleanupService`. It first shipped as its own
  browser-driven batch, which stopped when the tab closed; it was
  reworked onto `BatchJobRunner` with `remove_local_copy` jobs run by
  `JobDispatcher` through `LocalCopyRemover`, so it keeps going via cron
  like every other batch. For non-push batches, progress comes from the
  jobs' own status (`MediaJobRepository::statusCountsForIds()`). The
  bucket is never touched.
- **The Media Library bulk-action script takes a list of actions** from
  the `network_media_offload_bulk_actions` filter, collected and enqueued
  once in `Plugin::registerBulkActionsScript()`. A second
  `wp_localize_script()` under the same name would have overwritten the
  first controller's data.

**37. Bulk actions were missing from the Media Library Grid view.** They
were registered on `bulk_actions-upload`, which only List view reads.
`assets/admin-media-grid-bulk-actions.js` adds one `wp.media.view.Button`
per registered action to the Grid toolbar. No logic is duplicated: both
views call `NMOBulkPopup.openForIds(config, ids)` with the same
`network_media_offload_bulk_actions` config, and there are no new PHP
endpoints.

The buttons first copied core's "Delete permanently" button too
literally: it only re-renders when its `disabled` value changes and only
ever adds the `hidden` class. So the buttons appeared only once
something was selected and stayed after leaving Bulk Select. Fixed by
re-rendering on `select:activate`/`select:deactivate` and using
`toggleClass('hidden', …)`.

**38. Full-codebase blind DRY and edge-case audit**, by a reviewer with
no project context (now a standing practice, `08-WORKING-RULES.md` §5).
15 findings, all fixed:

- **Edge cases:**
  1. `AttachmentEditedSubscriber` re-queued a push on any metadata write
     with no check that a local file existed, which could flip an
     offloaded, locally-removed attachment to a permanent `Failed`. See
     Safety Rule 11.
  2. No dedup against an already-pending job for the same object. Fixed
     in `MediaJobRepository::create()`, which returns the existing
     pending/processing job for the same object, revision and job type.
     `BatchJobRunner::start()` also had a read-then-write race on its
     saved state.
  3. `network_media_network_settings` had no `UNIQUE` constraint and
     `NetworkSettingsRepository::save()` was look-then-insert.
  4. `SiteSettingsRepository`'s upsert ignored `$wpdb->insert()` failures.
  5. The object-key preview was coupled to an old placeholder design; it
     now follows the fixed format (#13).
  6. A race in `Secrets::key()`'s first-use key generation.
  7. `SpacesClient::delete()` returned a `bool` that could never be
     `false`; now `void`.
  8. `NetworkSettingsController::saveDedicatedBuckets()` could hit a
     `TypeError` on a non-string POST value; now guarded.
- **DRY violations**, each collapsed into one implementation:
  `RepositoryWrites` (shared update helpers), `Support\GroupFilesByBucket`,
  `Support\RequestIds::fromPost()`, `Admin\AjaxGuard::requireCapability()`,
  `Admin\ConfirmableToggle` with `assets/admin-confirmable-toggle.js`,
  `NMOBulkPopup.defaultProgressText()` reused by the site screen, and
  `Admin\BatchAjaxResponses::tick()` for the shared tick response.

Finding 3 added `UNIQUE KEY singleton` (`RepositoryWrites::upsertOnUniqueKey()`)
in DB version 1.7.0, preceded by `Schema::dedupeNetworkSettingsRows()`,
which keeps the most recently updated row so the constraint can always
apply.

**Sharpened by the 2026-09-18 audit (`11-AUDIT-2026-09-18.md`, H2):**
`NewAttachmentSubscriber` had the same missing-file gap as finding 1.
`add_attachment` can fire before the file lands (deferred importers,
remote-URL imports, some page builders), and `no_local_file` is a
permanent error, so a still-arriving upload became a false `Failed`.
Fixed with the same precondition. Unlike the edit subscriber, it still
calls `findOrCreate()` without a file, leaving the object `local_only`,
so the importer's later metadata write has a row to act on.
`scripts/repair-no-local-file-failures.php` re-queues objects already
stuck in that state whose file has since arrived.

**39. Arbitrary `[width, height]` image-size URL rewriting.** The last
serving gap from #16. Decided as a post-Phase-5 follow-up:
`AttachmentUrlResolver::filterImageDownsize()` asks WordPress's own
`image_get_intermediate_size()` which existing file matches, then
resolves that path through the same verified-row lookup as named sizes.
The plugin doesn't duplicate WordPress's size selection.

Safety edge: with the local original gone and no verified row for the
matching derivative, WordPress would build a guessed bucket URL by
swapping the filename on the verified original URL. That bypasses
"verify before trust." Instead, an unresolved derivative serves a
still-local derivative if one exists, otherwise the verified original
with constrained dimensions.

**40. File type in bulk-action confirmation tables.** Decided: every
review table, through the shared `NMOBulkPopup` renderer, has a "File
type" column, filled by each candidate provider through the shared
attachment-file helper.

**41. Elementor uploaded SVG icons after local retention.** Elementor's
Icon and Icon Box widgets inline SVGs via `Svg::get_inline_svg()`, which
reads `_elementor_inline_svg` postmeta and then falls back to the local
file. With the local SVG removed, the icon rendered empty.

Decided: handle it in `AttachmentUrlResolver`, not a new integration
layer. It filters only Elementor's `_elementor_inline_svg` lookup, only
for SVG attachments with no stored value, only when the local file is
gone and a verified row exists. It fetches the public bucket URL
server-side, sanitizes the SVG with Elementor's own `Svg_Sanitizer` when
available, saves it to `_elementor_inline_svg` so later renders don't
fetch again, and returns it. Nothing else is affected.

**42. Direct uploads URLs embedded in page content.** URLs pasted into
content, widgets, Elementor output or inline JavaScript bypass the
attachment URL filters and 404 once retention removes the file.

Decided: `AttachmentUrlResolver` filters rendered content (`the_content`,
`widget_text`, `widget_text_content`, `elementor/frontend/the_content`),
finding the literal `/wp-content/uploads/` marker so absolute,
protocol-relative, root-relative and slash-escaped URLs all match. Each
is mapped back to an uploads-relative path and rewritten only if there's
a verified current file row on the current blog and the local file is
gone. Query strings and fragments are kept. A default-on per-site
setting, **Rewrite embedded uploads links**, lets a site opt out without
disabling the core attachment URL filters.

The rewrite must not run in admin, AJAX, REST or Elementor editor/preview
contexts: editors save their current state back to post content or
`_elementor_data`, which would store bucket URLs permanently.
`scripts/repair-elementor-bucket-upload-links.php` (dry-run by default)
maps already-stored bucket URLs in Elementor data back to uploads URLs.

**43. WordPress retained originals for scaled images.** For a large
upload, metadata `file` points at `*-scaled.*` and `original_image`
keeps the untouched upload, shown as "Original image" in the Media
Library. `AttachmentFiles::forAttachment()` didn't include
`original_image`, so it was never pushed, and its URL broke after
retention.

Decided: fix it in `AttachmentFiles`, the owner of the physical file
list. The metadata `file` stays the single `original` role (it's the
attachment URL target and the location-marker file); `original_image`
is added as a `derivative`-role file, deduped by path and only if it
exists locally. `scripts/repair-scaled-original-images.php` (dry-run by
default; targeted with `attachment-id=<id>`, or `all` for a whole site)
pushes missing retained originals for attachments offloaded before the
fix.

**44. Dedicated-bucket sites without an assigned bucket.** In dedicated
mode, a site with no bucket isn't connected yet, even with network
credentials and its own offloading on. Decided: check at the site
boundary, not as late push failures. `NetworkSettings::hasBucketForSite()`
is the shared policy (shared bucket in shared mode, the site's own
bucket in dedicated mode). The per-site menu, Media Library controls,
site-level AJAX handlers, and the upload/edit subscribers all require it
before showing controls or creating jobs; direct requests fail
explicitly. Push jobs created before this guard are handled by
`scripts/repair-unconfigured-site-push-jobs.php` (dry-run by default),
not by runtime code in the dispatcher.

**45. Reconciliation and restoration move from "out of scope" to Phase
6.** Raised by two questions: what happens when a bucket object is
deleted outside the plugin, with or without the local copy? Both trace
to one root cause: the plugin verifies a file once, at push time, and
never re-checks. That's right for normal operation, but external
deletion is invisible. `00-OVERVIEW.md` had excluded "reconciliation,
restoration" together with migration between buckets. Decided: split
them. Migration between buckets stays excluded. Detecting and repairing
drift against the same bucket protects the Core Promise ("only a
verified remote copy is ever trusted"), so it gets its own phase
(`06-ROADMAP.md` Phase 6).

**46. Attachment-delete bucket cleanup moves onto the queue, and becomes
visible when it fails.** Two gaps, from tracing `wp_delete_attachment()`
against `DeleteAttachmentSubscriber`:
- The hook made synchronous bucket calls, per file and revision, inside
  the admin request, unbounded for a bulk delete.
- A failed remote delete set only `last_error_*`, then the status became
  `deleted_locally`, which "Needs attention" never listed, and the
  attachment was already gone from the Media Library. The failure was
  recorded but shown nowhere.

Decided: `DeleteAttachmentSubscriber::handle()` only enqueues a
`delete_remote_files` job (`MediaJobRepository::create()` dedupes) and
marks the object `deleted_locally`; no bucket call in the request. The
job needs no local file or post, since everything it uses is in
`network_media_object_files`. `findFailedForSite()` also returns
`deleted_locally` rows with `remote_delete_failed`, and "Needs
attention" offers **Retry delete** for those (instead of a push link)
and labels the attachment as deleted. One table rather than a second
parallel one, because the shape (what broke, why, retry) is the same.

**47. The per-site audit, and "pull media back to server."** Requested
directly, designed together since both repair bucket → local drift.

*As built in Phase 6:* the audit compared the main file only (local
`file_exists()` against bucket `head()`), with four outcomes: both
present (nothing to do); local gone (silently correct `has_local_copy`,
since the resolver already serves the bucket copy); bucket gone, local
present (reset to `local_only` so "Push to bucket" reappears, and reset
the current revision's file rows off `verified` via
`MediaObjectFileRepository::markFailed()`, because `push()` skips
verified rows and would otherwise "succeed" without uploading); both gone
(new status `missing`, with a **Remove attachment** action that calls
`wp_delete_attachment()` after confirmation).

*Since Phase 7 completion* (`12-STAGING-AND-DISASTER-RECOVERY.md`
A1–A3, A8): the audit checks every current file by ETag, not just the
main file, re-checks attachments already `missing`, recovers a file lost
from the bucket from the backup bucket or re-uploads it from the local
copy, confirms the bucket exists before trusting a 404, and never
overwrites a different file at the key. `missing` now carries a reason,
and only "not found anywhere" offers Remove attachment. Current behavior
is in `04-UPLOAD-AND-QUEUE-FLOW.md` §7.

**Trigger and scope**, decided directly: on demand only, no cron run;
every offloaded attachment every time, since there is no change-tracking
state to narrow it. Runs as `audit_attachment` jobs through
`BatchJobRunner`'s review-and-progress popup.

**Pull media back to server**: for every offloaded attachment, download
any verified file missing locally to its original path, via
`SpacesClient::get()`. Never touches the bucket copy. The restored bytes
match the still-verified file row, so only `has_local_copy` changes.

**48. Regenerate missing derivatives, reusing the edit/revision
machinery.** Requested directly, with the point that a missing
derivative may already be safe in the bucket. Decided: restore before
regenerating. Per missing derivative, pull a verified bucket copy if one
exists (byte-identical, same `SpacesClient::get()` path as #47); only
when none exists, call `wp_generate_attachment_metadata()`.

That call's metadata write is already hooked by
`AttachmentEditedSubscriber`, which bumps the revision and queues a
fresh push of the whole file set, so regeneration needs no re-sync logic
of its own and avoids #47's stale-verified-row problem.

Found while implementing: `wp_create_image_subsizes()` starts from an
empty `sizes` array, so the call recreates every registered size, not
just the missing one. Reimplementing `_wp_make_subsizes()` to do less
would duplicate core (`09-CODING-STANDARDS.md`). Accepted: it only runs
when a derivative is missing and unrecoverable. The function lives in
`wp-admin/includes/image.php`, which cron doesn't load, so it's loaded
explicitly (image.php, file.php, media.php) behind `function_exists()`.

Scoped, decided directly, to attachments this plugin tracks as
offloaded, not a general thumbnail-regeneration tool. See
`04-UPLOAD-AND-QUEUE-FLOW.md` §7.

**49. Elementor Pro Custom Fonts stylesheet kept pointing at removed
local files.** Elementor Pro builds the `@font-face` CSS once, when a font
is saved, and prints it as inline style data on the
`elementor-pro-custom-fonts` handle, so the URLs in it are as static as
a hardcoded uploads link.

Decided: reuse #42's rewriter rather than a second implementation. Core
has no filter on inline CSS before printing, so `AttachmentUrlResolver`
hooks `wp_print_styles` at `PHP_INT_MAX` (after every enqueue, before
printing) and rewrites
`wp_styles()->registered['elementor-pro-custom-fonts']->extra['after']`
in place. Same per-site setting and same context exclusions as #42.

The rewriter's regex now also excludes `(` and `)` from the boundary and
the path, so unquoted CSS `url(/wp-content/uploads/...)` matches. Safe
for every case: `sanitize_file_name()` strips parentheses from uploaded
filenames.

**50. Phase 6 verified live** against a real multisite install and a
disposable Spaces bucket, through real `admin-post.php`/`admin-ajax.php`
requests, with out-of-band bucket checks via the AWS SDK. Covered: the
audit's local-gone, bucket-gone (a genuine re-upload afterward, confirming
#47's file-row reset) and both-gone outcomes; Remove attachment; pull
(byte-identical restore); regenerate (both the pull and the regenerate
path; the intermediate revision bumps were discarded as stale, Safety
Rule 7); and queued delete-on-delete. This test found the two bugs in
#51.

**51. Two bugs found forcing the delete-retry failure path.**
- **A leftover pending job could resurrect a deleted attachment's
  status.** Upload (auto-queues a push), push manually before cron claims
  that job, then delete: the leftover job later ran against a deleted
  post, got `no_local_file`, and overwrote `deleted_locally` with
  `failed`, leaving a dead-end "Retry" in Needs attention.
  `isStale()` didn't catch it because the revision never changed. Fixed:
  `DeleteAttachmentSubscriber::handle()` calls
  `MediaJobRepository::deletePendingForMediaObjects()` before creating the
  delete job (in that order, so it can't cancel its own job). Covers
  every job type. A job already `processing` at that instant is left to
  finish, an accepted narrow race like #24's.
- **A successful delete retry never cleared the earlier failure**, so it
  stayed in Needs attention. Added
  `MediaObjectRepository::clearRemoteDeleteFailure()`, called from
  `DeleteRemoteFilesService::delete()` on both success paths.

Testing note (see #27): the failure was forced without exposing or
retyping the real secret. The encrypted column was backed up as opaque
bytes, replaced with a valid ciphertext of a wrong value (so it was
"present but rejected," not "not configured"), and restored by writing
the exact backed-up bytes, then checked with a real `headBucket` call.

**52. Direct uploads URLs 404 once retention removes the file.** Raised
directly: URLs already in sent emails are never rendered again, so
#42/#49 can't help.

Decided: `AttachmentUrlResolver::redirectMissingUploadToBucket()` on
`template_redirect`, only when `is_404()`, so it never competes with a
real page. It resolves the path through the same `resolveRelativePath()`
as #42. Not gated on the "Rewrite embedded uploads links" setting: that
setting protects editors from stored rewrites, which doesn't apply to a
dead direct link. It uses `wp_redirect()` with a 302, since
`wp_safe_redirect()` would reject the bucket host. A 302 matches the
plugin's stance of not promising a file's location permanently (#24's
pinning records what was true at push time). No evidence was found that
email clients need a 301; the known problems are with 307/308.

Requires the server to send missing uploads requests to WordPress. On
Apache Multisite, core's
`RewriteRule ^(wp-(content|admin|includes).*) $1 [L]` stops before
`index.php`, so the redirect never runs. Fix: add
`RewriteRule ^wp-content/uploads/ index.php [L]` just before it, scoped
to uploads so scanners probing other missing paths still get Apache's
fast 404. The plugin makes no `.htaccess` changes itself;
`.htaccess-example` in the plugin root has the reference block. On a
host with Varnish, a URL already cached as 404 keeps returning it until
the cache is purged.

**53. Backup and point-in-time recovery for offloaded media: Phase 7.**
Raised directly: once retention removes a local file, the bucket holds
the only copy, and the host's server backup doesn't cover the bucket.
The ask: restore the site and the bucket to the same past point
together, the way a server backup restore works. Built as Phase 7;
mechanics are in `04-UPLOAD-AND-QUEUE-FLOW.md` §8,
`01-ARCHITECTURE-AND-DATA.md` §6 and `05-ADMIN-UI.md` §2. The decisions
and why:

- **Not just bucket versioning.** Spaces supports S3 versioning, but it
  gives no "put the whole bucket back to time T," and rebuilding that
  from version history means walking every object's versions.
- **Not an external sync tool** (`rclone sync --backup-dir`). The
  dated-folder idea is good and is reused, but a binary plus system cron
  contradicts the plugin's "no infrastructure beyond WordPress" stance
  (the same reason WP-CLI is out of scope and "Process queue now"
  exists). Built into the plugin with server-side `CopyObject` through
  the existing SDK; nothing routes through the WordPress server.
- **Driven by the plugin's own records, not a bucket diff.**
  `network_media_object_files` already knows when each file was pushed,
  verified and superseded, so there is nothing to list or compare.
- **One trigger, not two.** An immediate backup for superseded files
  plus a scheduled one for the rest was dropped: a superseded file only
  needs backing up before it leaves the live bucket, and the sweep that
  backs it up is also what removes it, so Safety Rule 3 holds with one
  sweep.
- **Everything is conditional on a backup bucket being set.** With none,
  files leaving use are deleted directly, exactly as before. With one,
  they are marked `obsolete` and the sweep archives, then deletes them.
  Both removal paths (superseded revisions and attachment deletion) go
  through `DeleteRemoteFilesService::removeFromLiveBucket()`, so "also
  delete from the bucket" can't bypass backup.
- **No job type; the sweep queries rows directly** (`obsolete` rows to
  archive, `verified` rows with `backed_up_at IS NULL` to mirror), the
  same shape as `QueueDrainService`. A failed copy is simply picked up by
  the next run.
- **Layout: one backup bucket, namespaced by source bucket.**
  `<source>/current/<key>` mirrors live files;
  `<source>/archive/<date>/<row id>/<key>` holds what was removed that
  day. One bucket because DigitalOcean bills storage account-wide, so
  more buckets buy isolation, not savings. Confirmed directly.
- **Network-wide configuration**: `backup_bucket_name`,
  `backup_retention_days` (default 30) and `backup_scheduled_hour`
  (null means no schedule). No separate on/off column: a non-empty
  bucket name is the signal, as for every other "is this configured"
  check.
- **"Back up now" appears only when no schedule is set.** A schedule is
  trusted to be enough. With no schedule, the button is the only thing
  that runs a sweep, so obsolete files stay in the live bucket until it's
  pressed.
- **Pruning** of archive folders older than the retention period runs at
  the end of the sweep, not as a job.
- **Restore to any past run, at the same cost.** The file rows' own
  timestamps answer "what was live at time T" with two queries per
  bucket: remove rows live now with `created_at` after T; bring back
  `deleted` rows with `archived_at` set and `created_at <= T <
  archived_at`. `archived_at` also identifies which archive folder holds
  the bytes.
- **One bucket at a time**, matching the ask (one site). It restores the
  bucket only; the matching database restore is the admin's own server
  backup.
- **A real restore screen**, reading `network_media_backup_runs` (one
  row per sweep: times, trigger, name, note, counts, status) instead of
  listing bucket folders on every load.
- **Not a WP-CLI command**, for the same reason as above. The
  `scripts/*.php` repair tools are optional one-offs.
- **Missed schedules surface as a notice** (`QueueHealthNotice`), the
  same answer as #22.

*Settled during implementation:*
- **The bucket restore must run before the database restore.** The
  plugin's records live in the database; restoring it first would leave
  the bucket restore nothing to work from. The confirmation and the
  screen both say so.
- **A restore's "remove" half archives before deleting** (via
  `BackupFileCopier::archive()`), so a restore can never permanently lose
  a file and a later restore can bring it back.
- **The restore point is the run's `completed_at`**, and only runs
  inside the retention window are offered, since every archive copy they
  need is still there.
- **Pruning is listing-based** (`SpacesClient::listFolders()`,
  `deletePrefix()`), because after a database restore the rows no longer
  know about later archives. Only real `Y-m-d` folders are deleted.
- **`network_media_backup_runs` also has `files_failed`** (so a run with
  failures reads `completed_with_errors`) and **`active` with a `UNIQUE
  KEY`**, the database-level "one run at a time" guarantee.
- **Each run pages through rows by id** with a cursor kept in `RunState`,
  so a file whose copy keeps failing is visited once per run and retried
  by the next, never looped on.
- **Copies are verified by ETag** against the MD5 recorded at push time,
  using a single `CopyObject`, not the SDK's `copy()` helper, which
  switches to multipart (different ETag) for large objects.
- **Known, accepted imprecision:** a file brought back by a restore has
  `archived_at` cleared, so a later restore to a point between its
  original archiving and that restore leaves it in place. That costs an
  extra file, never a missing one.
- **`RepositoryWrites::upsertOnUniqueKey()` turned `null` into `0`/`''`**
  through `$wpdb->prepare()`, which would have saved "no schedule" as
  midnight. Nulls are now written as SQL `NULL`.

*Verified against the real API (2026-10-28):* `CopyObject` works between
two buckets in one account and region, with the MD5 ETag preserved.
`tests/Integration/backup-restore-e2e.php` covers the services against
throwaway buckets (it found `backup_runs.status` truncating
`completed_with_errors`, widened in DB version 1.9.1), and
`tests/Integration/backup-admin-entry-points.php` drives the admin entry
points.

**The backup bucket must be in the same region.** Tested live: a copy
from `nyc3` into an `sfo3` bucket was refused (`404 NoSuchBucket`), which
matches DigitalOcean's docs. Cross-region backup would route every file
through the WordPress server; not built. An unreachable backup bucket is
safe (nothing leaves the live bucket without a confirmed copy) but would
look like a working backup, so: **Test Connection** checks the backup
bucket when one is entered and refuses a live bucket
(`TestConnectionService::checkBackupBucket()`); **saving** runs the same
check and shows a one-time error without blocking the save (a live
bucket entered as the backup bucket is the exception: it isn't saved,
#54); and **the health notice** warns when the latest finished backup
had failed copies.

**54. Independent code review of Phase 7 (2026-10-29).** Run per
`08-WORKING-RULES.md` §5 with the code only. 26 findings, each checked
against the code before acting.

*Fixed, each with a test that fails without the fix:*
- **A stale `archived_at` could delete a live file with no current
  backup.** `archive()` now looks up the recorded copy and compares its
  ETag, archiving again if needed; `markVerified()` clears
  `archived_at`/`backed_up_at`.
- **Two rows can share an object key** (a re-upload, or
  `IMAGE_EDIT_OVERWRITE`). Archiving such a row only retires it, and a
  restore skips bringing it back (`hasOtherLiveRowForKey()`).
- **A second archive of the same key on the same day overwrote the
  first.** Archive keys now include the row id.
- **A failed `markArchived()` was ignored.** It now returns success, and
  the live delete is skipped if it failed.
- **Concurrency.** Several cron requests and a popup could work one run
  at once. `tick()` is serialized by a MySQL `GET_LOCK`
  (`Support\NamedLock`, released if the request dies); a busy caller does
  nothing. The same lock covers restore batches.
- **A restore could start over a running one**, and a backup during a
  restore. Both are refused. A restore's saved progress expires after
  30 idle minutes so an abandoned tab can't hold off the scheduled
  backup.
- **A run could stay open forever** if backup was turned off mid-run;
  cron now closes it.
- **A live bucket saved as the backup bucket** did nothing useful while
  holding files back from deletion. Saving it is refused (backup stays
  off) with the same message Test Connection uses.
- **Changing the backup bucket** left every file marked mirrored.
  Saving a different bucket now clears those markers.
- **Silent failures**: caught exceptions are now logged with step, file
  and reason.
- **Duplication**: `TestConnectionService` now builds clients through
  `SpacesClient::forBucket()`.

*Deferred at the time, with current status:*
- **Timestamps mix timezones** (finding 5): `created_at` uses each
  subsite's WordPress timezone, and a restore compares it with run
  times. Answered in #55 (D4): every production subsite uses one
  timezone, so nothing changes.
- **Status-guarded updates** (7): `markDeleted()` and similar update by
  id only, so a push finishing between the sweep's read and its delete
  could be overwritten. The window is one copy long; revisit if seen.
- **Restore-point gaps** (8): files deleted while backup was off have no
  archive copy; `created_at` is row creation, not verification; archive
  times have one-second resolution; deleting a site deletes its file
  rows and their restore history.
- **Cursor in a transient** (12): no longer applies. The cursor is in
  `RunState`, a network option, so a cache flush can't lose it.
- **Bucket name validation** (20) and **pruning assumes the backup
  bucket holds only backups** (21): the help text says so, and pruning
  only deletes `Y-m-d` folders under `<x>/archive/`.
- **`removeFromLiveBucket()` with backup off deleted by key without the
  shared-key check**: closed in Phase 7 completion, which checks the
  object's ETag first (`12-STAGING-AND-DISASTER-RECOVERY.md` A5).

*Needs a decision (not a bug):* **`current/` was written but never
read**, so a file removed from the live bucket outside the plugin
couldn't be brought back, which was part of the reason for #53.
**Decided (2026-10-30): the audit recovers from the backup.** Built as
Phase 7 completion; see #55.

**55. Staging copies, older databases, and recovery from backup: Phase 7
completion plus Phase 8 (2026-10-30).** Raised directly after #54: (1) a
file deleted outside the plugin can't come back once its local copy is
gone, even though `current/` holds it; (2) staging is a copy of the live
database, credentials and bucket settings included, and is routinely
pushed back to live. Decided directly: the design must work with any
staging or backup tool, relying only on what they share (a push or
restore replaces the database and files). Design, edge cases, runbooks
and tests: `12-STAGING-AND-DISASTER-RECOVERY.md`.

*Phase placement:* recovery from backup finishes Phase 7's purpose and
doesn't depend on staging handling, so it is Phase 7 completion and
shipped first. Install ownership touches every bucket write, so it is
its own phase (8).

*Rejected ways to tell staging from live:* the network's domain (pushes
in either direction leave subsites on the wrong domain until fixed by
hand); `WP_ENVIRONMENT_TYPE` or a `wp-config.php` constant alone (depends
on every environment setting it, and some tools copy it; kept as an
optional input to the fingerprint); server hostname (can change behind a
load balancer); comparing logs between environments directly (they
can't read each other; kept as the sequence number in the bucket
marker); letting staging push new uploads (a staging upload can take a
key a later live upload needs).

*Decisions:* D1 to D5 in `12-STAGING-AND-DISASTER-RECOVERY.md` §7, all
decided as recommended; D4 (timezones) answered: every production
subsite uses the same timezone.

*Built (2026-10-30):* Part A with the differences in
`12-STAGING-AND-DISASTER-RECOVERY.md` A8, including the fixes from its
independent review and browser test; Part B with the differences in B10.

**56. Findings from the 2026-09-18 audit (`11-AUDIT-2026-09-18.md`) not
logged before.** `08-WORKING-RULES.md` §5 requires every audit finding
to be logged here and fixed or deferred with a reason; only H2 and H3
were. Each finding was checked against the code on 2026-11-06 (version
0.2.1). Fixed the same day in 0.2.2, each with a unit test, except L9 (deferred) and
M5 and I2 (not issues).

*Already covered elsewhere:*
- **H2** (`NewAttachmentSubscriber` queued a push with no local file):
  fixed, see #38. Check at `NewAttachmentSubscriber::handle()`.
- **H3** (stale-lock reclaim let a late `markFailed()` overwrite a
  verified success): fixed, see #24. `MediaJobRepository::markDone()`/
  `markFailed()` match on `lock_token`; `JobDispatcher` re-reads the
  object after the push.
- **README WP-CLI / dry-run wording** (doc note): addressed. README now
  says the `scripts/` repairs are `wp eval-file` tools that dry-run by
  default.

*High:*
- **H1. A failed decrypt wipes the stored credentials on the next
  settings save.** Was open. `NetworkSettingsRepository::decryptOrEmpty()`
  still returns `''` on a failed decrypt, and `save()` re-encrypts
  `$current->accessKey`/`secretKey` when the field is left blank. If the
  key option is missing, `Secrets::key()` generates a new key, so every
  decrypt fails; saving any unrelated setting then stores empty
  credentials over the real ones. Data loss.
  **Fixed:** `save()` keeps the stored ciphertext byte for byte when a
  field is left blank (`NetworkSettingsSaveTest`).

*Medium:*
- **M1. Push adopts an existing bucket object on size and MD5 alone.**
  Was open. `PushAttachmentService::pushOneFile()` marks a matching object
  verified without checking its `attachment-id`/`blog-id` metadata, so a
  new attachment can share a key with a deleted one's still-verified
  row. The backup path handles shared keys
  (`BackupFileCopier::archive()` checks `hasOtherLiveRowForKey()`, #54),
  but `DeleteRemoteFilesService::removeFromLiveBucket()` with no backup
  bucket does not: its ETag check matches both rows, so a "Retry delete"
  on the old attachment deletes the new one's live object. Related to
  #24.
  **Fixed:** with another verified row at the key, the row is retired
  and the bucket is not touched, as in `archive()`
  (`RemoveFromLiveBucketTest`).
- **M2. `MediaJobRepository::create()` doesn't check the insert.** Was open.
  A failed insert returns a job with id 0. `NewAttachmentSubscriber` and
  `AttachmentEditedSubscriber` then call `markQueued()`, so the
  attachment shows "Queued" forever with no job behind it, and a
  non-push batch or network audit never reaches "done."
  **Fixed:** `create()` reads the job back and returns null (logged,
  never thrown, since it runs in upload and edit hooks); callers only
  mark an object queued when a job exists (`JobCreateTest`).
- **M3. Upsert failures only reach `error_log`.** Was open.
  `RepositoryWrites::upsertOnUniqueKey()` returns `void`, so
  `NetworkSettingsRepository::save()` and both `SiteSettingsRepository`
  save methods report success when nothing was written. That includes
  turning off local-copy removal or "Remove all plugin data."
  **Fixed:** it returns false on a failed write, and both settings
  screens show an error instead of "Settings saved"
  (`NetworkSettingsSaveTest`).
- **M4. `findAttachmentIdsForStatusFilter()`'s `not_yet_pushed` branch
  reads `$wpdb->posts` without `switch_to_blog()`.** Was open but not
  triggered: both callers in `MediaLibraryStatusFilter` pass
  `get_current_blog_id()`, and `LocalCleanupService` uses a branch that
  doesn't read posts.
  **Fixed:** the branch switches to the site, as
  `findUnoffloadedAttachmentIdsForSite()` does.
- **M5. `MediaObjectRepository::findById()` has no blog scoping.** Not
  an issue today. The only caller fed by request input,
  `SiteSettingsController::handleRetryDelete()`, checks
  `blogId === get_current_blog_id()`. The rest pass IDs from the
  plugin's own job and file rows.
- **M6. Stopping a batch cancels jobs by media object, not by batch.**
  Was open, and wider than the audit said. `BatchJobRunner::stop()` calls
  `deletePendingForMediaObjects()`, which deletes every pending job of
  any type for those objects. Stopping a push batch strands another
  batch that shares the object (its progress never finishes). Stopping
  a non-push batch (audit, pull, regenerate, free disk space) also
  deletes an unrelated pending push job from an edit, leaving the object
  `queued` with no job, or a `delete_remote_files` job, leaving the
  bucket files behind with no failure shown. Related to #24.
  **Fixed:** `stop()` cancels the batch's own pending jobs by the job
  ids it saved (`MediaJobRepository::deletePendingByIds()`), and a
  batch or network audit is done once none of its jobs are waiting or
  running (`BatchStopTest`).
- **M7. `region` is not validated before building the endpoint.** Was open.
  `NetworkSettingsController::handleSave()` and `handleTestConnection()`
  only `sanitize_text_field()` it, and `SpacesEndpoint::forRegion()`
  concatenates it into the host. Only a super admin can set it.
  **Fixed:** `SpacesEndpoint::isValidRegion()` is checked on save and
  by Test Connection, and `forRegion()` throws on anything else
  (`SpacesEndpointTest`).

*Low and informational:*
- **L1.** Push result notice prints any `network_media_offload_message`
  from the URL (escaped). Was open: `PushAttachmentController::renderResultNotice()`.
  **Fixed:** the message is kept in a per-user transient; the URL
  carries only success or failure.
- **L2.** "Push to bucket" nonce isn't bound to the attachment. Was open:
  `PushAttachmentController::buildPushUrl()` and `handle()`.
  **Fixed:** the nonce action includes the attachment ID. The site
  screen's Retry delete, Remove and Restore links still use unbound
  nonces; they need `manage_options` and re-check the row's status.
- **L3.** Dedicated buckets saved for blog IDs that aren't real sites.
  Was open: `NetworkSettingsController::saveDedicatedBuckets()`.
  **Fixed:** IDs where `get_site()` is null are skipped.
- **L4.** `DeliveryUrl::build()` doesn't URL-encode the key. Was open.
  Uploaded names are sanitized, so only imported names are at risk.
  **Fixed:** each key segment is `rawurlencode`d.
- **L5/L6.** `AttachmentRelativePath::original()` returns metadata
  `file` with no containment check, and `LocalFileRemover::remove()`
  has none either. Was open. The same unchecked relative paths now also
  decide where `BucketFileDownloader::download()` writes (pull and
  regenerate). Not reachable from request input.
  **Fixed:** `AttachmentRelativePath::isSafe()` rejects `..`,
  absolute, drive-letter and null-byte paths in `original()`,
  `forSize()`, `AttachmentFiles` and `BucketFileDownloader`, so the
  remover only gets paths built from safe ones
  (`PathAndInputSafetyTest`).
- **L7.** `ObjectKeyGenerator::generate()` doesn't reject `../`. Was open;
  keys are opaque to the bucket.
  **Fixed:** it throws on an unsafe path (a backstop; its inputs are
  already filtered).
- **L8.** `ObjectKeyGenerator::generate()` treats any value other than
  `'dedicated'` as shared. Was open; the controller only ever saves the two
  real values.
  **Fixed:** an unknown mode throws.
- **L9.** `head()`-then-`put()` gap in
  `scripts/repair-moovnation-icon-2-svg.php`. Was open, same pattern in
  `scripts/repair-scaled-original-images.php`. Deferred: one-off manual
  scripts, not run concurrently.
- **I1.** `upsertOnUniqueKey()` interpolates column names from array
  keys. Was open; every caller passes literal keys.
  **Fixed:** column names must match `^[a-z_]+$`.
- **I2.** `MediaObjectRepository::bumpRevision()` re-reads after the
  increment. Not an issue: two concurrent bumps both get the latest
  revision, and a job for that revision is the right outcome.
- **I3.** `RequestIds::fromPost()` turns a nested array value into `1`
  via `absint()`. Was open; every caller is capability-checked, so the worst
  case is attachment ID 1 being added to a selection.
  **Fixed:** only scalar values are read, and 0 is dropped.

**57. A new upload can take the name of a file still held in the
bucket.** Found on driveonramp.com (2026-11-24). WordPress names an
upload by looking only at the local folder. Attachment 5707's PDF had
been pushed and its local copy removed by retention, so when the file
was uploaded again as attachment 5710 WordPress gave it exactly the
same name, and the same names for its 4 preview images. 5710's push
then failed as `collision` (the bucket held 5707's different bytes at
that key), leaving 5710's files on disk as their only copy, under the
paths 5707's rows also claim. A local cleanup of 5707 could have
deleted them.

*Decision:* reserve held names when WordPress picks one.
`UploadFilenameGuard` filters `wp_unique_filename` (which uploads, the
PDF preview and crops all go through). After WordPress has made the
name unique on disk, it asks
`MediaObjectFileRepository::heldFilenamesInFolder()` for this site's
file rows in that folder whose status isn't `deleted`, and if the name,
an alternate extension WordPress checked (WebP conversion), or a
sub-size of either (`-300x200`, `-scaled`, `-rotated`) is held, it
moves on to `-1`, `-2` and so on, the way WordPress does for a local
file. Every status but `deleted` counts: verified and obsolete files
are in the bucket, missing ones can be restored to the same key, and
pending or failed ones are about to be pushed. That includes rows of
attachments deleted with "also delete from the bucket" off, whose
bucket copies stay. A caller that passes its own naming callback is
left alone. It is registered before the openssl check in
`Plugin::boot()`, since held names need protecting whether or not
credentials can be read. Tests: `UploadFilenameGuardTest`, and
`tests/Integration/upload-filename-guard.php` through WordPress's real
`wp_upload_bits()` (no bucket needed).

*Repair of the existing case:* `scripts/repair-reused-filename.php`
(dry run first). It renames the newer attachment's files to the name
the guard now picks (`-1`), updates its attached file and metadata
through WordPress so `AttachmentEditedSubscriber` queues a push of the
new revision (it pushes directly if no job could be queued), deletes
its old rows only while they are still pending or failed and were
never verified, backed up or archived, and sets the older attachment's
`has_local_copy` to false once none of its files are on disk. It stops
before changing anything if the local original matches the bucket
copy (a plain retry adopts it then), if any job is waiting or running
for either attachment, or if a new name is taken. It was tested
locally against a copy of the live case (a PDF with 4 preview sizes):
both attachments end up offloaded with their own bucket files, and a
second run is refused. Run on live 2026-12-04 after deploying 0.2.3:
5710's files are now `...without-bleed-1.*`, pushed and verified by
the next queue run, 5707's bucket files are unchanged, and the
ValueAssure page links to the `-1` PDF.

*Considered and deferred:* checking each file's checksum against the
verified row before local cleanup deletes it, so a file whose bytes
changed under a held path is never removed. A scan of all 7,351
offloaded files on live found only this case's 5 files still on disk
with a mismatch, and the guard stops new ones being created. Revisit
if another mismatch turns up. Reopened as #60 and fixed in 0.2.4.
