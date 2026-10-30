# Architecture and Data Model

## 1. Layering

A basic separation so business rules don't end up duplicated between
the cron processor and the AJAX handler — this is the one
architectural discipline worth keeping even in a small plugin, because
it's cheap to keep and expensive to skip:

```text
WordPress (hooks, admin screens, cron)
        ↓
Application services (the actual push/verify/retention logic)
        ↓
Infrastructure (DigitalOcean Spaces client, database, queue)
```

No formal Domain/Application/Infrastructure/WordPress four-folder
split with pure-PHP isolation rules. That level of ceremony isn't
worth it for a single-provider, no-REST, no-CLI plugin. Instead:

```text
network-media-offload/
├── network-media-offload.php
├── composer.json
├── src/
│   ├── Services/          (the actual use-case logic, one class per action)
│   ├── Storage/           (DigitalOcean Spaces client wrapper)
│   ├── Persistence/       (DB access, migrations, repositories)
│   ├── Queue/             (job table + cron processor)
│   ├── Admin/             (network settings screen, per-site screen)
│   └── Support/           (shared helpers, plugin identity)
├── assets/
├── tests/
└── uninstall.php
```

## 2. The one rule worth keeping from the old architecture

**The exact same Service class does the push, whether it's triggered
by a new upload, the bulk "push existing media" button, or a retry
click.** There is no second copy of "how to push a file" hiding in an
AJAX handler. The AJAX handler and the cron processor both just call
`PushAttachmentService::push($blog_id, $attachment_id)`.

This isn't extra ceremony — it's what prevents the bulk-push button
and the automatic-new-upload path from silently behaving differently
in a way nobody notices until it causes a data problem.

## 3. Database tables

Five tables (four, plus Phase 7's `network_media_backup_runs` in §6).
Not eight.

### `network_media_network_settings` (one row, network-wide)

Set only by the network (super) admin.

```text
id
provider                 (fixed: 'digitalocean_spaces' for now)
region                   (short code, e.g. 'nyc3' — the API endpoint is
                          derived from this: 'https://{region}.digitaloceanspaces.com')
access_key                (encrypted at rest)
secret_key                 (encrypted at rest)
bucket_mode                ('shared' | 'dedicated')
shared_bucket_name         (used when bucket_mode = 'shared')
shared_delivery_domain      (nullable; used when bucket_mode = 'shared')
delete_remote_on_attachment_delete   (bool, default: false)
updated_at
```

`delete_remote_on_attachment_delete` controls whether deleting a
WordPress attachment also deletes its verified files from the bucket.
Network-wide, not per-site — see `04-UPLOAD-AND-QUEUE-FLOW.md` §6 and
`05-ADMIN-UI.md` §2 for the behavior and UI.

`shared_delivery_domain` controls what domain public file URLs are
built from in shared-bucket mode. `null` means "use the DigitalOcean-
provided domain for this bucket" (computed, not stored). A non-null
value means a custom domain has been set instead. See
`03-MULTISITE-AND-STORAGE.md` §5.

### `network_media_site_settings` (one row per site)

```text
id
blog_id
dedicated_bucket_name    (set by network admin, only used in 'dedicated' mode)
dedicated_delivery_domain (nullable, network admin only, only used in 'dedicated' mode)
retention_policy         ('keep_permanently' | 'remove_after_verified')
enabled                  (bool — site admin can pause offloading for their own site)
rewrite_embedded_upload_urls (bool — site admin can disable broad rendered-content URL rewriting)
updated_at
```

Unique on `blog_id`.

Who can edit what:
- `dedicated_bucket_name`, `dedicated_delivery_domain` — network admin
  only.
- `retention_policy`, `enabled`, `rewrite_embedded_upload_urls` — site
  admin, for their own site.

`dedicated_delivery_domain` is the dedicated-mode equivalent of
`shared_delivery_domain` above — `null` means "use the DigitalOcean-
provided domain for this site's bucket."

### `network_media_objects` (one row per attachment, across the whole network)

```text
id
blog_id
attachment_id
current_revision
status                   (local_only | queued | pushing | verifying | offloaded | failed | deleted_locally | missing)
created_at
updated_at
offloaded_at
verified_at
last_error_code
last_error_message
has_local_copy          (nullable bool; only meaningful once status = offloaded — see 07-OPEN-QUESTIONS.md #36)
```

Unique on `(blog_id, attachment_id)`.

`has_local_copy` is a stored, not live, answer to "does the local
original still exist" — set for free at push time (retention removed
it or didn't), corrected by a real `file_exists()` check only when an
admin views that one attachment individually, and never re-scanned
for list-view rendering or the status filter. Backing a "Free local
disk space" button and Bulk Actions entry that retroactively remove
local copies retention alone can't reach (a policy switch only
affects pushes from that point on). Phase 6's per-site audit is the
other place this column gets corrected — across every offloaded
attachment on the site at once, on demand, not only when an admin
opens one attachment individually. See `07-OPEN-QUESTIONS.md` #47.

