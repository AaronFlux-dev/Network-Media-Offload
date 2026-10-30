# Open Questions

## Resolved

**1. Deleting an attachment with a verified remote copy.** Decided:
this is a network setting (`delete_remote_on_attachment_delete`),
default off. Off means the bucket file is orphaned with no built-in
cleanup tool in v1; on means it's deleted in the same action, with a
one-time confirmation dialog when the setting is turned on. See
`04-UPLOAD-AND-QUEUE-FLOW.md` §6, `05-ADMIN-UI.md` §2.

**2. Credentials vs. buckets.** Decided: one DigitalOcean account, one
credential set network-wide. Shared mode = one bucket, per-site
folders. Dedicated mode = one bucket per site, same account. See
`03-MULTISITE-AND-STORAGE.md`.

**3. Site admin pause toggle.** Confirmed — kept, per-site, as
described in `03-MULTISITE-AND-STORAGE.md` and `05-ADMIN-UI.md`.

**4. Per-site menu naming.** Decided: "Network Media Offload," used
consistently for both the network-level and per-site screens.

**5. Background processing model.** Decided: AJAX-driven for the
"push existing media" flow, not left to wait on cron ticks — but it
must survive the progress popup or browser tab being closed, resuming
automatically on reopen rather than losing progress. Only an explicit
Stop button actually cancels remaining work. This is implemented by
keeping the underlying job queue and network-wide cron dispatcher as
the persistence layer (so work keeps moving even with nothing
watching), while the AJAX loop is just the fast, interactive way to
drive that same queue when the popup is open. Full behavior in
`04-UPLOAD-AND-QUEUE-FLOW.md` §3.

**6. Delivery domain.** Added: defaults to the DigitalOcean-provided
domain for each bucket, overridable to a custom domain later per
bucket (shared or per-site in dedicated mode), with no effect on
already-offloaded files since URLs are computed at render time, not
stored. See `03-MULTISITE-AND-STORAGE.md` §5.

**7. S3-compatible client library for DigitalOcean Spaces.** Decided:
`aws/aws-sdk-php` (official AWS SDK, used against DO Spaces via
endpoint override). Handles SigV4 signing, multipart uploads, and
retries instead of the plugin owning that code. Used by
`Storage\SpacesClient` from Phase 1 onward.