`missing` (Phase 6) means the audit checked this attachment's main
file against both the local disk and the bucket and found it in
neither place. It's a dead end this plugin cannot self-heal — there is
no copy anywhere to push, pull, or regenerate from — so it's the one
status that surfaces a destructive action (removing the orphaned
WordPress attachment outright) rather than a repair action. See
`07-OPEN-QUESTIONS.md` #47.

### `network_media_object_files` (one row per physical file — current attachment file + each derivative + WordPress-retained original image)

```text
id
media_object_id
revision
relative_local_path
object_key
file_role                (original | derivative)
mime_type
expected_size
remote_size
etag
checksum
status                   (pending | uploading | verifying | verified | failed | obsolete | missing | deleted)
verified_at
created_at
updated_at
```

### `network_media_jobs` (queue)

```text
id
job_type                 (push_attachment | remove_local_copy | delete_remote_files |
                          audit_attachment | pull_attachment | regenerate_derivatives)
blog_id
media_object_id
revision
status                   (pending | processing | done | failed)
attempts
available_at
locked_at
lock_token
last_error_code
last_error_message
created_at
updated_at
```

## 3a. Identification outside these tables

Two small additions, neither a new table, that let an attachment and
its bucket object identify each other without these tables — see
`07-OPEN-QUESTIONS.md` #34 for why:

- **On the bucket object**: `x-amz-meta-attachment-id` /
  `x-amz-meta-blog-id`, set on every push from here on. Forward-only,
  not backfilled onto anything already uploaded.
- **On the WordPress attachment**: `_network_media_offload_location`
  postmeta (`OffloadLocationMeta`) — JSON-encoded bucket name/object
  key/delivery domain for the original file only. Set on every push,
  and backfilled once for everything already offloaded as of 1.5.0.

## 4. Deliberately not in this data model, and why

- **No separate provider-profile table.** One provider, one credential
  set, network-wide — `network_media_network_settings` covers it, plus
  `network_media_site_settings` for per-site bucket name/retention/
  enabled. Splitting "provider connection" from "site binding" into
  two tables only earns its keep once there's more than one provider
  or more than one credential set to reuse across contexts. Neither is
  true here.
- **No manifest table.** The "what files should this attachment have"
  question is answered by reading WordPress's own attachment metadata
  at push time — no separate stored artifact needed.
- **No Operation / Operation Target tables.** Bulk progress is
  computed by counting `network_media_objects` rows by status for the
  site in question. A formal "operation" abstraction is overkill for
  one bulk action (push existing media).
- **One job type per distinct kind of background work, not a split
  for every sub-step of one kind.** `push_attachment` does upload +
  verify as a single job — splitting those two into separate job types
  adds a generality this plugin doesn't need. `remove_local_copy`
  (Phase 5's retroactive cleanup) and Phase 6's `delete_remote_files`,
  `audit_attachment`, `pull_attachment`, and `regenerate_derivatives`
  are each a genuinely different operation against a genuinely
  different target, not a finer-grained slice of pushing — that's why
  each gets its own `job_type` rather than overloading
  `push_attachment` with a mode flag. All of them run through the same
  `network_media_jobs` table and `JobDispatcher`, per §2's "one real
  implementation" rule — a new job type is cheap precisely because it
  reuses the existing claim/retry/stale-lock machinery instead of
  adding a second queue.
- **No configurable checksum algorithm.** Hardcoded to one algorithm
  internally. Not user-facing, not a setting.

## 5. Phase 6 additions

No new tables. Reconciliation and recovery reuse the existing
`network_media_objects`/`network_media_object_files`/`network_media_jobs`
shape end to end — see `07-OPEN-QUESTIONS.md` #45–#48 for the full
reasoning behind each piece below.

- **`Storage\SpacesClient::get()`** — a new method alongside the
  existing `put()`/`head()`/`delete()`, downloading one object to a
  local path. The only new infrastructure Phase 6 needs; everything
  else (which file goes where, what counts as verified, how a batch
  shows progress) is existing `Persistence`/`Queue`/`Services` code.
- **No new column for "audited at" or similar.** The audit is
  on-demand and deliberately does not scope itself to attachments
  touched since a last run (`07-OPEN-QUESTIONS.md` #47) — there is
  nothing to compare against, so there is nothing to store.
- **No per-file "restored from bucket" marker.** Pulling a file back
  restores bytes that already match its existing, still-verified
  `network_media_object_files` row — nothing about that row changes,
  so there's nothing new to track. Contrast with regenerating a
  derivative, which produces new bytes and goes through the ordinary
  revision-bump path (`AttachmentEditedSubscriber`) instead of a
  dedicated "regenerated" flag.

## 6. Phase 7 additions

One new table, five new columns, no new job type — see
`07-OPEN-QUESTIONS.md` #53 for the full reasoning, including why an
earlier "immediate job for a superseded file" idea was dropped in favor
of everything going through one sweep, and why restoring to any past
point turned out to be no harder than restoring to the most recent one.

- **`network_media_network_settings` gains three columns**:
  `backup_bucket_name`, `backup_retention_days` (default 30),
  `backup_scheduled_hour` (nullable — null means no automatic schedule;
  see `05-ADMIN-UI.md` §2 for what that means for the manual button).
  No separate `backup_enabled` column — `backup_bucket_name !== ''` is
  the configured signal on its own, same as every other "is this set
  up" check in this plugin. Network-wide, same reasoning as credentials
  and bucket mode in `03-MULTISITE-AND-STORAGE.md` §1.
- **`network_media_object_files` gains real use of the existing
  `obsolete` status** — and only when backup is configured at all.
  It means "no longer in use (superseded by an edit, or its attachment
  was deleted), not yet backed up, not yet safe to delete from the
  live bucket." Both removal paths go through one method,
  `DeleteRemoteFilesService::removeFromLiveBucket()`: with backup on it
  marks files `obsolete`; with backup off it deletes them immediately,
  exactly as before Phase 7. Also gains a plain `KEY status` index,
  since the sweep queries by status network-wide.
- **`network_media_object_files` gains two columns, `backed_up_at` and
  `archived_at`** (both nullable datetime). `backed_up_at` is set the
  moment a verified file's current revision is mirrored into the backup
  bucket's `current/` prefix — lets the sweep ask for exactly what
  needs mirroring (`backed_up_at IS NULL`) without listing or diffing
  anything. `archived_at` is set the moment an `obsolete` file's
  archive copy succeeds, right before it's deleted live — it's what a
  later restore uses to know exactly which `archive/<date>/` folder
  holds that row's bytes. Both are the same "known for free the moment
  it happens" shape as `verified_at`.
- **No new job type, and `network_media_jobs` isn't used by this
  feature at all.** Once a superseded file waits for the same sweep
  instead of an immediate job, there's no longer a per-event trigger
  to queue — the sweep itself just queries
  `status = 'obsolete'`/`backed_up_at IS NULL` directly on each tick,
  the same shape `QueueDrainService` already uses against
  `network_media_jobs` for "Process queue now" (drive the dispatcher in
  a loop; no new rows created). A row that fails to copy simply isn't
  updated and gets retried by the next tick's same query — no
  attempt-counting needed.
- **New table: `network_media_backup_runs`** — one row per sweep
  execution (scheduled or manual): `id`, `started_at`, `completed_at`,
  `triggered_by` ('scheduled' | 'manual'), `name`, `note` (nullable),
  `files_mirrored`, `files_archived`, `files_failed`, `status`
  ('running' | 'completed' | 'completed_with_errors'), and `active`.
  This is what the restore screen reads — picking a point in time to
  restore to needs a real catalog, not a live bucket-folder listing on
  every page load, the same "don't rescan external state to render a
  screen" reasoning already behind `has_local_copy`. `files_failed`
  keeps a run with failed copies from looking complete. `active` is 1
  while a run is in progress and NULL afterward; its `UNIQUE KEY`
  enforces "one run at a time" at the database level (MySQL allows any
  number of NULLs in a unique column), per `09-CODING-STANDARDS.md`.
- **Restoring to any past run is a query against existing columns, not
  new storage.** `created_at`, `archived_at`, and the `obsolete`/
  `deleted` statuses together already say exactly what was live at any
  past instant per file — see `07-OPEN-QUESTIONS.md` #53 for the two
  queries this reduces to (what to remove, what to bring back).
- **`Storage\SpacesClient` gains `copy()`, `listFolders()`, and
  `deletePrefix()`**, plus a `forBucket()` factory replacing the same
  five-argument construction previously repeated in six services.
  `copy()` is a single server-side `CopyObject` (never the SDK's
  multipart-capable `copy()` helper, which would change the ETag the
  copy is verified against); the bytes move bucket-to-bucket on
  DigitalOcean's own infrastructure, never through the WordPress
  server. The other two exist for retention pruning, below.
- **Retention pruning of old dated archive folders is not a job either.**
  It has no single media object to attach to — it's bucket-wide
  maintenance against a date-prefixed folder structure, the same
  category as `reclaimStaleLocks()` or `SiteDeletedSubscriber`'s
  cleanup. The sweep does this pruning directly, at the end of each
  run, by listing `<source>/archive/` folders in the backup bucket and
  deleting dated ones older than the retention window. It's listing-
  based on purpose, not driven from this plugin's rows: after a site
  database restore, those rows no longer know about archives made after
  the restored date, but those folders still need to expire.

**Phase 7 completion (database version 1.9.2):**
`network_media_backup_runs.backup_bucket_name`, the backup bucket the
run's archive copies went to. Restore only offers runs made with the
current backup bucket. See `12-STAGING-AND-DISASTER-RECOVERY.md` A8.
A network option, `network_media_offload_backup_history_reset_at`,
records when the backup bucket was last found emptied. Restore points
before it aren't offered.

## 7. Phase 8: install ownership (database version 1.10.0)

Design in `12-STAGING-AND-DISASTER-RECOVERY.md` Part B; as built in B10.

- **`network_media_network_settings.owner_fingerprint`**: the install
  that owns this network's buckets. A database copied to another server
  keeps this value but computes a different fingerprint, which is how it
  knows it is a copy. Written only by claim, adoption and take-over
  (`NetworkSettingsRepository::saveOwnerFingerprint()`), never by the
  settings form.
- **Table `network_media_bucket_state`**: one row per bucket name, with
  `sequence` (the last marker sequence this database wrote),
  `behind_since`, `audit_started_at`, and what the marker said when last
  read (`conflict_label`, `marker_written_at`, `marker_lost_at`,
  `checked_at`) so screens and notices need no bucket call.
- **Outside the database:** a private `.network-media-offload/owner.json`
  object in each bucket the plugin writes to (owner fingerprint, label,
  sequence, last write time, UTC).
- **Hourly cron** `network_media_offload_owner_check` reads every
  marker and records what it says. It never writes to a bucket.