**8. Encryption approach for stored credentials (Safety Rule #9).**
Decided: a dedicated random key, generated once via `random_bytes()`
and stored as a network option, used with PHP's built-in `sodium`
extension (`sodium_crypto_secretbox`) — not derived from `wp_salt()`,
so decryption keeps working even if WordPress salts are rotated or the
site is migrated without carrying `wp-config.php` over. After initial
save, the settings screen shows only a masked value (e.g.
`••••ab12`) with a "Replace" action — the plaintext value is never
redisplayed. This was raised explicitly as a possible rule-9 exception
during Phase 1 planning and confirmed as **not** an exception — rule 9
stands as written.

**10. Which bucket "Test Connection" checks in dedicated mode.**
Revised after dedicated-bucket multisite testing: dedicated mode can
have many sites, each with its own bucket, and one connection test that
only checks the first bucket is misleading. `TestConnectionService`
now tests every non-empty dedicated bucket submitted from the network
settings table (or every stored dedicated bucket when called without
submitted form values). The result succeeds only if all configured
dedicated buckets pass; failures name the bucket(s) that failed.

Follow-up fix: the AJAX controller must pass `null` when the
`dedicated_bucket` POST key is absent, not an empty array. `null` means
"fall back to saved per-site buckets"; an empty submitted array means
"the current form has no bucket names." Treating both as `[]` caused a
false "Enter at least one site's bucket name first" error on saved
dedicated-bucket networks when the request did not include that table.

**11. Separate "endpoint" field, alongside "region."** Removed during
Phase 1 build after review of the actual rendered settings screen
showed the failure mode directly: endpoint and region are two ways of
saying the same thing for DigitalOcean Spaces
(`https://{region}.digitaloceanspaces.com`), so having both as
independent fields let them silently disagree (endpoint pointing at
one region, the region field showing another). `endpoint` is no longer
a stored setting — only `region` is captured, and the endpoint is
computed from it wherever the SDK needs one. Plan amendment requested
directly, not a default call — see `01-ARCHITECTURE-AND-DATA.md` §3
and `05-ADMIN-UI.md` §2.

**12. Serving files from the bucket once local copies are removed.**
Real gap found while scoping Phase 2: the roadmap's Phase 2 exit
condition has retention removing local files once verified, but no
phase rewrote WordPress's own attachment URLs to serve from the bucket
afterward — shipping the deletion half without the serving half would
break image display the instant retention removed a file. Decided:
Phase 2 builds both together (deletion mechanic + `wp_get_attachment_url`
and derivative/srcset URL filters), rather than shipping one without
the other. See `06-ROADMAP.md` Phase 2.

**13. Date folders in the object key when WordPress isn't organizing
uploads into month/year folders.** Initially decided to derive object
key date folders from the attachment's `post_date`, independent of the
local uploads path. Revised after a real collision case: an
October attachment whose actual `_wp_attached_file` lived in
`2025/09/Icon-2.svg` was pushed to a `2025/10/Icon-2.svg` object key,
colliding with a different file that genuinely lived under
`2025/10/Icon-2.svg`. Current decision: WordPress's stored relative
path is the source of truth. Runtime key generation no longer reads
stored prefix-pattern settings; it derives the fixed shared/dedicated
object key directly from bucket mode, blog ID, and `_wp_attached_file`.
No migration is required for existing rows because already-offloaded
files keep their stored object keys.

**14. Checksum algorithm (Safety Rule #9/§3's "hardcoded, not
user-facing").** Decided (default): MD5. DigitalOcean Spaces (like S3)
returns an ETag equal to the MD5 hex digest for a single-part upload,
so comparing the local file's MD5 against the returned ETag verifies
content, not just presence/size, without any extra round-trip.

**15. Where the manual "Push this file" trigger lives.** The roadmap
says "a 'Push this file' action on one attachment" without specifying
where. Decided (default): a row action in the Media Library list
table (plain-language link, e.g. "Push to bucket"), since Phase 2 has
no status-badge UI yet (that's Phase 3) and this is meant to be a
minimal, temporary trigger to prove the core loop — not the real UI.

**16. How much of "serving from the bucket" Phase 2 actually covers.**
Decided (default, scoped narrow on purpose): `wp_get_attachment_url`
(the original/full URL) and `image_downsize` for the requested size
being `'full'` or a named registered size (e.g. `thumbnail`,
`medium`). Arbitrary `[width, height]` size requests and
`wp_calculate_image_srcset` (responsive `srcset`/`sizes` attributes)
are **not** covered yet — those fall through to WordPress's normal
(pre-Phase-2) behavior, same as before this existed, not a regression.
Full responsive-image coverage is deferred to when Phase 3's fuller
Media Library UI work is being built anyway.

**17. Object ACL on upload.** Found during real end-to-end testing
against a live DigitalOcean Spaces bucket (not caught by any check
against the S3 API itself, only by an actual unauthenticated public
fetch of the resulting URL): DigitalOcean Spaces defaults new objects
to private, which silently broke the entire point of
`03-MULTISITE-AND-STORAGE.md` §5 — a "delivery domain" for files
nobody but the plugin's own credentials could actually read. Fixed:
`SpacesClient::put()` now sets `'ACL' => 'public-read'` on every
upload. Worth remembering for Phase 5's failure-path list: verification
by API call alone (`head()`) cannot catch this class of bug — only a
real, unauthenticated public HTTP fetch can.

**18. Where the Media Library "bulk push" belongs.** Requested
directly after confirming the Phase 2 row action works. Decided: added
to Phase 2, not Phase 4, because it needs no new infrastructure — it's
WordPress's native Bulk Actions dropdown looping the exact same
`PushAttachmentService::push()` call over whichever attachments were
selected, in one synchronous request. This is a different, smaller
thing than Phase 4's "push existing media" button, which pushes an
entire site's un-offloaded library through the Phase 3 queue with a
resumable AJAX progress popup. The Phase 2 bulk action has no such
safety net — a large selection can time out mid-batch — so it's
documented as a convenience for small-to-medium selections, not a
substitute for Phase 4's feature. See `06-ROADMAP.md` Phase 2.

**19. Splitting status display from status automation.** Requested
directly: status (offloaded/failed/not-yet-pushed) should be visible
in the list view, Grid view popup, and single attachment edit screen,
and those last two are also missing the "Push to bucket" button.
Decided: the *display* of `network_media_objects.status` moves to
Phase 2 — the column already exists and is already populated by
Phase 2's manual push, so showing it needs no new data, only a UI.
Phase 3 keeps owning the *automation* — the queue actually producing
`queued`/`pushing`/`verifying` as real, observable states over time,
rather than those values existing in the schema but never being
observed because Phase 2's push is synchronous within one request.
Implementation note: the Grid popup and single edit screen share one
WordPress mechanism (`attachment_fields_to_edit`), so this is one
implementation, not two. See `06-ROADMAP.md` Phase 2/3 and
`05-ADMIN-UI.md` §4.

**20. "Push to bucket" for an already-offloaded attachment.** Found
directly after building the Phase 2 bulk action and status display:
the row action, Grid popup button, and edit screen button were all
shown unconditionally, regardless of status, and `PushAttachmentService`
re-ran its whole flow for an already-offloaded attachment — which,
since every file was already verified, did nothing but report "Pushed
and verified N file(s)" as if it had. That's misleading (and, on the
Bulk Actions entry, actively wrong for a mixed selection where some
items are already offloaded). Decided: two changes, not one —
(a) `PushAttachmentService::push()` checks the stored status first and
returns a distinct "already offloaded, nothing to push" result instead
of re-running the push, so this is also safe against direct/bulk
triggering, not just a UI-level guard; (b) the row action, and the
Grid popup/edit screen button, are hidden once an attachment is
already offloaded — there's nothing left to trigger. The Bulk Actions
entry itself is *not* conditionally hidden (it's a selection-level
menu item, not attached to one attachment), so its handler now counts
"already offloaded" separately from "pushed" and "failed" and reports
all three in the resulting notice, instead of overloading "pushed."
See `05-ADMIN-UI.md` §4.

**21. Queue tuning numbers Phase 3 needed that the plan didn't pin
down.** `01-ARCHITECTURE-AND-DATA.md` §3 and `04-UPLOAD-AND-QUEUE-FLOW.md`
§1 describe the queue's shape (network-wide cron dispatcher, retry
with backoff) without specifying an interval, a batch size, or a
retry limit. Decided, requested directly rather than left as silent
defaults:
- **Cron interval**: 5 minutes (custom `cron_schedules` entry).
- **Retries are instant** — a failed job becomes eligible again
  immediately (`available_at = now`), no escalating backoff delay.
- **Max attempts before giving up**: configurable via the
  `network_media_offload_max_attempts` filter, default **3**. After
  that the job is marked `failed` and the media object shows
  `Failed: <reason>` through the status display Phase 2 already
  built — no separate "give up silently" state.
- **Batch size per dispatch**: configurable via the
  `network_media_offload_batch_size` filter, default **5**. There's
  no admin screen in Phase 3 to put a setting field on (that's Phase
  4), so a filter is the fitting way to make this tunable now without
  inventing UI ahead of its phase.
- **Not adding a separate persisted `verifying` state.** The schema
  reserves it, but `PushAttachmentService::push()` does upload+verify
  per file inline with no natural sync point to distinguish "pushing"
  from "verifying" at the object level without restructuring it — and
  the roadmap's Phase 3 exit condition doesn't require it. Phase 3
  only adds `queued` (job created) and `pushing` (job claimed) as
  newly observable states; `offloaded`/`failed` stay as-is.

**22. WordPress cron only fires on a site visit — is that reliable
enough for the automatic queue?** Raised directly after Phase 3
shipped: a genuinely low-traffic (or zero-traffic) site or network
would leave queued jobs sitting untouched indefinitely, since nothing
about a normal WordPress plugin can trigger PHP to run on its own —
something external always has to make a request. Real options
weighed: (a) document + recommend a real server-level crontab hitting
`wp-cron.php` on a fixed schedule (fully decoupled from visits, the
standard WordPress answer, already the intent behind
`04-UPLOAD-AND-QUEUE-FLOW.md` §1's "worth telling the user" note);
(b) the same thing via a third-party scheduled-ping service instead of
server access; (c) a queue-health admin notice that doesn't fix the
underlying gap but makes it visible instead of silent. Decided
directly: **(c) only, for now.** Visit-triggered WP-Cron stays the
default with no setup required; if pending jobs have been sitting
past a threshold (30 minutes, filterable via
`network_media_offload_stale_queue_minutes`) without being claimed, a
notice appears for network admins (`network_admin_notices` and
`admin_notices`, gated on `manage_network_options`) explaining why in
plain language and pointing at the real-cron fix from `(a)`. This
doesn't make automatic pushing reliable on a truly quiet site — it
makes sure that condition is never silently invisible. See
`05-ADMIN-UI.md` §6.

**23. Phase 4 implementation decisions the plan left open.** Three
calls needed while building the per-site screen and "push existing
media":
- **Capability required for the per-site screen.** Not specified —
  decided (default): `manage_options`, the standard WordPress
  capability for a site's own Administrator, consistent with how
  every other site-level settings screen is gated. Applies to the
  screen itself, saving retention/enabled, starting/stopping a push,
  and Retry all.
- **How Stop and resume know which jobs belong to *this* push, not
  the whole network queue.** `01-ARCHITECTURE-AND-DATA.md` §4 rules
  out a formal Operation/OperationTarget table as overkill for one
  bulk action. Decided: no new table, no new column — the confirmed
  attachment-ID list is stored in a WordPress transient keyed by
  site, cleared when the batch finishes or is stopped. The AJAX loop
  itself doesn't need to know about the transient at all — it just
  calls the same `JobDispatcher` Phase 3 already built (matching
  `04-UPLOAD-AND-QUEUE-FLOW.md` §1's framing of the AJAX loop as
  "faster cron," not a separately-scoped mechanism); only progress
  display and Stop read the transient's ID list.
- **"Retry all" re-enqueues through the queue, not a synchronous
  loop.** The Bulk Actions entry from Phase 2 already accepts
  synchronous-loop timeout risk as a known limit for a *manual*
  small-to-medium selection; Phase 4 is specifically about moving
  bulk work onto the queue instead, so Retry all creates fresh
  `pending` jobs for every failed attachment on the site (reusing
  `MediaJobRepository::create()`) rather than pushing them one by one
  in the same request. A single failed file's own Retry needs no new
  code at all — it's the same "Push to bucket" trigger Phase 2 built,
  since retrying *is* pushing it again.

**9. Uninstall behavior.** Was open going into Phase 5 — `uninstall.php`
did nothing, tables/options/offload records left in place forever.
Decided directly (asked, not defaulted): an opt-in network setting,
**"Remove all plugin data if this plugin is deleted,"** off by default,
mirroring the existing delete-on-delete confirmation pattern
(`02-SAFETY.md` rule 8). `uninstall.php` now checks that setting before
dropping anything, and never touches the bucket itself either way —
only this plugin's own local tables/options.

(A brief pre-release detour: deactivation was made to drop all tables,
as a shortcut to avoid writing migration code for a schema version
that had never shipped. That's reverted as of Phase 2 — Phase 2 starts
creating real offload-tracking rows, and wiping them on a routine
deactivate would contradict `02-SAFETY.md` rule 8. Deactivation still
does nothing; only a deliberate uninstall, with the setting above
turned on, ever drops anything.)

**24. Real bugs found during Phase 5 live hardening, not caught by any
earlier phase's testing.** Each of these survived Phases 1–4 because
nothing before Phase 5 forced the specific real-world condition that
exposed it — multiple real sites/buckets, a genuine credential
failure, a genuine crash-then-retry, a genuine read-only file. All
found via real E2E testing (real DigitalOcean Spaces calls, real WP
entry points), not code review or mocks, consistent with this
project's testing-rigor rule.

- **Unguarded `head()` calls could crash the whole request.**
  `PushAttachmentService::pushOneFile()` called `SpacesClient::head()`
  in two places with no try/catch — `put()` was already guarded, but
  both `head()` calls weren't. A real credential failure during live
  testing threw an uncaught `S3Exception` straight through to a fatal
  error instead of a graceful, honest push failure. This bug predates
  Phase 5 entirely (it was in the original Phase 2 code); it just took
  a genuine auth failure during Phase 5's fault-injection testing to
  surface it. Fixed: both calls are now wrapped, each failing the push
  cleanly (`connection_failed` / `verification_connection_failed`)
  instead of crashing.
- **A previous crashed-but-actually-successful upload looked like a
  permanent collision.** `pushOneFile()`'s "never overwrite something
  we don't recognize" check (Safety Rules #4/#5) treated *any* existing
  object at the target key as someone else's, when a row's own etag
  wasn't recorded yet. But that's also exactly what a prior attempt
  looks like if it uploaded successfully and then crashed or timed out
  before recording it — retrying such a job used to fail permanently
  as a "collision" against its own past upload, violating Safety Rule
  6. Fixed: an existing object is only treated as a genuine collision
  if its content (size + checksum) doesn't match what this push would
  produce; a match is recovered as verified instead of re-uploaded or
  rejected. Verified live against the real bucket for both the
  recovery case and a genuine differing-content collision (confirmed
  nothing was overwritten in the latter).
- **`current_revision` was never actually incremented anywhere** —
  `JobDispatcher::isStale()` has compared a job's revision against it
  since Phase 3, but the check could never fire. Added
  `AttachmentEditedSubscriber`, hooked to `wp_update_attachment_metadata`
  (WordPress's "Edit Image" crop/rotate/scale goes through this), to
  bump the revision and re-queue on a genuine edit. First attempt was
  wrong in a way only live testing against WordPress's real upload path
  caught: that filter fires *multiple times even for one brand-new
  upload* (`wp_create_image_subsizes()` calls it internally before the
  caller's own final call), so checking "did metadata already exist"
  falsely treated an upload still in progress as an edit and bumped the
  revision twice in one request. Fixed with a request-scoped marker —
  `NewAttachmentSubscriber` marks an attachment as "created this
  request" the moment `add_attachment` fires, and `AttachmentEditedSubscriber`
  skips anything so marked. A real edit happens in an entirely separate
  later request, where nothing has marked it, so it correctly bumps
  there. Residual known gap, not fixed: two truly concurrent triggers
  for the *identical* attachment within the same request (e.g. a
  manual push racing a same-instant auto-job) aren't fully
  serialized at the object-revision level — see the dispatcher-stomp
  finding below, which covers the specific case that was actually
  observed live; a full row-level lock for every conceivable overlap
  is not implemented.
- **Changing bucket mode/name/domain later silently broke the URL of
  anything already offloaded with its local copy removed.**
  `AttachmentUrlResolver` recomputed the serving bucket/domain from
  *current* network/site settings on every request. The README already
  promised "changing bucket mode does not move already-offloaded
  files," but that promise only held for files whose local copy still
  existed (WordPress's own file masked the wrong URL) — a file that had
  already been removed under retention would start pointing at wherever
  the *new* settings said, not where it actually lived, the moment
  settings changed. Fixed: `bucket_name` and `delivery_domain` are now
  pinned per file at push time (new columns on
  `network_media_object_files`, schema 1.3.0, with a one-time backfill
  for pre-existing rows using current settings as the best available
  guess — never worse than the old behavior for them). Region is still
  treated as a stable network-wide constant, since nothing in this plan
  supports moving an account between regions. Verified live: flipping
  the network to shared mode with a different bucket name did not
  change an already-served file's computed URL.
- **The URL resolver also broke the opposite way** — gating on the
  site's *current* retention policy instead of on whether the local
  file is actually still there meant switching retention back to "keep
  permanently" after files were already removed left `wp_get_attachment_url`
  falling through to WordPress's own logic, pointing at a local file
  that no longer existed (broken image). Fixed: gated on `file_exists()`
  of the actual local path instead, which stays correct regardless of
  how the setting changes later (Safety Rule 10).
- **The job dispatcher could clobber an already-successful manual push.**
  Found live: uploading a new attachment auto-enqueues a job; pushing
  it manually before that job is ever claimed succeeds and (with
  "remove after verified" on) deletes the local file. When real
  WP-Cron later claimed the leftover job, `JobDispatcher::processJob()`
  called `markPushing()` — unconditionally overwriting the already-correct
  `offloaded` status — *before* checking whether there was anything
  left to do, then re-ran the push against a local file that no longer
  existed, turning a real success into a false "no local file" failure.
  Fixed: `processJob()` now checks `$mediaObject->isOffloaded()` before
  `markPushing()`, not after, and short-circuits to `markDone()` if so.
  Reproduced and confirmed fixed live against the real DB.
- **Turning off "automatic offloading" silently blocked every manual
  push too.** `03-MULTISITE-AND-STORAGE.md` describes the per-site
  toggle as pausing *automatic* offloading for new uploads, and the
  site-settings screen's own copy promises the same — but
  `PushAttachmentService::doPush()`, the one shared push path for every
  trigger, checked the same flag unconditionally, silently disabling
  the manual "Push to bucket" button, Bulk Actions, Retry, and "push
  existing media" whenever a site had it off. The automatic path was
  already correctly gated where it belongs — both
  `NewAttachmentSubscriber` and `AttachmentEditedSubscriber` check the
  flag *before* ever creating a job — so this check in `doPush()` was
  redundant for automatic triggers and wrongly overreaching for every
  manual one. Fixed by removing it from `doPush()` entirely. Not
  addressed: an auto-job already queued before the site is disabled
  still runs to completion rather than being cancelled — consistent
  with the setting's own wording ("new uploads just won't be pushed
  automatically"), not revisited further.
- **Local file deletion failing after verification was silently
  invisible.** `wp_delete_file()` has no return value and never throws,
  so a failed delete (permissions, a locked file) was undetectable —
  the "remove after verified" promise could silently not happen with
  no way for anyone to notice. Fixed: re-checks `file_exists()`
  afterward and records a non-blocking note
  (`recordLocalDeleteFailure`) surfaced by `OffloadStatusPresenter` as
  "Offloaded (local copy could not be removed — still on disk)" —
  status stays `offloaded` since the bucket copy really is verified
  good. Verified live on Windows via a read-only file forcing a real
  `unlink()` failure.

**Sharpened by the 2026-09-18 independent audit
(`plan/11-AUDIT-2026-09-18.md`, H3):** the "job dispatcher could
clobber an already-successful manual push" fix above closed one
specific, already-observed trigger for this class of race (a leftover
auto-job racing a fast manual push) but not the general shape of it.
`reclaimStaleLocks()` resets any job stuck `processing` past 15
minutes back to `pending` purely on elapsed time — nothing stops a
second worker from then claiming and finishing it while the first,
slow worker (a real credential timeout, or an attachment with many
derivatives) is still genuinely running. If the first worker's own
push then finishes — successfully — after the second worker already
has, its final `markFailed()` call used to unconditionally overwrite
the object's correct `offloaded` status back to `failed`, breaking
Safety Rule 6 on a real, verified success, not just redundant work.
Fixed two ways, together: `MediaJobRepository::markDone()`/
`markFailed()` now require the caller's `lock_token` to still match
the row's current one (a no-op otherwise — see
`RepositoryWrites::touchedUpdateIfMatches()`), and `JobDispatcher`
re-reads the object fresh — both right before starting a push and
again right before recording a failure — instead of trusting whichever
copy was read earliest, closing the gap at both the point-of-entry and
point-of-failure instead of only the one place the original fix
checked. Live-verified by directly simulating the reclaim (swapping a
claimed job's `lock_token` mid-flight) and the concurrent success (a
second worker marking the object offloaded while the first is still
"processing" its own now-orphaned attempt).

**25. Failure-path items verified by code inspection only, not a forced
live reproduction.** Two items from the Phase 5 failure-path list have
no practical way to force through real infrastructure without
temporarily corrupting the running request itself (not attempted, to
avoid testing a modified system rather than the real one):
- **File missing from the bucket after an upload reported success.**
  The code path (`head()` returning null right after a successful
  `put()` → `markMissing` + a `missing_after_upload` failure, no
  destructive action taken) is correct by inspection, but real S3/Spaces
  strong read-after-write consistency means this doesn't naturally
  reproduce — forcing it would mean deleting the object in the
  microsecond between two calls in the same synchronous request.
- **Checksum mismatch on verification.** Same constraint — the local
  file and the freshly-read-back remote object are computed from the
  same upload within one request, so a genuine mismatch would require
  either bit corruption in transit (not reproducible on demand) or the
  local file changing mid-request (not possible synchronously).
- **Upload timeout** was *not* separately forced live either (the AWS
  SDK's default connect timeout is unbounded, and there's no exposed
  config hook to shorten it without a temporary code change), but it
  shares the exact same catch block as the connection-failure test,
  which *was* forced live (pointed at a nonexistent bucket) — a timeout
  is just another `\Throwable` through that identical path.

**26. Self-explanatory-pass finding: the per-site screen didn't show
the delivery domain.** "Where your files go" only ever showed the
bucket name, never whether a custom delivery domain was in effect —
a site admin turning on "remove local files" had no way to know what
hostname would actually serve their files afterward. Fixed: added a
second line showing either the custom domain or "the default
DigitalOcean-provided domain," using the same values `PushAttachmentService`
now pins per file. Not a safety issue, purely a clarity gap caught by
the self-explanatory pass.

**27. A testing mistake worth recording so it isn't repeated.** While
forcing a live auth-failure test, a test script overwrote the real
stored network access key with a placeholder value, then crashed (on
the real bug described in #24) before its own restore step ran. The
secret key was untouched and nothing in the bucket was affected, but
the network's real credentials were briefly wrong until the access key
was manually re-entered. Lesson: never mutate real, currently-in-use
credentials/settings to force a failure condition, even temporarily
and even planning to restore them programmatically — a crash between
the corrupting step and the restore step is exactly the failure mode
under test in the first place. Prefer forcing failures at a layer that
can't take production configuration down with it (a disposable
per-site bucket name, a throwaway client instance) — which is how the
rest of Phase 5's fault-injection tests were done, and how any future
credential-adjacent test should be done.

**28. Blind code audit (no plan docs given, code only) found four more
real gaps, all fixed and verified live.** Run deliberately without any
plan document, specifically to catch what a spec-anchored review
wouldn't. Full findings list kept outside this doc; these four were
picked as the priority fixes:

- **Non-image attachment thumbnails (PDFs, etc.) never resolved to the
  bucket.** `AttachmentUrlResolver::filterImageDownsize()` gated its
  entire named-size branch on `wp_attachment_is_image()`, but
  WordPress generates and stores PDF preview thumbnails in that exact
  same `metadata['sizes']` structure a real image uses, and
  `image_downsize()` itself applies this filter unconditionally,
  before its own is-image check. Fixed by moving the `is_image()` gate
  to only the `full`-size branch (a non-image has no meaningful
  full-size "image" of its own beyond the file itself, already handled
  by `wp_get_attachment_url`) and dropping it from the named-size
  branch entirely. Verified live: a synthetic PDF attachment (this
  environment has no Imagick, so WordPress's own PDF-preview
  generation can't run here — the metadata shape was built by hand to
  match what it produces) had its thumbnail correctly resolve to the
  real bucket, confirmed by an actual public fetch.
- **Editing an attachment orphaned its previous revision's bucket
  files forever.** `AttachmentEditedSubscriber` (added in the
  post-Phase-5 srcset/hardening work) correctly bumps
  `current_revision` and re-queues on a real edit, but nothing ever
  cleaned up what the *old* revision had already pushed —
  `DeleteAttachmentSubscriber` only ever looked at the current revision
  too, so even a full delete with "also delete from the bucket" on
  never reached them. Fixed: `PushAttachmentService` now deletes any
  previous revision's verified files (Safety Rule 3, "replace before
  delete" — only once the new revision has itself just verified) via a
  new `cleanupSupersededRevisions()` step, and `DeleteAttachmentSubscriber`
  now fetches every revision's verified files, not just the current
  one. Both group files by each file's own stored `bucket_name` (not
  recomputed from current settings) since an old revision may have
  been pushed to a bucket that's since changed — same reasoning as the
  URL-pinning fix in #24. A file whose object key matches the *current*
  revision's own key is never deleted, even if it's also flagged as
  "previous revision" — WordPress's default "Edit Image" behavior
  always generates a new filename, so this doesn't come up normally,
  but a site defining `IMAGE_EDIT_OVERWRITE` could keep the same
  filename across edits, and that must never be treated as stale.
  Verified live end-to-end: edited a real pushed attachment, confirmed
  via a real bucket listing (not just the database) that the old
  revision's files were gone and only the new revision's remained.
  Side finding from the same test, not itself a bug: a single edit
  operation can bump the revision several times in one request (the
  same `wp_create_image_subsizes()` multi-call behavior documented in
  #24's revision-bump entry, this time on a genuine edit rather than
  the initial upload) — each intermediate bump creates a job that's
  immediately stale by the time the final one pushes. Safe (Rule 7
  discards them), just some avoidable queue churn; not fixed, since
  it's an efficiency question, not a correctness one.
- **A deleted network site left its jobs erroring forever, with no
  cleanup.** Nothing listened for site deletion at all. Added
  `SiteDeletedSubscriber`, hooked to `wp_delete_site`: cancels every
  job for that `blog_id` outright (there's nothing left to retry
  against) and removes this plugin's own tracking rows
  (`network_media_objects`/`object_files`/`site_settings`) for it.
  Decided directly (asked, not defaulted): never touches the bucket
  itself, consistent with every other destructive action in this
  plugin defaulting to off. Verified live: created a site, offloaded
  media to a real bucket, deleted the site via the real
  `wp_delete_site()` function, confirmed every plugin row for that
  site dropped to zero while the bucket's own files (deliberately)
  stayed untouched.
- **The "also delete from the bucket" setting's own help text
  contradicted itself.** `network-settings.php` said in one line that
  turning the checkbox on "permanently deletes it from the bucket too,
  network-wide, with no undo" (true, and has been since Phase 2), then
  immediately followed it with "the hook that actually performs the
  remote delete is wired up in a later phase — for now this only saves
  the setting" (false — leftover Phase 1 copy that was never removed
  once Phase 2 actually wired it up). The second line told the admin
  the first line's warning wasn't real yet. Fixed by deleting the
  stale line.

One flagged finding turned out not to be a gap at all: the audit
(reading code only, no plan document) called the object key pattern
"half-wired" — DB columns, a generator, and a live preview exist, but
no UI field ever lets an admin change it. Revisited after the real
collision case in #13: current runtime code has no object-key pattern
columns or renderer. The preview exists so admins can *see* the fixed
format without being able to change it. Confirmed intentional, not a
gap after the relative-path decision in #13. Exactly
the kind of thing a blind, code-only audit can't tell apart from a
real oversight — worth remembering next time one's run.

**29. Sodium replaced with OpenSSL for credential encryption**
(Safety Rule 9). Decided directly, not defaulted: the audit's finding
that a missing `sodium` extension made the entire plugin inert (not
degraded — completely unusable, including just viewing settings) was
judged not worth solving by adding a *second* encryption scheme as a
fallback — carrying two parallel implementations indefinitely for a
shrinking edge case. Removed sodium entirely; AES-256-GCM via OpenSSL
(effectively universal on real PHP installs) is now the only scheme.
`Schema::migrate()` does a one-time re-encryption of anything already
stored under the old scheme — reads the raw column, decrypts with the
legacy sodium logic (only possible if sodium is still present; a row
that can't be decrypted this way is left untouched either way, since
that means it's already migrated or already unreadable), and
re-encrypts with the new one. Verified live against this project's own
real, already-sodium-encrypted production credentials: backed up the
raw encrypted columns first, ran the migration, confirmed the masked
value still matched the original and a real `testConnection()` call
against the real bucket succeeded afterward.

**30. Remaining audit findings, worked through in one pass.** Each
asked about directly where a real tradeoff existed; the rest fixed
with a default judgment call, noted here rather than asked, since none
of them changed any documented behavior or safety guarantee:

- **Alternative queue trigger.** WP-CLI is explicitly out of scope for
  this plugin, so a real server-level crontab stays the actual fix for
  a consistently quiet network — but an admin who just wants the
  queue moved *right now*, in the same visit, had no way to do that.
  Added a "Process queue now" button on the network settings screen
  (`JobDispatcher::dispatch()` now returns how many jobs it processed,
  so the click gets a real, honest count back). Verified live: a
  freshly queued attachment showed `processed=1` after clicking it, an
  empty queue showed "Nothing was waiting."
- **Sites deleted, archived, or spammed shouldn't appear where a
  bucket gets assigned.** `SiteSettingsRepository::getAllForNetwork()`
  now excludes archived/spam/deleted sites from `get_sites()` (a fully
  deleted site is separately handled by `SiteDeletedSubscriber`, #24 —
  this is about sites that still exist but are in a disabled state).
  Verified live: an archived site's name disappeared from the network
  settings dedicated-bucket table immediately, reappeared once
  un-archived.
- **Every failure retried identically, even permanent ones.**
  `RetryPolicy::nextStatus()` now takes the error code and gives up
  immediately on ones a retry could never fix (`not_configured`,
  `site_disabled`, `no_local_file`, `collision`) instead of burning
  through the full attempt limit on something that was never going to
  succeed. Everything else still retries exactly as before.
- **New sites got no explanation for why uploads were suddenly
  offloading.** Added `NewSiteNotice`, hooked to `wp_initialize_site` —
  only ever shown on sites created after this existed (nothing
  retroactive for already-established sites), dismissible, and only
  shown at all if the network is actually configured and the site's
  automatic offloading is on. Verified live: appeared on a freshly
  created site's dashboard, gone for good after clicking Dismiss.
- **The retention confirmation dialog didn't mention #31's direct-file-reader
  gap.** Added a line naming backup plugins, malware scanners, and
  image-editing tools specifically, so an admin turning retention on
  knows this before it happens, not after something else quietly
  breaks.
- **Bulk Actions push on a large selection could time out with zero
  feedback.** Still a single synchronous request (Phase 2's accepted
  limit, #18 in this list) — but now warns before submitting past 20
  selected files, naming "push existing media" as the safer
  alternative for a whole site's backlog.
- **Large or slow uploads had no bound on how long they could tie up
  a cron batch slot.** `SpacesClient`'s `S3Client` now sets an explicit
  10s connect / 60s per-request timeout. Deliberately did *not* also
  switch to the SDK's automatic multipart upload for large files —
  found while implementing this that a multipart upload's ETag is a
  hash of part-hashes, not the plain MD5 this plugin's checksum
  verification (Safety Rule 1) depends on (see #14's "ETag equals MD5"
  note, which already flagged this only holds for a single-part
  upload). Multipart would have made every file over 16MB fail
  verification incorrectly, not fail more gracefully — reverted that
  part and kept only the timeout fix, which is what actually addresses
  the "ties up a slot indefinitely" problem anyway.
- **The "push existing media" preview scanned the filesystem on every
  page load.** `ExistingMediaPushService::preview()` now caches its
  result for 5 minutes (a "Recalculate" link forces a fresh one), and
  the cache is cleared the moment a push actually starts so the
  numbers don't sit stale mid-run. `start()` itself never used the
  cache — it always computes the real, current attachment list fresh.
- **Domain mapping / moved installs remain untested**, not fixed —
  nothing keys off site URL or `ABSPATH` so this looks correct by
  construction, but there's no real test exercising it. Left as a
  lower-confidence area rather than building a test harness for
  infrastructure (a domain-mapping plugin, a real path move) not
  otherwise in use here.

**31. The direct-file-reader gap (backup plugins, malware scanners,
image editors) is documented, not fixed.** Asked directly: building
an on-demand re-download-and-cache mechanism for `get_attached_file()`
would be a real new capability (with its own caching, cleanup, and
failure-mode questions), not a bug fix, for a plugin whose entire
value proposition is *removing* the local copy. Chose to make the
limitation clearly known instead — added to the retention confirmation
dialog (#30) — over either building that capability or leaving it
unmentioned.

**32. Audited for the AJAX-poll-vs-cron progress race found in
`media-r2-offload`** (`plan/10-BUCKET-SYNC-COMPARISON.md` §1) — that
plugin had a real production incident where a leftover WP-Cron tick and
the browser's own progress poll both advanced the same batch's saved
progress state at once, each overwriting the other's write. Checked our
own `JobDispatcher`/`ExistingMediaPushService` for the same shape of bug
directly against the code, not just by analogy:

- `MediaJobRepository::claimBatch()` claims jobs via one atomic
  `UPDATE ... WHERE status = 'pending' ... LIMIT %d` tagged with a fresh
  `lock_token`, not a check-then-set. Two dispatches racing (the network
  cron tick, an AJAX tick from an open "push existing media" popup, and a
  "Process queue now" click could all land in the same instant) can never
  claim the same job row twice — each UPDATE only ever matches rows still
  `pending`, so the rows a slower dispatch's `UPDATE` actually locks are,
  by definition, rows the faster one didn't already take.
- Unlike `media-r2-offload`'s pre-fix design, our progress display is
  never a stored blob one process writes and another overwrites —
  `ExistingMediaPushService::computeProgress()` recomputes offloaded/
  failed counts fresh from `network_media_objects` on every call. There
  is no "progress" value in memory or in a transient for two writers to
  race on; the transient only holds the immutable attachment-ID list for
  the batch, written once at `start()`.
- `assets/admin-site-settings.js`'s poller was already the self-
  rescheduling `setTimeout` shape (schedules the next tick only inside
  the previous request's own `.then()`), not the naive fixed-interval
  `setInterval` that made `media-r2-offload`'s version of this bug worse
  — nothing to fix there.

Conclusion: this specific race is already structurally prevented, by the
atomic claim plus always-recompute-from-source-of-truth design, not by
luck. The one *related* but distinct and already-documented gap (#24,
"two truly concurrent triggers for the identical attachment... aren't
fully serialized") is about two separate job rows for the same media
object both getting created and claimed, not about progress-state being
overwritten — a narrower, already-accepted residual risk, not this bug.
No code changes made as a result of this audit.

**33. One shared review-table-then-progress-popup component, adopted
for every bulk action.** Directly requested, following #32's audit:
`media-r2-offload` pauses several of its bulk actions in a review step
(a checkbox table of every candidate) before actually running them,
rather than starting immediately behind a plain confirm() dialog —
`plan/10-BUCKET-SYNC-COMPARISON.md` §2 flagged this as worth adopting.
Built once, reused everywhere, instead of once per bulk action:

- `assets/admin-bulk-action-popup.js` — the UI: a Review Table screen
  (checkbox rows, Start/Cancel) and a Progress screen (bar/text, Stop),
  with a self-rescheduling poller and a `resume()` entry point for
  reconnecting to a batch already running server-side on page load.
  Cancelling an unstarted review makes no server call at all — nothing
  has been queued yet, unlike `media-r2-offload`'s `awaiting_selection`
  status, which needed one because their candidates are computed on
  the *server* on first tick; ours are computed synchronously by the
  caller before the popup even opens.
- `BatchJobRunner` — the engine: start/tick/progress/stop against a
  transient-tracked attachment-ID list, identical in shape to what
  `ExistingMediaPushService` already did alone. Pulled out so "push
  existing media," "retry all," and the Media Library bulk push (new
  services `RetryFailedService`, `BulkPushService`) share one
  implementation instead of three near-copies, per
  `09-CODING-STANDARDS.md`'s "no duplicated logic" rule.
- **The Media Library "Push to bucket" Bulk Actions entry changed
  shape, not just UI**: it used to loop `PushAttachmentService::push()`
  synchronously in one request (the accepted Phase 2 timeout risk,
  #18) and only warned above 20 selected files. It now enqueues the
  selection through the real queue via `BulkPushService`, the same as
  every other bulk action — removing the timeout risk instead of
  warning about it. The old `admin-bulk-push-warning.js` confirm()
  dialog and the `handle_bulk_actions-upload` synchronous handler were
  both deleted rather than kept alongside the new path, per the same
  no-duplicated-logic rule — there is no longer a JS-disabled fallback
  for this one entry, matching this plugin's existing assumption of JS
  everywhere else in its admin UI (Test Connection, every confirm()
  dialog).
- **"Process queue now" changed shape too**: it used to run exactly
  one dispatch batch and redirect with a count. It now opens a
  progress popup (no review table — nothing to select) that keeps
  calling the dispatcher until the network-wide pending count reaches
  zero or the admin stops it, via a new `QueueDrainService`. Unlike the
  other three services, Stop here never cancels a job — every job it
  processes already existed before the popup opened, so there is
  nothing of the popup's own to undo.
- Verified live end-to-end against this project's real WordPress
  install and real DigitalOcean Spaces bucket for every flow: real
  attachments uploaded through WordPress's own `wp_upload_bits()` path
  (never a hand-inserted DB row), pushed through `admin-ajax.php`'s
  real dispatch (not a direct method call — including confirming a bad
  nonce and a missing auth cookie are both actually rejected), verified
  offloaded via a real unauthenticated public fetch of the resulting
  URL, a real forced failure (a genuinely deleted local file, not a
  mutated credential) driven through the new retry AJAX path, and the
  Media Library bulk-push path's "exclude already-offloaded" filter
  confirmed against a real mixed selection. All test attachments and
  their real bucket objects were deleted afterward. One real side
  effect observed during this pass, not a bug: because every batch
  engine call drains from the *same* shared queue (by design, see
  #32), a tick issued for one batch can and did finish jobs that
  belonged to a different, unrelated attachment sitting pending in the
  queue at the same time — exactly the intended "faster cron" behavior
  the queue was designed around, just faster in practice than expected
  when several test fixtures were queued close together.

**34. Attachment↔bucket-object identification made explicit, in both
directions.** Raised directly: today the only link between a
WordPress attachment and its bucket object is this plugin's own
`network_media_objects`/`network_media_object_files` tables — nothing
on the WordPress side or the bucket side identifies the pairing
independently. Decided directly (asked, not defaulted): add both
halves, since they protect against different failure modes and cost
very different amounts to add.

- **Bucket-side (forward-only)**: every push now sets
  `x-amz-meta-attachment-id` and `x-amz-meta-blog-id` on the object
  itself (`SpacesClient::put()`'s new `$metadata` parameter, threaded
  through from `PushAttachmentService::doPush()`). This makes a bucket
  object self-identifying from the bucket side alone — useful for a
  manual audit or a future reconciliation feature, without needing
  database access at all. Deliberately **not** backfilled onto
  anything already uploaded: doing so would mean re-uploading every
  historical file just to add a header, which is a real (if small)
  risk to files that are already correctly verified, for a benefit
  that's purely diagnostic. Existing files simply won't have it.
- **WordPress-side (backfilled)**: a new durable marker,
  `OffloadLocationMeta` (`_network_media_offload_location` postmeta,
  JSON-encoded bucket name/object key/delivery domain for the original
  file only, not every derivative), set on every successful push,
  independent of this plugin's own tables. Unlike the bucket-side
  metadata, this one *is* backfilled for everything already offloaded
  (`Schema::migrate()`'s new `backfillOffloadLocationPostmeta()`, DB
  version 1.5.0) — backfilling it is cheap (a read from our own tables
  plus a postmeta write, no re-upload) so there was no reason to leave
  already-offloaded attachments without it. Never overwrites a marker
  that's already correctly set; an edit that bumps the revision
  updates it to the new file before the old one is cleaned up, in the
  same request.
- **Not built**: no admin UI surfaces either of these yet, and no
  reconciliation feature reads them back — this is the identification
  layer a future recovery/reconciliation tool would need, not that
  tool itself. Verified live: pushed a real attachment, confirmed the
  postmeta marker via `OffloadLocationMeta::get()` and the bucket
  metadata via a real public `curl -I` showing both `x-amz-meta-*`
  headers; then cleared the postmeta, forced a fresh migration pass,
  and confirmed the backfill restored the correct value; confirmed
  `Schema::migrate()` is safe to re-run. Test attachment and its real
  bucket object were deleted afterward.

**35. Filter by offload status in the Media Library, both views.**
Requested directly. Options mirror `OffloadStatusPresenter`'s
vocabulary: Not yet pushed / Queued / Pushing… / Offloaded / Failed
(single source of truth: `OffloadStatusFilter::options()`).

- **List view**: a real WordPress list-table filter
  (`restrict_manage_posts` renders the dropdown, `pre_get_posts` sets
  `post__in` from `MediaObjectRepository::findAttachmentIdsForStatusFilter()`)
  — the same mechanism, and the same request/response cycle, as
  WordPress's own mime-type and date filters.
- **Grid view**: WordPress's Grid view has no PHP hook to add a
  filter to — its attachments load via `wp_ajax_query_attachments()`,
  not a page-load `WP_Query`. The filter is added client-side instead
  (`assets/admin-media-grid-status-filter.js`, extending
  `wp.media.view.AttachmentsBrowser.prototype.createToolbar` with a
  `wp.media.view.AttachmentFilters` subclass — the same base class
  WordPress's own Grid view filters use), and read server-side via a
  new `ajax_query_attachments_args` filter. That filter has to read
  the custom query key directly from `$_REQUEST['query']` rather than
  the `$query` array the hook receives — WordPress's own
  `wp_ajax_query_attachments()` only copies a fixed whitelist of keys
  from the request into `$query` before this filter ever runs, and a
  custom key isn't on it. This is the standard, necessary technique
  for adding any custom Grid view filter, not a security bypass — the
  key actually being set (`post__in`) is already on that whitelist.
- "Not yet pushed" matches an attachment with no tracking row at all,
  or an explicit `local_only` status — same two-case definition
  `findUnoffloadedAttachmentIdsForSite()` already uses for one half of
  its own "un-offloaded" set (that method's set is broader: everything
  not yet `offloaded`, including `queued`/`pushing`/`failed`; this
  filter treats each of those as its own distinct, separately
  selectable option instead).
- Verified live against three real attachments in three real,
  distinct states (a genuinely untouched one — created with automatic
  offloading briefly turned off so nothing raced it into `queued`
  before the check; a genuinely offloaded one via a real push to the
  real bucket; a genuinely failed one via a real missing-local-file
  push run through the actual job dispatcher, not a direct `push()`
  call — a direct call hits the same early-return-without-marking-
  failed gap described in #24, which is the dispatcher's
  responsibility to resolve, not a bug in this filter). Confirmed via
  real HTTP: the List view page for every status value showed exactly
  the right attachment and no others (including the empty-result
  states, `queued`/`pushing`), and the real `query-attachments` AJAX
  endpoint returned exactly the right ID for every status value the
  Grid view JS would send. The JS itself (the Backbone view
  extension) was checked for syntax validity and reviewed against
  WordPress core's own filter-view pattern, but not clicked in an
  actual browser — no browser automation tool is available in this
  environment; the server-side contract it depends on is proven, the
  client-side wiring is reviewed but not interactively confirmed.

**36. Retroactive local-copy cleanup — a real gap raised directly:**
retention only ever acts at push time. A site that started on "keep
local files as a backup" and later switches to "remove after
verified" gets that behavior for new pushes only; every already-
offloaded file from before the switch keeps its local copy forever,
with no way to go back and clean those up. Three connected decisions,
all asked about directly rather than defaulted:

- **A new stored column, `has_local_copy`, not a live check for
  display.** The obvious naive approach — check `file_exists()`
  wherever the status is shown — was rejected the same way
  `ExistingMediaPushService`'s preview count was: it's exactly the
  kind of per-row disk scan that's fine once, expensive across a whole
  list table. `has_local_copy` is set at the one moment it's known for
  free — right after a push, from whether retention removed the file
  or left it alone (`PushAttachmentService::markOffloaded()`,
  `removeLocalFiles()`) — and otherwise trusted as stored. Backfilled
  once for every already-offloaded attachment at migration time (DB
  version 1.6.0) — cheap, since it's a read from this plugin's own
  tables plus one `file_exists()` per row, not a re-upload.
- **Live reconciliation only when viewing one specific attachment.**
  `LocalCopyReconciler`, called from
  `AttachmentStatusController::addStatusField()` (the single edit
  screen and the Grid popup — both go through
  `attachment_fields_to_edit`, so this is one implementation, not
  two), does a real `file_exists()` check and corrects the stored
  column if it's wrong, before rendering. List-view rendering and the
  status filter never do this — they trust the stored value, which
  can drift until something touches that specific attachment again (a
  push, the cleanup action below, or someone opening it individually).
  Decided directly: that staleness window is an acceptable, explicit
  tradeoff for keeping list-view rendering and filtering cheap, not a
  bug to close.
- **Gating `local_delete_failed` on the live-reconciled value too, not
  just the stored error code.** A side effect of the above worth
  calling out on its own: the old "Offloaded (local copy could not be
  removed — still on disk)" message used to be driven purely by a
  stored error flag that nothing ever cleared. If that file was later
  removed by *anything* other than this plugin retrying, the message
  would have kept claiming "still on disk" forever. `OffloadStatusPresenter::offloadedLabel()`
  now checks `hasLocalCopy` first for all three offloaded states —
  plain "Offloaded," "Offloaded, local copy intact," and the
  local-delete-failed note only reachable through the second — so a
  stale error can never survive a reconciliation that finds the file
  actually gone.
- **A per-site "Free local disk space" button and a Media Library
  "Remove local copy from server" bulk action, both — decided directly
  when asked "does adding the bulk action too hurt, given everything
  else would already be in place."** Both share one engine
  (`LocalCleanupService`) and the same review-table-then-progress
  popup every other bulk action in this plugin uses.
  `LocalCleanupService` first shipped as its own bespoke
  transient-tracked batch (reasoning: removing a local file is
  synchronous, so it seemed to need no retry-with-backoff the way a
  push does) — caught on review as a DRY violation with a real
  functional cost, not just a style nit: it only advanced while the
  admin's own browser was polling it, unlike every other batch action
  here, which keeps advancing via the network-wide cron dispatcher even
  with the tab closed, because those go through the real
  `network_media_jobs` queue. Reworked so `LocalCleanupService` is a
  thin wrapper around `BatchJobRunner` too, creating real
  `remove_local_copy` jobs that `JobDispatcher` runs through
  `LocalCopyRemover` — the exact same mechanism `push_attachment` jobs
  use, just a different per-item action. `BatchJobRunner`'s progress
  computation, previously tied to `MediaObject.status` (`offloaded`/
  `failed`, meaningful only for a push), now branches by job type: a
  non-push batch reads its own jobs' terminal status directly
  (`MediaJobRepository::statusCountsForIds()`) instead, since "removed
  a local copy" was never a `MediaObject.status` value to begin with.
  Bucket content is never touched by either trigger.
- **Generalized the Media Library bulk-action popup script** from one
  hardcoded action to a list collected via a new
  `network_media_offload_bulk_actions` filter, each controller
  contributing its own config — necessary because a second
  `wp_localize_script()` call under the same handle/object name would
  have silently overwritten the first controller's data rather than
  merging with it. `Plugin::registerBulkActionsScript()` is the one
  place that collects every contribution and does the actual enqueue.
- Verified live end-to-end: real attachments pushed under both
  retention policies, confirmed `has_local_copy` landed correctly for
  each (`1` for "keep," `0` for "remove") straight out of a real push;
  confirmed the List view and both filter options show the right pill
  for each; manually deleted a local file outside the plugin entirely
  to simulate drift, confirmed the List view kept showing the stale
  "local copy intact" pill until the single edit screen was opened,
  at which point the stored value corrected itself and the List view
  reflected the fix on the next load; ran the real backfill migration
  and confirmed it correctly filled in `has_local_copy` for a genuine
  pre-existing offloaded attachment from before this feature existed;
  drove the per-site cleanup button's candidates/start/tick AJAX
  end-to-end against a real disposable attachment, confirming the
  local file was actually gone afterward and the real bucket copy
  stayed reachable; drove the Media Library bulk action with a mixed
  selection (one already-clean, one not) and confirmed both the
  candidates endpoint and the start endpoint independently excluded
  the already-clean one rather than trusting the client's selection;
  confirmed both Bulk Actions dropdown entries ("Push to bucket" and
  "Remove local copy from server") render together with no data lost
  between the two controllers' filter contributions. All test
  attachments and their real bucket objects were deleted afterward,
  and the site's retention/enabled settings were restored to what they
  were before this pass.

**37. Bulk actions were missing from the Media Library's Grid view —
a real gap raised directly:** both Bulk Actions entries only ever
showed up in List view's dropdown, because they were registered on
`bulk_actions-upload`, a PHP filter that dropdown alone reads. Grid
view's "Bulk Select" toolbar is a separate, JS-only (Backbone) UI with
no PHP filter of its own — the same gap the status filter dropdown
hit in #35, and the same fix shape: a small script
(`assets/admin-media-grid-bulk-actions.js`) extends
`wp.media.view.AttachmentsBrowser.prototype.createToolbar` again, this
time adding one `wp.media.view.Button` per registered action. DRY was
the explicit ask: rather than a second implementation, this is a
second *trigger* for the exact same two actions — `NMOBulkPopup` (the
shared popup engine) gained one new method, `openForIds(config, ids)`,
pulled out of what used to be List-view-script-only logic ("fetch
candidates for these IDs, then open the review popup"), so both the
List view's checkbox-form submit handler and the new Grid view buttons
call the same function with the same
`network_media_offload_bulk_actions` filter config — zero bulk-action
business logic duplicated between the two trigger surfaces. No new PHP
endpoints; the existing `Plugin::registerBulkActionsScript()` enqueue
point just also enqueues this second script.

The button's shown/disabled state initially copied core's own "Delete
permanently" button (`wp.media.view.DeleteSelectedButton` in
`wp-includes/js/media-grid.js`) too literally: that button relies on
`wp.media.view.Button` re-rendering itself whenever its `disabled`
model attribute *changes value*, and on `render()` only ever
`addClass()`-ing the hidden/visible class, never removing it. Caught
live (raised directly, not found by review): the buttons only appeared
once an attachment was *also* selected, and stayed visible after
leaving Bulk Select mode entirely. Root cause: entering Bulk Select
with nothing selected doesn't change `disabled` (already `true`), so
nothing re-renders and the `hidden` class — added once at page load
and never removed — just sits there; the same non-removal meant
leaving select mode never took it back off either. Fixed by binding
`render` directly to `select:activate`/`select:deactivate` (not
relying on an incidental `disabled` change) and using
`toggleClass('hidden', …)` instead of two `addClass()` branches, so
every render recomputes the class from scratch regardless of prior
state.

Verified live: fetched the real, authenticated Grid view page
(`upload.php?mode=grid`) and confirmed the script tag and the
localized `networkMediaOffloadBulkActions` config (both actions,
correct titles) are present, in the right dependency order. For the
actual button logic, no browser automation tool is available in this
environment, so a syntax check alone wouldn't have caught the
show/hide bug (both bugs were syntactically valid, semantically
wrong) — instead, the real `wp.media.view.Button`/mode-event mechanism
was transcribed faithfully from the installed `media-views.js`/
`media-grid.js` (real prototypal inheritance via
`Button.prototype.initialize.apply(this, …)`, the same dispatch core's
own subclasses use — not a flattened stand-in) into a Node harness that
`eval()`s the actual plugin script unmodified and drives it through
activate/select/deselect/deactivate/reactivate, asserting the resulting
hidden/disabled state at each step. All 11 assertions pass. This is a
real functional simulation of the DOM-adjacent logic, not a browser
click — still not a substitute for one, but a stronger check than
syntax validity alone.

**38. Full-codebase blind DRY + edge-case audit** — run by a
subagent deliberately given no prior context on this project (not
primed with `plan/`, `README.md`, or any conversation history), asked
to read every file under `src/`/`assets/`/`tests/Unit/` fresh and
report duplication and correctness gaps. See `08-WORKING-RULES.md` §4
for this as a standing practice going forward, and `09-CODING-
STANDARDS.md` for the rules it prompted. 15 findings, all fixed:

- **Edge cases:**
  1. `AttachmentEditedSubscriber` re-queued a push job on *any*
     `wp_update_attachment_metadata` call, with no check that the file
     actually changed or that a local copy still existed — could flip
     a correctly-offloaded, already-locally-removed attachment to a
     permanent, unrecoverable `Failed`. See Safety Rule 11.
  2. No dedup against an already-pending job for the same media
     object before creating a new one — `findUnoffloadedAttachmentIdsForSite()`
     included `queued`/`pushing` attachments, and `BatchJobRunner::start()`
     had a real TOCTOU race between reading and writing its transient.
  3. `network_media_network_settings` had no `UNIQUE` constraint;
     `NetworkSettingsRepository::save()` was a non-atomic
     look-then-insert-or-update.
  4. `SiteSettingsRepository`'s manual upsert never checked
     `$wpdb->insert()`'s return value — a losing concurrent insert
     failed silently, no error shown to the admin.
  5. The network-settings object-key live preview was coupled to the
     old placeholder-rendering design; the current preview follows the
     fixed relative-path format directly.
  6. A narrow race in `Secrets::key()`'s lazy first-use key
     generation (two concurrent first-ever encrypts).
  7. `SpacesClient::delete(): bool` could never actually return
     `false` — misleading signature. Fixed: signature changed to
     `void` (both callers already only ever `try`/`catch`, neither
     used the return value).
  8. `NetworkSettingsController::saveDedicatedBuckets()` didn't guard
     against a non-string POST value for a bucket name — a crafted
     request could hit an uncaught `TypeError` in
     `sanitize_text_field()`, not just store a garbage value. Fixed
     with an `is_string()` guard.
- **DRY violations**, each collapsed into one shared implementation:
  a repository `update()` helper triplicated verbatim (now
  `RepositoryWrites::touchedUpdate()`, a shared trait); `groupByBucket()`
  duplicated in two services (`Support\GroupFilesByBucket`); three
  slightly different ID-array-from-`$_POST` extractors
  (`Support\RequestIds::fromPost()`); the capability+nonce AJAX guard
  duplicated across five call sites, not just four
  (`Admin\AjaxGuard::requireCapability()`); the "confirm before
  enabling" toggle logic duplicated three times server-side
  (`Admin\ConfirmableToggle`) and reimplemented from scratch once
  client-side (`assets/admin-confirmable-toggle.js`,
  `window.NMOConfirmableToggle`); `admin-site-settings.js` hand-rolling
  progress-text formatting that `NMOBulkPopup.defaultProgressText()`
  already generalizes — now exported and reused, and the popup's own
  DOM renderer falls back to it automatically when a caller doesn't
  supply `renderProgress`; the tick-response skeleton (the part with
  real duplicated conditional logic — `candidates`/`start`/`stop`
  stayed each controller's own, since they genuinely differ in shape
  between a bulk action and a site-wide trigger) repeated across six
  handlers, now `Admin\BatchAjaxResponses::tick()`.

The `network_media_network_settings` table's new `UNIQUE KEY singleton`
(finding #3, `RepositoryWrites::upsertOnUniqueKey()`) is a real schema
change — DB version bumped to 1.7.0, with a one-time
`Schema::dedupeNetworkSettingsRows()` pre-migration step (keeps the
most-recently-updated row if more than one somehow already exists, a
no-op in the overwhelmingly common single-row case) so the new
constraint can't fail to apply on an existing install.

Verified live: ran the real 1.7.0 migration against the live dev
database (confirmed exactly one row survives, the new unique key
exists, `region`/`access_key` unchanged); round-tripped
`NetworkSettingsRepository::save()` and
`SiteSettingsRepository::saveSiteAdminSettings()` with unchanged values
through the new atomic-upsert path (still exactly one row each,
values intact); confirmed `MediaJobRepository::create()` called twice
for the same `(media object, revision, job type)` inserts only one row
and returns the same job both times; confirmed the
`AttachmentEditedSubscriber` fix directly — pushed a disposable
attachment, deleted its local file the way retention would, then fired
a real `wp_update_attachment_metadata` write and confirmed no job was
created and the status stayed `offloaded` rather than flipping to
`Failed`; drove a real AJAX round trip through
`network_media_offload_start_existing_push`/`..._tick_existing_push`
(exercising `AjaxGuard`, `BatchAjaxResponses`, and `RequestIds`
together) and a real `network_admin_edit_` form POST for the network
settings save (exercising `ConfirmableToggle` and the atomic upsert
together) — both completed correctly. All disposable test attachments
and their real bucket objects were deleted afterward. Full PHPUnit
suite (32 tests) and a full `php -l`/`node --check` sweep of every
source file stayed green throughout.

**Sharpened by the 2026-09-18 independent audit
(`plan/11-AUDIT-2026-09-18.md`, H2):** finding #1 above fixed
`AttachmentEditedSubscriber`, but its sibling `NewAttachmentSubscriber`
had the exact same missing-local-file precondition gap and was never
touched — `add_attachment` fires as soon as the post row exists, not
necessarily after the binary file lands on disk (deferred importers,
remote-URL media imports, some page-builder upload flows), so it could
enqueue a job, and mark the object `queued`, before there was anything
to push. `RetryPolicy` treats `no_local_file` as a permanent,
unretryable failure, so a perfectly fine, still-arriving upload got
flipped to a false `Failed` with no way to self-correct. Fixed with
the same precondition check `AttachmentEditedSubscriber` already has —
but unlike that fix (which simply returns without touching an
already-tracked row), `NewAttachmentSubscriber` still calls
`findOrCreate()` even when the file isn't there yet, leaving the
object at `local_only` rather than untracked. That distinction matters:
`AttachmentEditedSubscriber`'s own self-heal only ever acts on an
attachment it can already find, so without a row to find, a deferred
import's own later metadata write (once the file actually lands) would
have nothing to pick up. A one-off
`scripts/repair-no-local-file-failures.php` handles anything already
stuck in the broken state from before this fix, whose file has since
arrived. Live-verified: simulating a deferred import (a post row with
no file yet) confirmed no job/no premature queuing; simulating the
file landing in a later request confirmed the object correctly moves
to `queued` and pushes normally; a normal upload (file already
present) still queues immediately, unchanged; the repair script
correctly left an unrepaired candidate alone in dry-run and re-queued
it (verified reaching `queued`) once actually executed.

**39. Arbitrary `[width, height]` image-size URL rewriting.** The
original Phase 2 call in #16 deliberately deferred arbitrary array
sizes and `srcset`; `srcset` was later fixed, leaving array sizes as
the remaining serving gap. Decided directly as a post-Phase-5
follow-up: `AttachmentUrlResolver::filterImageDownsize()` now asks
WordPress's own `image_get_intermediate_size()` which existing
intermediate file matches the requested array size, then resolves that
relative path through the same verified `network_media_object_files`
row lookup as named sizes. The plugin does not duplicate WordPress's
candidate-selection algorithm.

One safety edge came with this: if the local original is gone and a
matching derivative has no verified remote row, returning the default
lets WordPress build a guessed bucket URL by taking the verified
original URL and swapping the filename. That guessed URL may happen to
match the real object key, but it bypasses this plugin's "verify
before trust" rule. Fixed in the same resolver path: when the local
original is gone, an unresolved derivative now serves a still-local
derivative if it exists, otherwise falls back to the verified original
URL with constrained display dimensions. It does not trust a guessed
remote derivative URL.

**40. File type in bulk-action confirmation tables.** Requested
directly after the shared review-table popup was already in place.
Decided: every confirmation table keeps the same structure through
the shared `NMOBulkPopup` renderer and gains a middle "File type"
column, populated by each candidate provider through the existing
attachment-file helper instead of each service formatting MIME types
differently. The column is shown for push existing media, retry
failed files, free local disk space, the Media Library bulk push, and
the Media Library remove-local-copy bulk action.

**41. Elementor uploaded SVG icons after local retention.** Elementor's
Icon and Icon Box widgets render uploaded SVG icons through
`Icons_Manager::render_uploaded_svg_icon()`, which calls
`Svg::get_inline_svg($attachment_id)`. That method reads
`_elementor_inline_svg` first, then falls back to `get_attached_file()`
and `file_exists()`. Once this plugin has safely removed the local SVG,
Elementor can return an empty icon even though the verified bucket URL
is public and the Media Library attachment box shows it correctly.

Decided: keep this in the existing render-time resolver rather than a
new integration layer. `AttachmentUrlResolver` now filters only
Elementor's exact `_elementor_inline_svg` post-meta lookup, only for
SVG attachments, only when the local file is gone and the matching
`network_media_object_files` row is verified. It fetches the public
bucket URL server-side and returns the SVG body for Elementor to
sanitize through its normal `Svg::get_inline_svg()` path. Normal
attachment URLs, images, non-SVG media, and unrelated post meta are
unchanged.

**42. Direct uploads URLs embedded in page content.** Direct links to
Media Library files placed into page content, text widgets, Elementor
rendered content, or inline JavaScript strings bypass
`wp_get_attachment_url()`, `image_downsize()`, and `srcset` filters.
After local retention removes the file, those raw
`wp-content/uploads/...` URLs can 404 even though the corresponding
bucket object is verified and public.

Decided: keep this in `AttachmentUrlResolver`, which already owns
frontend render-time serving from verified offload rows. It filters
public rendered content strings and looks for the literal
`/wp-content/uploads/` marker, so absolute URLs, protocol-relative
URLs, root-relative URLs, and slash-escaped JS strings all use the
same path extraction. Each candidate URL is converted back to an
uploads-relative path and resolved through a repository lookup for a
verified current `network_media_object_files` row on the current blog.
If the row is missing, not verified, not current, belongs to another
blog, or the local file still exists, the original URL is left
untouched. Query strings and hash fragments are preserved. The
behavior is controlled by a default-on per-site setting, **Rewrite
embedded uploads links**, so unusual sites can opt out of the broad
content-string scan without disabling the core attachment URL filters
or Elementor SVG metadata fallback.

Follow-up fix: the same broad string rewrite must not run in admin,
AJAX, REST, or Elementor editor/preview contexts. WordPress and
Elementor editors can save their current editor state back to post
content or `_elementor_data`; if a button/link value is rewritten while
the editor is open, the bucket URL becomes stored content instead of
render-time output. A dry-run-by-default repair script,
`scripts/repair-elementor-bucket-upload-links.php`, handles already-
contaminated Elementor JSON by mapping this plugin's tracked verified
bucket URLs back to root-relative uploads URLs.

**43. WordPress retained originals for scaled images.** When WordPress
downscales a large upload, `_wp_attachment_metadata['file']` points at
the generated `*-scaled.*` file and `_wp_attachment_metadata['original_image']`
keeps the untouched upload filename. The Media Library exposes that
untouched file as "Original image" through `wp_get_original_image_url()`.

Found gap: `AttachmentFiles::forAttachment()` only collected the current
metadata `file` plus `sizes[*].file`, so the scaled file and derivatives
were pushed but the retained original image was not. If retention later
removed local files, the Media Library's "Original image" URL could point
at a file that had no verified bucket object.

Decided: keep the fix in `AttachmentFiles`, the existing owner of the
physical file list used by push, cleanup, and review-table sizing. The
current metadata `file` remains the single `original` role because it is
the normal attachment URL target and the durable offload-location marker.
`original_image` is added as another tracked physical file with the
`derivative` role, deduped by relative path and included only when it
exists locally. This pushes and verifies the retained original without
changing the existing "current original" contract. Already-offloaded
scaled images that predate this fix are handled by a dry-run-by-default
repair script, `scripts/repair-scaled-original-images.php`, which pushes
missing retained originals into the same bucket/key scheme as the
verified current attachment file and creates the matching object-file
row. The script defaults to targeted repair (`attachment-id=<id>`) and
requires an explicit `all` argument before scanning a whole site's
metadata.

**44. Dedicated-bucket sites without an assigned bucket.** Dedicated
bucket mode makes a network-level promise that each participating site
has its own bucket. A subsite with no dedicated bucket assigned is not
connected yet, even if the network has credentials and the site's own
"automatic offloading" setting is on.

Decided: connected-site checks belong at the site boundary, not as
late push failures. `NetworkSettings::hasBucketForSite()` is the shared
bucket-mode policy. The per-site admin menu, Media Library offload
status/filter/push/cleanup controls, site-level AJAX handlers, and
automatic upload/edit subscribers all require that policy before
showing controls or creating jobs. In shared mode the shared bucket is
the connection precondition; in dedicated mode the current site's
dedicated bucket is the precondition. Direct requests against hidden
site-level actions fail explicitly instead of enqueueing work that can
only fail later. Pending push jobs created before this guard are not
handled as runtime compatibility inside the dispatcher; the separate
dry-run-by-default `scripts/repair-unconfigured-site-push-jobs.php`
script handles those rows explicitly when needed.

**45. Reconciliation and restoration move from "deliberately out of
scope" to Phase 6.** Raised directly, prompted by two concrete
real-world questions: what actually happens if a bucket object is
deleted outside the plugin while retention already removed the local
copy, and what happens if it's deleted while the local copy is still
there. Tracing both through the real code (`AttachmentUrlResolver`,
`PushAttachmentService`, `OffloadStatusPresenter`) found the same root
cause behind both: this plugin verifies a file once, at push time, and
never again — nothing anywhere re-checks the bucket afterward. That's
correct and deliberate for normal operation (re-checking on every page
render would be its own cost and its own failure mode), but it means
an external deletion on either side is invisible until something else
goes looking for it, and today nothing does.

`00-OVERVIEW.md` originally ruled out "reconciliation, restoration" by
name, grouped with migration between buckets as the same kind of
not-asked-for scope. Revisited: migration between buckets really is a
distinct, nobody-asked-for feature (moving already-offloaded files to
a *different* bucket). Detecting and repairing drift against the
*same* bucket is a different thing — it directly protects the Core
Promise's own "only a verified remote copy is ever trusted," which
degrades silently without it. Decided: split the two apart, keep
migration between buckets excluded, give reconciliation/restoration
their own phase (`06-ROADMAP.md` Phase 6) rather than leaving the
original exclusion standing uncorrected next to code that now
contradicts it.

**46. Attachment-delete bucket cleanup moves onto the queue, and
becomes visible when it fails.** Two gaps found by tracing the real
WordPress deletion order (`wp_delete_attachment()` in
`wp-includes/post.php`) against `DeleteAttachmentSubscriber`:

- `delete_attachment` fires before WordPress deletes postmeta, before
  it deletes the post row, and before it unlinks any local file —
  `DeleteAttachmentSubscriber::deleteRemoteFiles()` was making a
  synchronous bucket call, per file, per revision, inside that single
  admin request, with no bound on how many attachments a bulk delete
  might include at once.
- A failed remote delete called `recordRemoteDeleteFailure()`, which
  only ever set `last_error_code`/`last_error_message` on the
  `network_media_objects` row — but `handle()` unconditionally calls
  `markDeletedLocally()` right after, flipping `status` to
  `deleted_locally`. `MediaObjectRepository::findFailedForSite()`
  (the "Needs attention" table's only data source) matches
  `status = 'failed'` only, so this failure was recorded but never
  actually shown anywhere — the WordPress attachment it described was
  already gone from the Media Library too, so there was no remaining
  screen that would have surfaced it even indirectly.

Decided: route the remote cleanup through a new `delete_remote_files`
job instead of calling `SpacesClient` directly from the hook.
`DeleteAttachmentSubscriber::handle()` now only enqueues the job (via
the existing `MediaJobRepository::create()`, which already dedupes
against a pending/processing job for the same target) and calls
`markDeletedLocally()` — no network call in the request thread at all.
The job needs neither a local file nor a live WordPress post, since
everything it acts on (object keys, bucket names) already lives in
`network_media_object_files`; `JobDispatcher::isStale()`'s existing
revision check is sufficient staleness protection, unchanged.

For visibility: broadened `findFailedForSite()`'s query to also return
`deleted_locally` rows carrying a `remote_delete_failed` last error
code, and the "Needs attention" table's per-row action is now
determined by which case a row is, not hardcoded to "Push to bucket" —
a `deleted_locally` row gets a **Retry delete** action (re-enqueues
`delete_remote_files`) instead of a push link, since there's no
attachment left to push. Its File column falls back to a label naming
the attachment as deleted (rather than the existing bare `#123`
fallback, which would otherwise look identical to a row for an
attachment that still exists). Chosen over a second, parallel table
because the information shape (what broke, why, retry) is identical to
what "Needs attention" already shows — a second table would have meant
a second half-implementation of the exact same thing `09-CODING-
STANDARDS.md` already warns against.

**47. The per-site audit, and "pull media back to server."** Both
requested directly, and designed together since they share the same
underlying check and the same repair direction (bucket → local).

**What the audit checks, and why only the main file.** `has_local_copy`,
`OffloadLocationMeta`, and `LocalCopyReconciler` all already only ever
track/check the attachment's main file, never each derivative
individually — established precedent, not a new decision, kept for the
same reason it was kept everywhere else: checking every derivative
against the bucket is real extra cost (one `head()` call per file, not
per attachment) for a question the main-file check already answers
well enough in practice. Confirmed directly rather than assumed: a
derivative deleted from the bucket on its own, main file untouched,
is a real blind spot this audit does not catch — accepted as
consistent with the rest of the plugin's existing scope, not
discovered and then ignored.

**The four outcomes, and why two of them need no button.** Per
attachment, the audit compares local `file_exists()` against a bucket
`head()` for the main file only:

- Local present, bucket present: nothing wrong, no row shown.
- Local gone, bucket present: `AttachmentUrlResolver::resolve()`
  already serves the bucket URL automatically the moment
  `file_exists()` is false — confirmed directly, not assumed — so nothing
  is actually broken. The only drift is `has_local_copy` possibly
  still saying `true`. Corrected silently via the existing
  `MediaObjectRepository::updateHasLocalCopy()`, no finding shown, no
  button needed.
- Local present, bucket gone: initially scoped as a new status needing
  a dedicated "Re-push" button and pill wording. Simplified directly:
  `local_only` is already the exact status this attachment needs to be
  in — it already renders as "Not yet pushed" and already surfaces
  "Push to bucket" on every existing surface (row action, Grid popup,
  edit screen, and the per-site "push existing media" count). Reusing
  it outright avoids a new status, a new pill, and a new button.
  One real correctness gap found while working through this
  simplification: `MediaObjectFileRepository::upsertPending()` returns
  an existing row as-is when one's already there for the same
  `(media_object_id, revision, relative_local_path)` — flipping only
  the `network_media_objects` row back to `local_only` would leave
  that file's own row at `status = 'verified'`, and
  `PushAttachmentService::push()` skips any row that's already
  verified. Clicking "Push to bucket" again would therefore silently
  do nothing — no upload, no re-verification — and then still report
  success. Fixed by having the audit also reset every one of that
  media object's current-revision file rows via the existing
  `MediaObjectFileRepository::markFailed()` (not just the main file's
  row, since the push loop re-pushes the whole current file set
  together), so the next push genuinely re-uploads instead of trusting
  a stale verified flag. No new repository method needed either way —
  `markLocalOnly()` and `markFailed()` both already existed for other
  callers.
- Local gone, bucket gone: an orphan this plugin cannot repair from
  either side. Status becomes `missing` (new value, see
  `01-ARCHITECTURE-AND-DATA.md` §3), surfaced with a **Remove
  attachment** action that calls WordPress's own
  `wp_delete_attachment()` after a confirmation — chosen over just
  clearing this plugin's own tracking row, since an attachment backed
  by nothing, anywhere, isn't something worth continuing to manage as
  if it were still real media.

**Trigger and scope.** On-demand button only, no scheduled cron run —
requested directly. No per-run scoping either (every offloaded
attachment is checked every time, not just ones touched since a
previous run) — also requested directly, since the whole point is
catching drift this plugin has no other way of knowing about; a "only
check what's changed" filter would need exactly the kind of change-
tracking state that doesn't exist and isn't being added for this.
Implemented as an `audit_attachment` job per attachment, through the
existing `BatchJobRunner` review-table-then-progress-popup, not a new
polling mechanism.

**Pull media back to server.** The mirror action: for every offloaded
attachment, download any file verified in the bucket but missing
locally, to its original relative path, via a new
`Storage\SpacesClient::get()` method (the one genuinely new piece of
infrastructure this phase needs). Confirmed directly: never touches
the bucket copy, matching "Free local disk space"'s own promise in
reverse. Needs no bookkeeping beyond `has_local_copy` correction — the
restored bytes are identical to what the existing, still-verified
`network_media_object_files` row already describes, so unlike the
"local present, bucket gone" case above, there is no stale verified
flag to reset here.

**48. Regenerate missing derivatives — reusing the existing edit/
revision machinery instead of building new sync logic.** Requested
directly, together with the explicit observation that some of what a
derivative regeneration tool would fix might already be sitting safely
in the bucket, and shouldn't be redone from scratch just because it's
missing locally.

Decided: prefer restoring over regenerating whenever possible. A
derivative pulled from a verified bucket copy is guaranteed
byte-identical; one regenerated from the original via WordPress's own
image-sizing is a best-effort re-creation that can differ from what
was previously verified (encoder/library/version differences
producing different bytes from the same source), and doing that work
at all is wasted if an exact copy was recoverable for free. So, per
missing derivative: check for a verified `network_media_object_files`
row at that relative path first and pull it down (shares the same
`SpacesClient::get()` #47 already needs); only call WordPress's own
`wp_generate_attachment_metadata()` for the attachment when nothing
recoverable exists in the bucket either.

The regeneration half needs no new re-sync logic of its own, found
while tracing how `wp_generate_attachment_metadata()`'s own metadata
write already behaves in this codebase:
`AttachmentEditedSubscriber` already hooks `wp_update_attachment_metadata`
(added in Phase 5 for Safety Rule 11) and, on any real metadata change,
bumps the media object's revision and enqueues a fresh `push_attachment`
job for the whole current file set. Calling WordPress's native
regenerate function triggers that exact write, so the newly-created
derivative gets picked up and pushed automatically by code that
already exists for an unrelated reason — no new "did regeneration
produce something that needs re-verifying" logic needed, and no risk
of the same stale-verified-row problem #47 found, since a genuine
revision bump (not a same-revision reset) is what already protects
every other edit path in this plugin.

**Correction found while implementing, not assumed from documentation:**
`wp_generate_attachment_metadata()` does not regenerate only the
missing size(s). Reading `wp-admin/includes/image.php` directly:
`wp_create_image_subsizes()` saves a fresh metadata row with an empty
`sizes` array (line ~395) *before* generating anything, so
`_wp_make_subsizes()`'s own "skip a size whose name already exists in
`$image_meta['sizes']`" check (its literal purpose, per that
function's comment) never has anything to skip when called this way —
every currently-registered size is recreated from the original, every
time, not just the one(s) found missing. There is no core entry point
for "regenerate only this specific missing size" short of
reimplementing `_wp_make_subsizes()`'s own internals (crop/priority
handling, mime-specific editor calls), which would be exactly the
"reinventing behavior WordPress core already provides" `09-CODING-
STANDARDS.md` warns against. Accepted as a bounded, known cost instead:
regenerating only runs when at least one derivative is confirmed
missing and unrecoverable from the bucket, and redoing every current
size from the original is still correct — just not minimal CPU work.
Also found while implementing: `wp_generate_attachment_metadata()`
lives in `wp-admin/includes/image.php`, which is not loaded outside
`wp-admin` — a cron-dispatched job runs through neither `wp-admin.php`
nor `admin-ajax.php`, so the usual implicit availability a plugin
running inside wp-admin takes for granted does not hold here. Guarded
with an explicit `require_once` (image.php, file.php, media.php — the
standard trio for generating attachment metadata outside wp-admin)
behind a `function_exists()` check, same defensive style already used
elsewhere in this codebase (`AttachmentUrlResolver`'s
`function_exists('remove_filter')` guards).

Scoped to attachments this plugin already tracks as offloaded, not a
general "fix any attachment's missing thumbnails" utility — decided
directly rather than defaulted, since the broader version is a
different, already-well-served problem (dedicated thumbnail-regeneration
plugins exist for it) and not something this plugin's bucket-safety
focus needs to also own.

**49. Elementor Pro's Custom Fonts stylesheet keeps pointing at local
files after retention removes them.** Reported directly: a site using
Elementor Pro's Custom Fonts feature lost those fonts once their files
were offloaded and the local copy removed, with a broken-looking page
(browser falling back to a system font) and no error anywhere in this
plugin.

Traced to how that feature actually works, not assumed: Elementor Pro
builds one `@font-face` CSS block per saved font and registers it as a
single inline stylesheet via `wp_add_inline_style()` on a
`elementor-pro-custom-fonts` handle — which is why it always prints as
`<style id='elementor-pro-custom-fonts-inline-css'>`, the literal id
reported. That CSS is assembled once, when the font is saved, not
rebuilt on every page load — so it never calls
`wp_get_attachment_url()` (or anything else this plugin's own
`AttachmentUrlResolver::filterAttachmentUrl()` could intercept) at
render time. The URLs baked into it are just as static as a direct
`/wp-content/uploads/` link hardcoded into post content — confirmed
against a public GitHub issue on Elementor's own tracker describing
the same static-URL behavior for this exact feature.

Decided: this is the same problem `AttachmentUrlResolver`'s embedded-
content-URL rewriter (#42) already solves, just in a `<style>` block
WordPress prints directly rather than in `the_content` or a widget.
Reusing that rewriter outright — new setting, new status, or new UI —
avoids a second implementation of the same uploads-URL-to-bucket-URL
logic. The one piece that doesn't already exist: a way to intercept
this specific inline stylesheet before WordPress prints it. Core's own
`WP_Styles::print_inline_style()` has no filter on the raw CSS before
it's echoed, so instead of patching core behavior or guessing
Elementor Pro's own internal hook names, `AttachmentUrlResolver` now
hooks the well-defined, version-stable `wp_print_styles` action — which
`wp_print_styles()` (the function WordPress itself hooks to `wp_head`
at priority 8) fires immediately before it calls `$wp_styles->do_items()`
and actually prints anything — at `PHP_INT_MAX`, so it always runs
after every enqueue-time hook (Elementor Pro's included) has already
registered its inline style data, and rewrites
`wp_styles()->registered['elementor-pro-custom-fonts']->extra['after']`
in place before it's printed. Gated behind the same per-site "Rewrite
embedded uploads links" setting (and the same admin/AJAX/REST/editor
exclusions) the rest of the content rewriter already uses — this is
the same kind of rewrite, so it gets the same off-switch rather than a
second one.

Found while implementing, not assumed: the existing rewriter's regex
excluded `(` from the characters allowed to immediately precede a
match, and excluded quotes/angle-brackets/whitespace (but not `)`)
from the path itself — both correct for the post-content/widget/JSON
cases it was built for, but wrong for an unquoted CSS reference like
`url(/wp-content/uploads/font.woff2)`, where `(` is the only thing
before the path and `)` immediately follows it with no delimiter in
between. Fixed by also excluding `(` and `)` from both — safe for every
existing case too, since WordPress's own `sanitize_file_name()` strips
parens from every uploaded filename, so neither character can ever be
part of a real uploads path this plugin would need to match.

**50. Phase 6 verified live against a real WordPress multisite install
and a real, disposable DigitalOcean Spaces bucket** (`spacestest`,
`nyc3`), driving every action through its real wp-admin entry point
(`admin-post.php`/`admin-ajax.php` with genuine auth cookies and
nonces, not a direct method call), with independent out-of-band checks
against the real bucket (a standalone script reusing the plugin's own
`NetworkSettingsRepository`/`SpacesEndpoint` for credentials, calling
the AWS SDK directly so verification never trusted the plugin's own
report of its own success) and direct database/filesystem inspection
for ground truth:

- **Audit — local gone, bucket present.** Deleted a pushed test file
  from local disk only. Audit left `status` at `offloaded` and
  silently corrected `has_local_copy` to `0`, exactly as designed —
  no "Needs attention" row, nothing visibly changed in the UI beyond
  the status pill losing "local copy intact."
- **Audit — bucket gone, local present** (the fix this phase's design
  discussion centered on). Deleted the bucket object directly via the
  AWS SDK, bypassing the plugin entirely. Audit reverted the object to
  `local_only` *and* reset its file row(s) off `verified` — confirmed
  the second half actually matters: clicking "Push to bucket"
  afterward produced a genuinely new upload (new verified `ETag` in
  the database) and the object was independently confirmed present in
  the bucket again, not a silent no-op wearing a success message. This
  is the exact bug found and fixed during design (`#47`); live testing
  confirms the fix holds against a real bucket, not just the unit test.
- **Audit — both gone.** Found this case for free, not manufactured:
  a real pre-existing attachment pushed to a bucket from before the
  disposable bucket was swapped in correctly came back `missing` (its
  bucket genuinely still existed and was reachable; the object itself
  was genuinely gone). Every one of its file rows was marked `missing`
  too. **Remove attachment** force-deleted it via the real
  `delete_attachment` flow; `DeleteAttachmentSubscriber` correctly
  enqueued a `delete_remote_files` job for it despite having nothing
  left to actually delete — `DeleteRemoteFilesService` found zero
  `verified` rows and completed the job as `done` in one attempt with
  no wasted bucket call, confirming the file-row `missing` marking
  added during this phase's design does what it was meant to.
- **Pull media back to server.** Deleted a verified file from local
  disk only; pull restored it with an MD5 identical to the bucket
  object's own ETag — a genuine byte-for-byte restore, not a
  regeneration that happened to match.
- **Regenerate missing derivatives**, both of its paths in one pass on
  the same attachment: one derivative deleted locally only (bucket
  copy left alone) came back byte-identical, confirming it was pulled,
  not regenerated; a second derivative deleted from *both* sides came
  back through WordPress's own `wp_generate_attachment_metadata()`
  fallback. Confirmed the fallback genuinely ran (not a lucky
  pre-existing file) via the job/revision history, not just the
  resulting bytes: `current_revision` advanced from 1 to 6 within this
  single regenerate job's own execution, each intermediate
  `push_attachment` job correctly discarded as `stale_revision` except
  the final one, which re-verified the whole file set and the
  regenerated file was independently confirmed back in the bucket
  afterward. This is the same multi-bump-per-request churn already
  documented for ordinary edits (`#24`, `#28`) — the regenerate feature
  inherits it for free by reusing `AttachmentEditedSubscriber` rather
  than needing its own re-sync path, and Safety Rule 7 absorbed it
  exactly as designed, with no corruption and no duplicate uploads.
- **Delete-on-delete queueing.** Both real deletions above (the
  orphaned attachment and the two disposable test attachments)
  enqueued and correctly processed real `delete_remote_files` jobs via
  **Process queue now**, independently confirmed by a direct bucket
  check afterward.

All test attachments, their real bucket objects, and local temp
scripts were removed afterward; only this plugin's own historical
`deleted_locally` tracking rows (by design, never cleaned up
automatically) remain.

**51. Two real bugs found live while forcing the delete-retry failure
path in #50, both reproduced and fixed.** Forcing a genuine
`delete_remote_files` failure (a disposable client with deliberately
wrong credentials — real stored credentials were never mutated,
contrary to how this was first proposed; see the correction below)
needed an attachment that had already been pushed, then deleted — and
doing that by hand surfaced two gaps neither Phase 6's design nor its
own live-testing pass had exercised:

- **A leftover pending job can resurrect a deleted attachment's
  status.** Reproduced directly: upload a file (auto-queues a
  `push_attachment` job), push it manually before cron ever claims
  that job (leaving it `pending`, unconsumed — an entirely ordinary
  sequence, not a contrived one), then delete the attachment. Nothing
  cancelled the leftover job. `JobDispatcher::isStale()` only compares
  revision numbers, and the attachment's revision never changed, so the
  leftover job wasn't caught as stale either. Once claimed, it ran
  `PushAttachmentService::push()` against a `wp_get_attachment_metadata()`
  call for a post that no longer exists, got `no_local_file` (a
  permanent error code), and `JobDispatcher::processPushJob()`'s
  failure branch called `markFailed()` on the media object —
  overwriting the `deleted_locally` status `DeleteAttachmentSubscriber`
  had already set, back to `failed`. Visible, confusing consequence:
  the "Needs attention" row for that attachment showed the generic
  `#<id>` fallback label instead of "(deleted)," and a "Retry" link
  that pushes — pointing at a post that no longer exists, so clicking
  it hit `wp_die('Invalid attachment.')`, a dead end — instead of the
  correct "Retry delete." Fixed: `DeleteAttachmentSubscriber::handle()`
  now calls the existing `MediaJobRepository::deletePendingForMediaObjects()`
  (already built for `BatchJobRunner::stop()`, reused here as-is) to
  cancel any other job still `pending` for that media object, before
  creating the delete job — ordered that way specifically so the
  cleanup call can't cancel the very delete job it's about to create.
  This generalizes past the one job type that happened to trigger it:
  any job type left dangling before a deletion (not just
  `push_attachment`) is now cancelled the same way. A job already
  `processing` at the exact instant of deletion is deliberately left
  alone to finish, same as `BatchJobRunner::stop()`'s own reasoning —
  an acceptably narrow residual race, not solved here, consistent with
  the similar unsolved race already accepted in #24.
- **A successful delete-retry never cleared the earlier failure note.**
  Once `delete_remote_files` finally succeeded after one or more failed
  attempts, `last_error_code`/`last_error_message` from the earlier
  failure were never cleared — `recordRemoteDeleteFailure()` had a
  write path but no corresponding clear, so a fully-resolved deletion
  kept matching `findFailedForSite()`'s `(status = 'deleted_locally'
  AND last_error_code = 'remote_delete_failed')` branch forever,
  showing in "Needs attention" with a "Retry delete" that would only
  ever re-succeed as a silent no-op. Fixed: a new
  `MediaObjectRepository::clearRemoteDeleteFailure()`, the direct
  counterpart to `recordRemoteDeleteFailure()`, called from
  `DeleteRemoteFilesService::delete()` on both of its success paths
  (nothing left to delete, and everything just deleted successfully) —
  mirrors how `markOffloaded()` already clears the same two columns on
  its own success path.

**Correction to how this was proposed, caught before acting on it:**
the live-testing report that led to this finding said real stored
credentials would be mutated and restored. Implemented more safely
instead, without being asked to reconsider: the real encrypted
`secret_key` column was backed up as an opaque ciphertext blob (never
decrypted, never displayed) before any change, corrupted with a fresh
ciphertext produced by the plugin's own `Secrets::encrypt()` (so it
decrypts to a wrong-but-valid string rather than failing decryption
outright — a genuine "credentials present but rejected" condition, not
a "credentials not configured" one), and restored by writing back the
exact backed-up bytes rather than re-deriving or retyping anything —
verified byte-for-byte equal afterward, then verified a real
`headBucket` call succeeds again. This sidesteps the exact failure mode
#27 already warned about (a crash between corrupting and restoring
leaving production credentials broken) by making the restore step not
depend on remembering or recomputing a secret at all.

Both fixes verified live end to end, separately from the original
failure-path test: uploaded and manually pushed a file (recreating the
dangling-job precondition exactly), deleted it, and confirmed the
leftover `push_attachment` job was gone immediately after deletion
(not merely stale-discarded later), the media object reached
`deleted_locally` with both error columns `NULL`, the real bucket
object was independently confirmed gone, and the attachment did not
appear in "Needs attention" at all. Full PHPUnit suite green throughout
(66 tests).

**52. Direct uploads URLs 404 once local retention removes the file —
raised directly: already-sent emails referencing the original file
URL.** Everything #42 and #49 already cover (post content, widgets,
Elementor rendered content, inline JS, the Custom Fonts stylesheet)
only rewrites a URL that's actually rendered through WordPress at some
point. A URL that's never rendered again — most importantly, one
already baked into an email sent before the file was offloaded — has
no render pass for any of those filters to intercept. Once the local
file is gone, a direct request for it just 404s, with nothing in this
plugin ever getting a chance to redirect it.

Confirmed before building anything: on this site's real nginx config
(`error_page 404 = @wperror` rewriting through to `index.php`, the
same standard pattern Apache's `.htaccess` achieves with
`RewriteCond %{REQUEST_FILENAME} !-f`), a request for a uploads file
that no longer exists on disk really does reach WordPress's PHP layer
rather than being short-circuited by the webserver itself — confirmed
live via `X-Powered-By` and a fully themed 404 page, not assumed.

Decided: a new `AttachmentUrlResolver::redirectMissingUploadToBucket()`
hooked to `template_redirect`, gated on `is_404()` so it only ever runs
once WordPress has already failed to match anything else — it never
competes with a real page, attachment page, or any other 404 handler.
Extracts the request path's uploads-relative portion the same way
`wp_get_upload_dir()['baseurl']` is used everywhere else in this class,
and resolves it through the exact same `resolveRelativePath()` the
embedded-content rewriter (#42) already uses — no second lookup path,
no second definition of "is this file actually verified and gone
locally." Deliberately **not** gated behind the "Rewrite embedded
uploads links" per-site setting: that setting is about not rewriting
rendered page content under an editor's feet (the real risk #42's
follow-up fix found), which has nothing to do with a URL nobody is
editing — there's no scenario where fixing a dead direct link is
unwanted. Issues a real `wp_redirect()` (not `wp_safe_redirect()`,
which would reject the bucket's own host as unrecognized and silently
send the visitor to `home_url()` instead — the opposite of the point)
with a 302, matching this plugin's existing position of never baking
in a permanent assumption about where a file lives (`plan/
07-OPEN-QUESTIONS.md`'s own established stance via #26/#34's "pin what
was true at push time, don't re-promise it forever").

Checked directly rather than assumed, after an initial concern that
only a 301 redirect is reliable for email clients: no evidence supports
that distinction. The one real, documented email-client redirect
compatibility problem is with 308 (and by extension 307) specifically
— some clients' HTTP stacks mishandle those newer, method-preserving
codes — and the documented fix for that is itself "use 301 or 302,"
treated as interchangeable. Gmail and Yahoo both proxy and cache
images server-side regardless of redirect type (observed around 72
hours for a successful fetch, reportedly much longer for a cached
failure) — a real operational factor, but orthogonal to 301 vs. 302.

Verified live end to end: created a real attachment, pushed it through
`PushAttachmentService` to the real `spacestest` bucket (original plus
two derivative sizes), removed all three local files the same way
retention cleanup does (`LocalFileRemover::remove()`), then requested
each raw `/wp-content/uploads/...` URL directly over HTTP with no
admin session. Both the original and the derivative returned `302`
with `Location` pointing at the correct bucket URL; following the
redirect returned a real `200` with the correct content type and the
exact uploaded byte count. A third request for a path this plugin
never tracked was confirmed to still fall through to WordPress's
normal themed 404, unmodified. 6 new PHPUnit tests added (72 total,
all green).

**Follow-up, found deploying this to a real Apache Multisite install:**
the fix above didn't fire at all in production — a direct request for a
missing uploads file returned Apache's own bare default 404, not
WordPress's, meaning `redirectMissingUploadToBucket()` never ran. Root
cause confirmed by reading the live `.htaccess` directly (not guessed):
WordPress core's own standard Multisite rewrite block contains

```
RewriteRule ^(wp-(content|admin|includes).*) $1 [L]
```

with no file-existence check of its own, and no `.htaccess` edit this
plugin makes on its own — it ships no `.htaccess` changes at all. Any
request under `wp-content/`, `wp-admin/`, or `wp-includes/` that
doesn't physically exist on disk matches this rule, which stops
rewrite processing (`[L]`) before ever reaching the block's own final
`RewriteRule . index.php [L]` catch-all. Confirmed this predates the
plugin entirely and isn't specific to offloaded files: a currently-
rendered, never-offloaded icon referenced in the live site's own
Elementor CSS (`-webkit-mask: url(...)`) hit the identical wall.

Fix is a one-line `.htaccess` addition, scoped to `wp-content/uploads/`
only, inserted immediately before the rule above (inside the site's
existing `MULTISITE_HTACCESS_START`/`END` block):

```
RewriteRule ^wp-content/uploads/ index.php [L]
```

Deliberately not a blanket fix (adding the existence check to the
`wp-(content|admin|includes)` rule itself instead): that would route
every nonexistent path under `wp-content/plugins`, `wp-content/themes`,
`wp-admin`, and `wp-includes` through a full WordPress bootstrap
instead of an instant Apache 404 — exactly the paths vulnerability
scanners probe constantly. Scoping the new rule to uploads only gets
the redirect working with zero change to that attack surface anywhere
else. Full writeup and a ready-to-adapt reference block live in
`.htaccess-example` in the plugin root.

Also found during this rollout: Cloudways-style stacks front the
origin with Varnish. Once a URL has been requested and cached as a
404, it keeps serving that cached 404 after the `.htaccess` fix lands,
until the cache entry expires or is purged — confirmed live (a cache-
busted request to the same URL immediately returned the correct `302`
while the unmodified URL kept serving the stale cached `404`). Not
something this plugin can fix or detect; worth knowing when verifying
a fix like this against a cached production site; a cache purge
(hosting panel or `PURGE` request, where allowed) is required to see
the corrected behavior on a URL that was already hit and cached as
missing.

**53. Backup and point-in-time recovery for offloaded media — moves to
Phase 7.** Raised directly: this plugin's entire value proposition is
removing the local copy once a file is verified in the bucket, but
nothing in this plan backs up the bucket itself. The live site's own
server backup (Cloudways, in this case) only covers local disk and the
database — once retention removes a file locally, that file has
exactly one copy anywhere, with no way to recover it if it's ever lost
from the bucket side (a bad bulk delete, a compromised key, provider-
side data loss). The ask, stated directly: the ability to restore both
the site and the bucket to a specific past point together, the same
way restoring a server backup already works — not just protection
against the bucket disappearing outright.

**Why this isn't just "turn on bucket versioning."** Investigated
directly before designing anything else, since DigitalOcean Spaces does
support S3-style versioning. Versioning keeps every past version of
every object, but gives no way to say "put the whole bucket back to how
it looked at a specific time" — AWS doesn't offer that for S3 either.
Reconstructing a point in time from version history means walking every
object's version list, which direction third-party tools like
`s3-pit-restore` exist for. More importantly, versioning does not by
itself solve "restore to yesterday" the way the site's own backup
already does — that needs a dated snapshot a restore can be applied
against directly, which is what this design builds instead.

**Why not an external sync tool (`rclone sync --backup-dir`), run
outside the plugin.** This was the first design explored, and it's a
real, workable pattern: a nightly job syncs the live bucket to a
separate backup bucket, moving anything changed or deleted that day
into a dated folder first rather than discarding it — restoring to a
past day means applying that day's folder in reverse. Rejected as
*infrastructure*, not as a technique: it needs a real binary and system
cron on a box with Spaces access, which contradicts this plugin's own
"no infra beyond WordPress itself" principle — the same principle
already on record for why WP-CLI is explicitly out of scope
(`NetworkSettingsController`'s "Process queue now" button exists
specifically because most admins on a managed host can't set up a real
crontab). Decided directly: build backup as a feature of the plugin
itself — a new phase, not external tooling the plugin merely needs to
stay compatible with — reusing the exact dated-folder-on-change idea
above, implemented natively.

**No new library needed for the sync itself.** `aws/aws-sdk-php` (the
plugin's existing, only storage dependency, already wrapped by
`SpacesClient`) supports a server-side `CopyObject` call — DigitalOcean
copies the bytes bucket-to-bucket on its own infrastructure, nothing
routes through the WordPress server. `SpacesClient` gains one new
method alongside `put()`/`head()`/`delete()`/`get()`, the same shape as
Phase 6's own single addition (`01-ARCHITECTURE-AND-DATA.md` §5).

**Why this is driven by this plugin's own manifest, not a bucket diff.**
A generic sync (rclone included) has to list both buckets and compare
them to find what changed — real work, and it can't tell "this file
changed" from "this file was deleted and a different file happens to
share old bytes" without guessing. This plugin already knows, per file,
exactly when it was pushed, verified, and superseded
(`network_media_object_files`) — there is nothing to diff. The backup
job acts on specific rows the plugin already knows need backing up, the
same way `push_attachment`/`pull_attachment`/`regenerate_derivatives`
already act on specific rows rather than rescanning anything.

**One trigger, not two.** An earlier pass considered an immediate
backup for a superseded file (Safety Rule 3 — "replace before delete"
— seemed to demand it) plus a separate scheduled backup for everything
else. Dropped: a file about to be superseded doesn't need backing up
*that instant*. It only needs to be backed up before it's actually
removed from the live bucket, and "before the next scheduled sweep"
already satisfies that, since the sweep is also what performs the
removal. There's no case where the live copy goes away faster than the
schedule gets to it. One trigger, one sweep, for everything.

**Marking `obsolete` is itself conditional on backup being configured —
this is the important part.** If no backup bucket is set, nothing about
today's behavior changes at all: `PushAttachmentService::cleanupSupersededRevisions()`
keeps deleting a superseded revision's files directly, the exact
current code path, not touched. `obsolete` (an object-file status
already named in `01-ARCHITECTURE-AND-DATA.md`'s schema comment but
never actually set by any real code path today — the real code jumps
straight from `verified` to `deleted`) is only ever set when backup is
actually configured — there is no reason to mark anything, or change
any existing behavior, for a network that hasn't turned this on.

```text
A revision is superseded (an edit, a regenerate)
        ↓
Is a backup bucket configured?
  NO  → exactly today's behavior: delete the superseded files directly,
        mark 'deleted' — nothing about this phase changes anything here
  YES → mark 'obsolete' instead of deleting; no bucket action yet
        ↓
      (next scheduled sweep, or "Back up now" if no schedule is set)
        ↓
      CopyObject into backup-bucket/{source}/archive/{date}/{key}
        ↓
      Copy confirmed → live copy deleted, row marked 'deleted'
        (never the reverse order — same "replace before delete"
        guarantee, just satisfied by the sweep instead of immediately)
```

**No new job type, and no use of `network_media_jobs` at all for this
feature.** With one sweep instead of two triggers, the sweep's own
shape is just "find rows matching a condition, act on each, repeat
until none are left" — exactly
`QueueDrainService`'s shape (`JobDispatcher::dispatch()` in a loop), not
`BatchJobRunner`'s (no admin-selected attachment list, nothing to
queue). A `BackupSweepService` queries `network_media_object_files`
directly each tick — `status = 'obsolete'` rows (archive-then-delete)
and `status = 'verified' AND backed_up_at IS NULL` rows (mirror-only,
below) — the same way `QueueDrainService` queries `network_media_jobs`
directly rather than creating new rows to track its own progress. A
file that fails to copy simply stays in its current state and gets
picked up again by the next sweep tick — the query itself is the retry,
no attempt-counting needed.

**Newly-verified files get mirrored on the same sweep, not archived.**
A file that just verified for the first time isn't replacing anything,
so there's nothing to version — it goes to
`backup-bucket/{source}/current/{key}`, not `archive/`. Needs one new
column to avoid re-copying every verified file on every sweep:
`network_media_object_files.backed_up_at` (nullable datetime), set the
moment that row's `current/` copy succeeds — the same "set once, known
for free at the moment it happens" shape as `verified_at`/`has_local_copy`.
The sweep's query for this half is simply `backed_up_at IS NULL`.

**Bucket layout: one backup bucket, namespaced by source bucket name —
confirmed directly.** `backup-bucket/<source-bucket-name>/current/...`
mirrors every file's current location; `backup-bucket/<source-bucket-
name>/archive/<date>/...` holds whatever `current/` held before being
replaced or removed on that date — the `--backup-dir` shape researched
earlier, built with `CopyObject` instead of a shelled-out sync. One
bucket rather than one per site: DigitalOcean bills storage account-
wide (up to 100 buckets) on a single plan regardless of bucket count,
so splitting buckets buys isolation, not cost savings, and one bucket
is simpler to operate for a network with five dedicated buckets today
and room to grow. Confirmed acceptable to run with one bucket; revisit
only if a specific site ever needs contractually separate backup
storage.

**Where configuration lives: `network_media_network_settings`, not
per-site.** Confirmed directly — the backup bucket, retention, and
schedule are one network-wide decision, the same reasoning already
applied to credentials and bucket mode in `03-MULTISITE-AND-STORAGE.md`
§1. New columns: `backup_bucket_name`, `backup_retention_days`
(**confirmed default: 30**, the Cloudways reference point), and
`backup_scheduled_hour` (nullable; null means no automatic schedule —
see below for what that means for the manual button). No separate
on/off column — see below.

**"Back up now" only appears when no schedule is set — confirmed
directly, a real divergence from "Process queue now."** Unlike the
queue (which always benefits from a same-visit nudge regardless of
cron), a configured schedule here is trusted to be sufficient on its
own — the button only shows when `backup_scheduled_hour` is null,
making it the only way to trigger a sweep rather than a redundant
same-visit convenience alongside an existing schedule. If backup is
enabled with no schedule configured, the button is also the only thing
that ever clears an `obsolete` row — worth knowing, since that means a
"backup enabled, no schedule, button never clicked" network behaves
like backup was never turned on for cleanup purposes, just slower to
notice.

**Retention pruning doesn't fit the per-attachment job shape, and
that's fine.** Deleting `archive/<date>/` folders older than
`backup_retention_days` isn't about any one media object — it's bucket-
wide maintenance, the same category as `reclaimStaleLocks()` or
`SiteDeletedSubscriber`'s cleanup, neither of which goes through
`network_media_jobs` either. Pruning runs directly from the same sweep,
not as a job of any kind.

**No separate `backup_enabled` column — dropped after review.** Every
other "is this configured" check in this plugin is "is the bucket name
set" (`NetworkSettings::hasBucketForSite()`), never a name field plus
its own toggle. `backup_bucket_name !== ''` is the enablement signal on
its own, same as everywhere else. One fewer setting, no behavior lost.

**Restore to any past run, not just the most recent.** An earlier pass
scoped this to the latest run only, treating an older restore as a
day-by-day chain of undos (walk backward through every `archive/`
folder between now and the target date, reversing each in turn) — real,
but real complexity, and not what was asked for. This plugin already
has something a generic bucket backup tool doesn't: a per-revision row
with real timestamps for exactly when each file became live and when it
stopped being. That turns "what should exist as of any arbitrary past
moment" into one direct query per bucket, not a replay:

- **Remove**: any `network_media_object_files` row still live today
  whose `created_at` is *after* the chosen restore point — it didn't
  exist yet at that moment.
- **Bring back**: any row now `obsolete`/`deleted` whose `created_at`
  is at or before the restore point and whose own superseded-at/
  deleted-at moment is *after* it — that row was the live, correct file
  at that exact instant.
- **Leave alone**: everything else — already correct before the
  restore point, unchanged since.

Restoring to last month costs the same query shape as restoring to
yesterday. This needs one more column found while working this out:
**`network_media_object_files.archived_at`** (nullable datetime,
alongside `backed_up_at`), set the moment an obsolete file's archive
copy succeeds — it's what tells a restore exactly which
`archive/<date>/` folder holds that row's bytes, rather than guessing
from `updated_at`.

**Restore is scoped to one bucket at a time, not the whole network.**
The original ask was restoring *a site* — singular, one problem, not
every site's bucket at once. Since the archive layout is already
namespaced per source bucket, a restore picks one bucket (one site, in
dedicated mode) and a run, not "restore everything." Worth being
explicit that this restores the **bucket only** — the matching
WordPress/database state for that same moment comes from the admin's
own separate server backup restore (Cloudways, in this case); this
plugin has no way to roll that back in sync, and isn't trying to — the
two are meant to be paired by whoever's doing the restore, same as the
original ask described.

**A real restore UI, not just a runbook.** The restore side needs its
own catalog to browse, which nothing currently
tracks: a new **`network_media_backup_runs`** table, one row per sweep
(scheduled or manual) — `id`, `started_at`, `completed_at`,
`triggered_by` ('scheduled' | 'manual'), `name`, `note` (nullable,
settable when triggering manually), `files_mirrored`, `files_archived`
(split rather than one combined count, so a row can actually say
something — "14 new, 3 replaced"), and `status`. This is what the
restore popup's review table reads from (bucket, date, name, note)
rather than listing bucket folders live on every page load, the same
"don't rescan external state to render a screen" reasoning already
behind `has_local_copy` and the cached existing-media-push preview.
Picking a bucket and a run opens a plain-language confirmation ("this
will restore N files to their state as of {date} and remove M files
added since — this cannot be undone"), then a progress popup during the
actual restore — the same visual shell every bulk action here uses, but
not a `BatchJobRunner` consumer: there's no admin-selected attachment
list, the two queries above are the whole job.

**Not a WP-CLI command.** Checked directly rather than assumed: this
plugin has no registered `WP_CLI::add_command()` anywhere, and
`NetworkSettingsController` states outright that WP-CLI is explicitly
out of scope, for the same "most admins on a managed host can't use it"
reason driving this whole design. The `scripts/*.php` repair tools are
the one existing exception, and they're framed as optional one-off
fixes for someone who happens to have WP-CLI access — never load-
bearing for normal operation.

**WP-Cron reliability for the scheduled hour — same answer as the push
queue, not a new one.** `QueueHealthNotice` already covers exactly this
shape of gap (visit-triggered cron, no guarantee on a quiet network) by
surfacing it rather than fixing it. Backup gets the same treatment: a
notice, gated the same way, checking whether a run actually completed
within a reasonable window of today's configured hour — not a new
mechanism, a second instance of one that already exists.

**Settled during implementation:**

- **The bucket restore must run before the site's database restore.**
  Found while building the restore queries. This plugin's records (file
  history, `archived_at`, the runs list) live in the WordPress
  database. Restore the database to a past point first and those
  records go back too, so the bucket restore finds nothing to change.
  Run in the other order, the two line up: the bucket matches the
  restore point, then the database does. The confirmation dialog and
  the screen both state the order.
- **Attachment deletion follows the same rule as a superseded
  revision.** Confirmed directly: with backup on, anything leaving the
  live bucket is marked `obsolete` and only deleted once the sweep has
  archived it. The plan originally only described superseded revisions,
  which would have let "also delete from the bucket" bypass backup
  entirely: the exact "bad bulk delete" this phase exists for. Both
  paths now call `DeleteRemoteFilesService::removeFromLiveBucket()`.
- **A restore's "remove" half archives before deleting**, through the
  same `BackupFileCopier::archive()` the sweep uses. A file added since
  the restore point may have no backup copy yet; deleting it outright
  would make a restore the one path in this plugin that can lose a file
  permanently. It also means a later restore to a point after it can
  bring it back.
- **The restore point is the run's `completed_at`.** Only runs inside
  the retention window are offered: every archive copy a restore to run
  T needs was made after T, so it is still there whenever T is.
- **Pruning is listing-based, which needs two more `SpacesClient`
  methods** (`listFolders()`, `deletePrefix()`), not only `copy()`. A
  row-driven prune would miss archives made after the date a site
  database was restored to, since the restored rows no longer know about
  them. Only real `Y-m-d` folders are ever deleted.
- **Two columns beyond the original design on
  `network_media_backup_runs`:** `files_failed` (so a run with failed
  copies reads "completed_with_errors" rather than looking complete),
  and `active` with a `UNIQUE KEY`, the database-level "one run at a
  time" guarantee `09-CODING-STANDARDS.md` requires instead of a
  look-then-insert check.
- **Termination with failures:** each run pages through rows by id (a
  cursor in a site transient), so a file whose copy keeps failing is
  visited once per run and retried by the next, never looped on.
- **Copies are verified by ETag** against the MD5 recorded at push time,
  using a single `CopyObject`, not the SDK's `copy()` helper, which
  switches to multipart copies (different ETag) for large objects.
- **Known, accepted imprecision:** a file brought back by a restore has
  its `archived_at` cleared, since that archive copy is no longer its
  latest history. A later restore to a point between its original
  archiving and the first restore therefore leaves it in place rather
  than removing it. That costs one extra file in the bucket, never a
  missing one.
- **Found while adding the schedule:** `RepositoryWrites::upsertOnUniqueKey()`
  wrote a `null` through `$wpdb->prepare()`, which turns it into `0` or
  `''`. A blank schedule would have been saved as midnight. Nulls are
  now written as SQL `NULL`; the delivery-domain columns, which had the
  same issue, behave the same either way since `DeliveryUrl` treats ''
  and null alike.

**Verified against the real API (2026-10-28).** The open question,
whether `CopyObject` works between two buckets in the same DigitalOcean
account and region, is answered yes, with the MD5 ETag preserved.
`tests/Integration/backup-restore-e2e.php` runs the services against a
throwaway source and backup bucket on temporary tables: mirror,
honest no-op repeat, obsolete-until-archived, archive-then-delete,
restore to an older and a newer run, public reachability without
credentials after restore, a failing copy that is never deleted and
never loops, retention pruning, the cron schedule, and backup-off
behavior. It found one real bug: `backup_runs.status` was `VARCHAR(20)`
and silently truncated `completed_with_errors`; widened in DB version
1.9.1. `tests/Integration/backup-admin-entry-points.php` drives the
same features through `network/edit.php` and `admin-ajax.php` as a
logged-in super admin, from a real upload pushed by "Process queue
now" through a restore, plus the nonce/login/wrong-bucket guards.

**The backup bucket must be in the same region — tested, not assumed.**
Asked directly: what if the backup bucket is in another region? Tested
live with a throwaway `sfo3` bucket against `nyc3`: `CopyObject` into
the other region was refused with `404 NoSuchBucket` whether sent
through the destination's endpoint or the source's, while the same-
region control copy succeeded with the MD5 ETag intact. This matches
DigitalOcean's own docs, which only describe cross-region transfer as
download-and-reupload (e.g. rclone). Cross-region backup would mean
routing every file through the WordPress server; not built, and only
worth revisiting if protection against a whole-region outage is wanted.

What the test exposed was a quiet failure mode. A backup bucket that
can't be reached (another region, a typo, a missing permission) is
safe, since nothing leaves the live bucket without a confirmed copy,
but every run still "finished," so it looked like a working backup.
Closed in three places, all reusing existing pieces:
- **Test Connection** also checks the backup bucket when one is entered
  (`TestConnectionService::checkBackupBucket()`), including refusing a
  live bucket as the backup bucket.
- **Saving** runs the same check against the saved settings and shows a
  one-time error on the redirected page. The save itself still goes
  through: a passing network error shouldn't block a save, and an
  unreachable backup bucket puts no file at risk.
- **The health notice** also warns when the latest finished backup had
  failed copies, with or without a schedule.

**54. Independent code review of Phase 7 (2026-10-29): what it found and
what was done.** Run per `08-WORKING-RULES.md` §5 by a reviewer given
the code only (no plan, README, or conversation). 26 findings. Each was
checked against the code before acting on it.

*Fixed, with a test that fails without the fix* (a mutation check
reintroduced three of these bugs and the new tests caught all of them):

- **A stale `archived_at` could delete a live file with no current
  backup.** `archive()` trusted any recorded archive copy and skipped
  copying. A row that was restored, re-pushed, and superseded again kept
  its old `archived_at`; so did a row whose archive folder had been
  pruned, or whose backup bucket had since changed. Now `archive()`
  looks the recorded copy up and compares its ETag, archives again if it
  isn't there, and `markVerified()` clears `archived_at`/`backed_up_at`.
- **Two rows can share an object key** (a re-uploaded file, or
  `IMAGE_EDIT_OVERWRITE`), so archiving or restoring the older row could
  delete or overwrite a live file belonging to another. Archiving such a
  row now only retires it; a restore skips bringing it back
  (`hasOtherLiveRowForKey()`). The pre-Phase-7 immediate delete
  (`removeFromLiveBucket()` with backup off) has the same exposure and is
  unchanged; see deferred.
- **A second archive of the same key on the same day overwrote the
  first.** Archive keys are now `archive/<date>/<row id>/<key>`. Free to
  change because nothing had shipped.
- **`markArchived()` failing was ignored**, so the live file could be
  deleted with no recorded archive copy for a restore to find. It now
  returns whether the write worked, and the live delete is skipped if it
  didn't.
- **Concurrency.** Cron runs per subsite, so several requests plus an
  open popup could all work one run, turning one real copy into a spurious
  failure and double-counting. `tick()` is now serialised by a MySQL
  `GET_LOCK` (`Support\NamedLock`, released automatically if the request
  dies, scoped to the install). A busy caller does no work; the cron loop
  stops on `busy`. The same lock serialises restore batches, and progress
  is read under it.
- **A restore could be started over a running one** (resetting its
  progress), and a backup could start during a restore. Both are refused.
  A restore's saved progress now expires after 30 idle minutes, not 24
  hours, so an abandoned tab can't hold the scheduled backup off.
- **A run could stay open forever** if backup was turned off mid-run;
  cron now closes it.
- **A live bucket saved as the backup bucket** silently did nothing
  (live files are excluded as sources, yet files were held back from
  deletion). Saving it is now refused: backup stays off and the screen
  says why. One shared message with Test Connection.
- **Changing the backup bucket** left every file marked as mirrored, so
  the new bucket would never be filled. Saving a different bucket now
  clears the mirrored markers, so the next backup mirrors everything.
- **Failures were silent**: caught exceptions are now logged with the
  step, file, and reason; `INSERT IGNORE` failing to start a run is
  logged when no other run explains it.
- **Duplication**: `TestConnectionService` built its clients by hand
  after `SpacesClient::forBucket()` was added to remove exactly that. It
  now goes through `forBucket()`.
- **Tests**: the restore SQL boundaries, batch paging, preview/batch
  conditions agreeing, failed writes (the fake database can now fail),
  stale records, shared keys, and the lock, plus real-bucket cases for
  each scenario above in `backup-restore-e2e.php`.

*Deferred, with reasons:*

- **Timestamps mix timezones** (finding 5). `created_at` is written in
  the pushing subsite's timezone and run times in whichever blog context
  cron runs in; a restore compares them. Correct whenever every site on
  the network uses one timezone, wrong by the offset otherwise. This
  predates Phase 7 for `created_at` (every table uses `current_time()`),
  so a real fix means a policy for the whole plugin, not a patch here.
  **Open: do the production sites share one timezone?**
- **Status-guarded updates** (7): `markDeleted()` etc. update by id only,
  so a push finishing between the sweep's read and its delete could be
  overwritten. The window is the length of one copy and the shared-key
  check narrows it; revisit if it's ever seen.
- **Restore-point gaps** (8): files deleted while backup was off have no
  archive copy, so a restore can't bring them back (it reports what it
  can). `created_at` is when the row was created, not verified. Archive
  times have one-second resolution, so an archive in the same second a
  run finished can land either side. Deleting a site deletes its file
  rows (`SiteDeletedSubscriber`), including their restore history.
- **Cursor in a transient** (12): with an object cache that evicts it, a
  persistently failing row could be revisited and the run not finish.
  The cursor would move onto the run row if this is ever seen.
- **Bucket name validation** (20) and **pruning assumes the backup
  bucket is used only for backups** (21): the setting's help text says
  so; pruning only deletes `Y-m-d` folders under `<x>/archive/`.
- **`removeFromLiveBucket()` with backup off** deletes by key without the
  shared-key check (pre-existing behavior, unchanged).

*Needs a decision (not a bug):* **`current/` is written but never read.**
A restore only reads `archive/`, so it can undo what the plugin itself
removed. It cannot bring back a file removed from the live bucket
outside the plugin (a bad bulk delete in the DigitalOcean dashboard, a
compromised key): those rows stay `verified`, nothing marks them gone,
and no restore query matches them. The mirror in `current/` holds the
copies, but nothing uses them. Part of the original reason for this
phase (`#53`) was exactly that case. **Decided (2026-10-30): the audit
recovers from the backup.** Planned as Phase 7 completion; see #55.

**55. Staging copies, older databases, and recovery from backup: Phase 7
completion plus a new Phase 8 (2026-10-30).** Raised directly after #54:
(1) a file deleted outside the plugin can't come back once its local
copy is gone, even though `current/` holds it, and (2) staging is a copy
of the live database, credentials and bucket settings included, and it
is routinely pushed back to live. Decided directly: the design must not
depend on any one host. It has to work with any staging or backup tool
(host staging, All-in-One WP Migration, LocalWP, host backups), on the
one thing they share: a push or restore replaces the database and the
files.
The full design, the edge-case list, the runbooks and the tests are in
`12-STAGING-AND-DISASTER-RECOVERY.md`.

*Phase placement.* Recovery from backup finishes what Phase 7 was for
(#53's "bad bulk delete" case) and needs nothing from staging handling,
so it is Phase 7 completion and ships in its own commit first. Install
ownership is a new concern that touches every bucket write, so it is its
own phase (8), built on top.

*Approaches considered for staging and rejected:*
- **The network's domain.** Seen directly on this network: after a push
  in either direction, subsites come back as subdomains of the main
  domain until fixed by hand with `wp search-replace`. Cloudways
  documents the same limit.
- **`WP_ENVIRONMENT_TYPE` or a `wp-config.php` constant on its own.**
  Depends on someone setting it on every environment, and some tools
  copy `wp-config.php` values when creating staging. Kept only as an
  optional extra input to the fingerprint.
- **Server hostname.** Can change between requests behind a load
  balancer.
- **Comparing "logs" between staging and live directly** (the first
  suggestion). The two databases are on different servers and can't
  read each other; the bucket is the only shared thing. Comparing
  counters alone also misses a quiet live site, and lets whichever side
  writes first lock the other out. Kept as the sequence number in the
  bucket marker, alongside an owner fingerprint.
- **Letting staging push new uploads.** Keys come from the uploads path,
  so a staging upload can take a key a later live upload needs, which
  then fails as a collision on live.

*Found while reviewing the plan for this (all handled in `12-STAGING-AND-DISASTER-RECOVERY.md`):*
three bucket writes with no content check (backup-off delete,
bring-back, mirror); a 404 from HEAD can't tell a missing file from a
missing bucket, so the audit could mark a whole site missing; an
`obsolete` row whose source is gone fails on every sweep forever; a new
file has a single copy between push and the next backup; an emptied
backup bucket isn't noticed; lock names collide between two installs on
one MySQL server.

*Timezone (#54, finding 5), clarified:* the stored times come from each
subsite's WordPress timezone setting, not the server's clock, so "same
server" doesn't settle it. Open as D4 in
`12-STAGING-AND-DISASTER-RECOVERY.md`.

*Open decisions:* D2 to D5 in `12-STAGING-AND-DISASTER-RECOVERY.md` §7.
D1 (local copies wait for the backup) was decided as recommended and
built with Part A.

*Part A built (2026-10-30).* Everything in A1–A6, with the differences
recorded in `12-STAGING-AND-DISASTER-RECOVERY.md` A8. The main one:
hiding older restore points on every backup bucket change also hid
good ones after switching away and back. The fix records each run's
backup bucket (database version 1.9.2) and offers only runs made with
the current one. Found while extending
`tests/Integration/backup-admin-entry-points.php`, whose restore step
runs after exactly such a switch. The lock-name collision between two
installs on one MySQL server belongs with Part B (E1), where the
install fingerprint it needs is introduced.

*Part A review and browser test (2026-10-30).* An independent review
found that one lost size marked the whole attachment Missing and stopped
it being served, that the re-push path could leave rows `failed`
forever, that an archive with a confirmed copy deleted whatever was at
the key without checking it, that a key holding a different file failed
every backup forever, and that history resets were global. Driving the
screens in Chrome found "Push existing media" counting Missing
attachments. All fixed; see `12-STAGING-AND-DISASTER-RECOVERY.md` A8.

*Decisions (2026-10-30):* D2, D3 and D5 as recommended. D4: every
production subsite uses the same WordPress timezone, so nothing changes.

*Part B built (2026-10-30).* As planned, with the differences recorded
in `12-STAGING-AND-DISASTER-RECOVERY.md` B10. Found while testing it:
- The network screen re-read every bucket's marker four times per load
  (about 16 bucket requests). Markers are now read once per request.
- The backup sweep checked only the backup bucket, so it ran while a
  live bucket was behind; it now checks every bucket it deletes from.
- Loading the network screen on an unclaimed database whose buckets
  already name this install adopts it silently, as B6 intends; the
  browser test checks both that and a real claim.
