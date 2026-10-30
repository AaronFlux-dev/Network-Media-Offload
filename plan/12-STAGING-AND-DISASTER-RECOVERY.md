# Staging Copies and Disaster Recovery

Status: **Part A is built** (Phase 7 completion, its own commit; see
"A8. As built" for where the build differed from this plan). **Part B
is built** (Phase 8, 2026-10-30; see "B10. As built"). See
`06-ROADMAP.md` and `07-OPEN-QUESTIONS.md` #55.

## 1. The problem

Two gaps, found while reviewing Phase 7 against how the network is
actually run.

1. **A file lost from the live bucket outside the plugin can't be
   brought back**, even though the backup bucket holds a copy. Phase 6's
   audit re-pushes a file that still exists locally, but with "remove
   local copy after verified" on (the normal setting), there is no local
   copy, so the audit marks it Missing and offers to delete the
   attachment. Phase 7's restore only undoes removals the plugin itself
   made. The `current/` mirror is written but never read
   (`07-OPEN-QUESTIONS.md` #54, "needs a decision").
2. **A copy of the site writes to the live buckets.** A staging site,
   from any host or tool, is a copy of the live database, and the
   database holds the
   Spaces credentials (the encryption key is a network option, not a
   `wp-config.php` value, see `07-OPEN-QUESTIONS.md` #8), the bucket
   names and the queue. So staging can push, delete, run backup sweeps
   and run restores against the live buckets. The same is true of a copy
   pulled into LocalWP, and of the live site itself after its database
   is replaced by an older one (a staging push, or a server backup
   restore).

The goal for both parts is the same: no state of the network, however it
was reached, lets the plugin delete or overwrite a file it can't prove is
its own, and every file the plugin has ever verified can be brought back
from a copy it can prove is correct.

## 2. Facts this design depends on

Checked, not assumed. Anything marked **to verify** must be checked
before the part that depends on it is built.

**From the code:**

- A file's bucket key is its uploads path (`ObjectKeyGenerator::generate()`),
  for example `uploads/2026/10/photo.jpg`. Two separate servers can each
  create a different `photo.jpg` in the same month, and both would map
  to the same key.
- A push never overwrites a different object. Before the first upload
  of a row, `PushAttachmentService::pushOneFile()` heads the key, and an
  existing object with a different ETag is reported as a collision.
- An archive never deletes a file it hasn't copied. `BackupFileCopier::archive()`
  compares the copy's ETag with the row's recorded MD5 before deleting
  from the live bucket.
- Three bucket writes have **no** content check: the immediate delete
  when backup is off (`DeleteRemoteFilesService::removeFromLiveBucket()`),
  a restore bringing a file back (`BackupFileCopier::bringBack()`), and
  a mirror into `current/` (`BackupFileCopier::mirror()` copies first and
  compares afterwards, so the old `current/` copy is already overwritten
  when the check fails).
- `SpacesClient::head()` returns null for any 404. A HEAD response has no
  body, so a missing object and a missing bucket look the same. Today
  the audit would read "bucket deleted or misnamed" as "every file is
  missing".
- An `obsolete` row whose live object is already gone fails to archive
  on every sweep forever, and every run finishes "with errors".
- `current_time()` uses each subsite's own WordPress timezone setting
  (Settings > General), not the server's clock. The server timezone has
  no effect on the plugin's timestamps.
- `NamedLock` names are scoped by table prefix only. Two installs on one
  MySQL server with the same prefix (live and a staging app on the same
  server) would share lock names.
- After a push verifies, retention removes the local copy straight away.
  The backup mirror runs later, at the scheduled hour. Until then the
  bucket holds the only copy of a new file.

**About staging and backup tools in general.** The design must work
with any of them: host staging (Cloudways or any other), a migration or
backup plugin such as All-in-One WP Migration, a LocalWP pull, or a
host's backup restore. It relies only on what they all have in common:

- **A push, pull or restore replaces the database and the files**
  (`wp-content`, including uploads and this plugin's own code). Some
  tools let you choose only one of the two.
- **The target keeps its own `wp-config.php` database connection.** A
  tool that replaced it would point the target at the source's
  database, so no tool does that. Other values in `wp-config.php` may or
  may not be copied when a staging site is first created.
- **Domains are unreliable during and after a push.** Seen directly on
  this network: after a push in either direction, the main domain is
  rewritten but subsites come back as subdomains of the main domain
  (`ditto.moovnation.us`, `ditto.gonsd.com`) instead of their own custom
  domains, until a manual `wp search-replace` per subsite fixes them.
  Cloudways documents the same limit (sources at the end). **So the
  plugin never uses a domain to decide anything.**
- **The tool might run `search-replace` across every table**, including
  this plugin's. Anything the plugin stores must survive that (E21).
- Staging can be on the same server as live, the same database server,
  or even the same database with a different table prefix (WP Staging
  works that way).

## 3. Part A: recovery from backup (Phase 7 completion)

Builds on existing pieces only: the audit job, `BackupFileCopier`, the
`current/` and `archive/` layout, and the review-table popup.

### A1. The audit checks every file, by content, not just the main file

For each attachment the audit visits, every current-revision file row
(original and each derivative) is checked with one HEAD, comparing size
and ETag with the row, not only existence. On Spaces requests are not
billed, so ten HEADs per attachment is a time cost only.

Before any 404 is trusted, the audit confirms the bucket itself is
reachable (one `headBucket` per bucket per request, cached). If it isn't,
the job fails as a connection failure and retries, and nothing is
changed, per Safety Rule 10.

The audit also visits attachments already marked `missing`, so files
that earlier audits gave up on are re-checked now that a backup copy
may exist.

### A2. Outcomes per file

| Live bucket | Local copy | Result |
|---|---|---|
| matches the row | any | ok; `has_local_copy` corrected if wrong (as today) |
| missing | present | re-push, as today (reset to `local_only`) |
| missing | absent | **look for a backup copy (A3)**; copy it back if found, otherwise `missing` |
| a different file | any | **never overwritten automatically.** Reported as "a different file is at this location", with a per-attachment **Restore from backup** action that needs confirmation |

The attachment's status follows its files: offloaded if every file is
fine or recovered, missing if any file is unrecoverable, with the
unrecoverable files named.

The "different file" case covers two situations that look the same from
the bucket and must be treated the same way. One is a file overwritten
out of band, for example with a compromised key. The other is a file
that now belongs to an attachment this database doesn't know about,
after an older database is restored. Overwriting is only right in the
first case, so it is never automatic.

### A3. Where a backup copy is looked for

In order, stopping at the first copy whose ETag matches the row's
recorded MD5:

1. `<backup>/<source>/current/<key>`, the mirror.
2. `<backup>/<source>/archive/<date>/<row id>/<key>` for each dated
   folder still within retention, newest first. The folder list comes
   from one `listFolders()` call per request. Row ids survive a database
   restore, so this finds a file that live archived after the database
   being audited was taken, when `archived_at` is no longer recorded.

A found copy is copied back with `SpacesClient::copy()` as public-read
and verified by ETag, the same check every Phase 7 copy uses. It is only
written if the live key is still empty when checked immediately before
the copy.

### A4. Audit all sites

Recovering from a bulk delete in the DigitalOcean dashboard, or from a
whole bucket being lost, means auditing every site that uses that
bucket. The network settings screen gets **Audit all sites using this
bucket**, which queues the same `audit_attachment` job for each tracked
attachment on those sites and shows progress from the queue's own counts.
This is the "recover a whole bucket" action too: re-create the bucket
with the same name and region, then run it.

### A5. Sweep and restore hardening found in this review

- **Mirror checks the source before copying.** If the live object's ETag
  doesn't match the row, the mirror is skipped and the row is left for
  the audit, so a wrong file never replaces a good `current/` copy.
- **Archive with the source already gone.** After confirming the bucket
  is reachable, a source that no longer exists is looked for in the
  archive (A3, step 2). If a matching copy is found, `archived_at` is
  recorded and the row is marked `deleted`. If not, the row is marked
  `missing` and logged. Either way the forever-failing loop ends.
- **Bring back checks the destination.** If the key already holds the
  same file, the row is just marked restored. If it holds a different
  file, it is skipped and reported, never overwritten. It is only copied
  when the key is empty.
- **Immediate delete (backup off) checks the object first.** An object
  whose ETag doesn't match the row isn't this row's file and is left
  alone, and the row is marked `deleted`. This also closes the shared-key
  exposure deferred in #54.
- **Backup bucket reset detection.** Before each sweep, the most recently
  mirrored file's `current/` copy is checked. If the backup bucket is
  reachable and that copy is gone, the backup bucket was emptied or
  replaced. The sweep stops, the mirrored markers are cleared so
  everything is mirrored again, restore points older than the reset are
  hidden because their archives are gone, and the health notice says so.

### A6. Two copies before local removal (decision D1)

With a backup bucket configured, "remove local copy after verified"
waits until the file is also mirrored (`backed_up_at` set), so a new file
always exists in two places. The sweep queues the existing
`remove_local_copy` job once every current file of an attachment is
mirrored. All three local-removal paths (after a push, the
`remove_local_copy` job, and "Free local disk space") check the same
condition. With backup off, nothing changes.

Cost: local copies stay on disk until the next backup run, at most a day
with a schedule. With no schedule, they stay until "Back up now" is
clicked, which the overdue notice already covers.

### A7. Part A tests

Unit tests use the SDK `MockHandler` already used by
`BackupFileCopierTest`. Integration tests extend
`tests/Integration/backup-restore-e2e.php` against the test buckets
`spacestest` and `nmo-test-backup-20261028`, never production buckets.

- Delete one derivative out of band, then audit: recovered from `current/`.
- Delete the whole attachment's files out of band, local copy removed:
  all recovered, status offloaded.
- Archived after an older copy of the rows was taken (snapshot tables,
  archive, put the snapshot back): recovered from `archive/`.
- No backup copy anywhere: `missing`, as before.
- Bucket name wrong or bucket deleted: audit changes nothing and retries.
- A different file at the key: not overwritten, reported, and the manual
  restore replaces it only after confirmation.
- Mirror with a mismatched source: `current/` untouched.
- Archive with the source gone: ends `deleted` (copy found) or `missing`,
  and the next run doesn't retry it.
- Bring back onto the same file, onto a different file, onto an empty key.
- Immediate delete with a mismatched object: object left in place.
- Backup bucket emptied: detected, markers cleared, old restore points
  hidden.
- Local removal waits for the mirror, then happens.

### A8. As built (2026-10-30)

Built as planned, with D1 taken as recommended. Where the build
differed or added detail:

- **Restore points record their backup bucket** (new column
  `network_media_backup_runs.backup_bucket_name`, database version
  1.9.2). The plan hid every older restore point whenever the backup
  bucket changed. That also hid good ones after switching away and
  back. Each run now records the bucket its archive copies went to,
  and restore only offers runs made with the current one. The history
  reset (A5) is now only recorded when the backup bucket is found
  emptied. Runs from before 1.9.2 are attributed to the bucket
  configured at upgrade time.
- **Recovery is preferred over re-pushing.** With a backup copy
  available, a file missing from the bucket is copied back even if a
  local copy exists. That avoids re-uploading and keeps the row's
  verified history.
- **A derivative still on disk without its original** can't be pushed
  (a push needs the original), so with no backup copy it counts as
  lost.
- **Outcome rules** are one pure function, `AttachmentAuditor::outcome()`,
  unit tested. A different file anywhere wins. A gap with the original
  on disk means re-push. A gap without it means missing.
- **"Different file"** is stored as status `missing` with
  `last_error_code = 'different_file'` and a message. That reuses the
  existing Missing section, filter and counts instead of adding a new
  status everywhere. Its file rows stay `verified`. "Restore from
  backup" (`AttachmentAuditor::restoreFromBackup()`) runs the audit
  again with overwriting allowed.
- **A missing backup bucket** makes recovery report an error (the job
  retries) rather than "no copy" (which would mark files missing).
- **Audit all sites using this bucket** is `NetworkAuditService`. It
  queues the existing `audit_attachment` job for every attachment with
  a current file in the bucket, and keeps its progress in a site
  transient. Stop only stops watching.
- **Tests:** 140 unit tests. Three guards were deliberately broken
  (recover's overwrite check, the mirror's source check, the backup-off
  delete check) and each was caught. The real-bucket runs were
  `backup-restore-e2e.php` section 10 (30 recovery checks) and
  `backup-admin-entry-points.php` section 5 (the network audit and
  "Restore from backup" over real HTTP, including a forged nonce). Both
  passed against `spacestest` and `nmo-test-backup-20261028`.

**Changed after the independent review and browser test (2026-10-30).**
These replace the matching points above where they differ.

- **One lost size no longer breaks the whole attachment.** A `missing`
  attachment's verified files are still served from the bucket
  (`MediaObject::isServedFromBucket()`). Only the files that are lost or
  replaced leave `verified`, so a replaced file's wrong content isn't
  served either. A lost size falls back to the original, as before.
- **No more re-push of the whole attachment.** A file gone from the
  bucket with no backup copy but still on this server is uploaded again
  on its own, to its empty key, and verified like a push. The old reset
  to `local_only` stopped serving every other file and could leave rows
  `failed` forever. The outcome is now just: different wins, then lost,
  otherwise ok.
- **Missing reasons:** `not_found` (the original is gone everywhere),
  `sizes_lost` (only some sizes; the rest is served, and the message
  points to Pull then Regenerate), `different_file`. "Remove attachment"
  is offered only for `not_found`.
- **Archive checks the live object before copying and before deleting.**
  A confirmed archive copy no longer licenses deleting whatever is at
  the key now. A key holding a different file is never copied into the
  archive or deleted, and the row is retired from its backup copy (A5)
  instead of failing every backup. A HEAD 404 counts only once the
  bucket is confirmed, here and in the backup-off delete.
- **History resets are per backup bucket**, so emptying one backup
  bucket doesn't hide another's restore points. Runs with no recorded
  bucket (backup was off at the 1.9.2 upgrade) are matched to the
  current bucket, the same assumption the backfill makes.
- **"Push existing media" skips Missing attachments**, matching
  `MediaObject::canBePushed()`. Found by the browser test.
- **Browser test:** Part A driven in Chrome (Playwright, the installed
  Chrome): settings save, upload, Process queue now, Back up now,
  dashboard deletion then Audit all sites, a different file then
  Restore from backup with its confirmation, phone width, and no
  JavaScript errors.

## 4. Part B: only the owning install changes a bucket (Phase 8)

### B1. How an install knows who it is

Each install computes an **install fingerprint** at runtime from values
that are never stored in the database and that a push never replaces:
a hash of `DB_HOST`, `DB_NAME`, `DB_USER`, the table prefix, and the
WordPress install path (`ABSPATH`). Two installs with separate databases
must differ in at least the connection or the prefix, on any host. A
database copied somewhere else keeps its data but runs under the
target's `wp-config.php`, so the fingerprint changes. A database pushed
onto live takes live's fingerprint, because live's connection doesn't
change.

Not part of it:
- **The domain** (section 2).
- **The server hostname.** Hosts with several web servers behind a load
  balancer can change it between requests, which would make live flag
  itself as a copy at random.

An optional `NETWORK_MEDIA_OFFLOAD_INSTALL_ID` constant is **added to**
the hash, never used instead of it. Adding it to live's `wp-config.php`
(for example `'live'`) separates two installs that would otherwise look
identical. If a staging tool copies it across, nothing breaks, because
the other values still count.

The network settings screen shows this install's ID (a short form of
the hash), so live and staging can be compared side by side.

**When the fingerprint can't tell two installs apart.** Two servers
with the same database name, user, host and path (for example two
default `wordpress`@`localhost` installs in `/var/www/html`), with no
constant set. The copy then believes it is the owner. The sequence
number (B3) is the safety net, and it doesn't depend on the fingerprint
at all. Whichever install writes second finds the bucket ahead of its
database, so it is **behind** and can't delete anything until an
audit. Two installs can never both be current. What the safety net
doesn't prevent: if live has been quiet, the copy writes first and can
act as current until live writes again. Anything it removes goes
through the backup archive, so the audit on live recovers it, but live
can show broken images in the meantime. Setting the constant on live
closes this case completely, so the screen recommends it whenever the
ID shown is built only from default-looking values.

### B2. Two records of ownership

1. **In the database:** `network_media_network_settings.owner_fingerprint`,
   set when the network claims its buckets. A copy carries live's value
   but computes its own fingerprint, so **a copy knows it is a copy from
   its own database, without reading the bucket.** This costs nothing
   per request.
2. **In each bucket the plugin writes to** (live buckets and the backup
   bucket): a private object at `.network-media-offload/owner.json`
   holding the owner's fingerprint, a readable label (network domain and
   server hostname, for messages only), a **sequence number**, and the
   time of the last write (UTC). The leading dot keeps it apart from
   every key the plugin generates (`uploads/...`, `sites/...`) and from
   every backup namespace, since bucket names can't start with a dot.
   Retention pruning never touches it.

A new table `network_media_bucket_state` holds, per bucket name, the
sequence this database last wrote, when it was found to be behind, and
when its reconciliation audit started.

### B3. The sequence number: is this database older than the bucket?

Before an install's first write to a bucket in a request, under a
per-bucket `NamedLock` with a short wait:

1. Read the marker (`GET`, cached for the request).
2. If the marker's sequence is higher than this database's, **this
   database is behind**: live wrote to this bucket after this database
   was taken. Record `behind_since` and stop. Nothing is written.
3. Otherwise increase the database's sequence first, then write the
   marker. If the marker write fails, the request makes no writes to
   that bucket, and the action fails as a connection failure.

Database first, then marker: a crash between them leaves the database
ahead, which is harmless. The reverse order would make live flag itself
as behind. The lock stops two concurrent requests from writing the
marker out of order.

This is per bucket, which turns out to be exactly right. If live never
wrote to bucket C after the database was taken, the database's view of
C is still accurate and C needs no reconciliation.

A snapshot taken partway through a request (after the increase, before
the writes) isn't caught by the number. What it can miss is that one
batch's in-flight work, and the existing retry rules already handle
that: a re-run push finds its own upload by ETag, and an archive with
its source gone is resolved by A5.

A cron check reads each bucket's marker once an hour, so a database
that went behind is flagged within the hour even if nothing tries to
write.

### B4. States

| State | Meaning | How it's detected |
|---|---|---|
| **Owner, current** | This is the live install, and its database is up to date | Fingerprint matches; marker sequence not ahead |
| **Owner, behind** | Live install, but its database is older than the bucket (after a staging push, or a database restore) | Marker sequence ahead of the database |
| **Copy** | Staging, or any other copy of the database | Stored owner fingerprint differs from this install's |
| **Unclaimed** | No owner recorded yet (first run after this update) | No stored owner |
| **Conflict** | This database says it is the owner, but the bucket says another install is | Marker owner differs |

### B5. What each state may do

Every bucket write goes through `SpacesClient`, so `SpacesClient`'s write
methods (`put`, `copy`, `delete`, `deletePrefix`) check the guard as a
final backstop, and fail closed. Services check the state before
starting, so blocked work is never started, never uses up retry attempts,
and never flips a record to Failed. The queue only claims job types the
current state allows. Blocked jobs stay pending.

| Action | Owner, current | Owner, behind | Copy / Unclaimed / Conflict |
|---|---|---|---|
| Show media from the bucket | yes | yes | yes |
| Read the bucket (audit checks, pull to server, regenerate derivatives from the bucket, restore preview, Test Connection) | yes | yes | yes |
| Push new files (never overwrites, by design) | yes | yes | **no** |
| Recover a file from backup into an empty key (A3) | yes | yes | **no** (reported as recoverable) |
| Delete from a bucket, archive, backup sweep, restore, retention pruning | yes | **no** | **no** |
| Change storage or backup settings | yes | yes | **no** (shown read-only, explained) |
| Remove local copies (affects only this server) | yes | yes | yes |
| Database-only bookkeeping (audit corrections, marking obsolete) | yes | yes | yes |

Why a copy can't even push new files: a staging upload pushed to the
live bucket can take a key that live needs later. Live's own upload of
another `photo.jpg` that month would then fail as a collision. Copies
stay strictly read-only.

Why the owner may push while behind: a push never overwrites anything,
and blocking it would stop every live upload from offloading until the
reconciliation audit finishes. That would be after every staging push,
which is a routine event.

### B6. Leaving a state

- **Unclaimed → Owner.** If the bucket marker already names this
  install's fingerprint, it is adopted silently. This happens when live
  claimed first and a staging database from before the update was pushed
  onto it. Otherwise a network admin clicks **Claim these buckets for
  this install**. The confirmation shows the network domain, the server
  hostname and every bucket involved, and says to do this only on the
  live site.
- **Copy or Conflict → Owner (a deliberate move).** **Make this the live
  install** is for real moves (a server migration, a new host). The
  confirmation names the current owner and when it last wrote. If that
  was within the last 24 hours, the admin also has to type the network
  domain, because the other install is probably still running. The old
  install becomes a copy on its next request.
- **Behind → Owner, current.** **Audit all sites using this bucket**
  (A4) runs, then **Mark this database as current** becomes available.
  It stays disabled while any audit job started for that bucket is still
  pending or failed. Accepting sets the database's sequence to the
  marker's and clears `behind_since`.

### B7. Walkthroughs

**Creating staging.** Staging's database names live as owner, but its
fingerprint differs. It is a copy from the first request. Images show,
nothing is written to any bucket, and a notice on the network and site
screens explains why. Staging's cron does nothing to the buckets.
Uploads on staging stay on staging's server, and their push jobs stay
pending.

**Pushing staging to live (database and files).**

1. Live's database is replaced. Live's fingerprint is unchanged, so it
   is still the owner. Its database sequence is staging's (from cloning
   time), and the marker is ahead if live wrote to the bucket since
   then, which it almost always has.
2. Live is **Owner, behind** for that bucket. Images show, uploads keep
   pushing, and deletes, backups and restores pause. Network admins see
   "This database is older than the bucket. Run the audit."
3. The audit (A4) settles every case:

   | After the push | Result |
   |---|---|
   | Media added on staging, files included in the push | Its pending push jobs (from staging) run on live and push it |
   | Media added on staging, files not included | Push fails, no local file: shown under Needs attention |
   | Media deleted on live after the clone | Still in staging's database: recovered from the backup (A3) |
   | Media uploaded on live after the clone | Not in the library any more (the pushed database never had it). Its files stay in the bucket, untouched |
   | Media edited or deleted on staging | Its pending jobs run on live after acceptance, through the normal backup rules |

4. **Mark this database as current.** Everything resumes.

If live made no bucket writes since staging was cloned, the sequences
are equal and nothing pauses. That is correct: the bucket hasn't
changed, so the pushed database describes it accurately.

**Pulling live to staging (refreshing staging).** Staging's database is
replaced with live's current one. Staging is still a copy.

**Restoring live from a backup (host backup, backup plugin, any
tool).** Same as a
staging push: behind, then audit, then accept. Files deleted since the
backup point are recovered from the archive (A3 step 2), because the
restored database no longer records where they were archived.

**Planned point-in-time recovery (bucket and database).** Section 5,
runbook R4.

**Deploying this update.** Deploy to live first and claim there. Any
staging created after that is detected as a copy automatically. If an
existing staging is updated first, it shows the claim prompt. Do not
claim on staging. If someone does, live shows Conflict once updated,
naming the staging install, and **Make this the live install** fixes it.

### B8. Edge cases and how each is handled

| # | Case | Handling |
|---|---|---|
| E1 | Staging and live on the same server or database server, or in one database with different prefixes | Connection or prefix differs, so different fingerprints. `NamedLock` names gain the fingerprint so the two don't block each other |
| E2 | Subsites come back as subdomains of the main domain after a push, until fixed by hand | Domains are not used for detection (B1). The plugin behaves the same before and after the domain fix |
| E3 | A push replaces only the files, not the database | The database and its sequence are unchanged, so nothing changes for the plugin. The plugin code may now be a different version (E14) |
| E4 | Both servers live at once during a migration | Only the marker's owner writes. The other is Conflict |
| E5 | Marker deleted, database says owner | Re-created by the owner on its next write, after checking that the most recently verified file is still in the bucket. If that file is gone too, the bucket was probably emptied, and a notice says to run A4 |
| E6 | Live bucket deleted and re-created empty | Same as E5, then A4 recovers every file from backup |
| E7 | Backup bucket emptied or replaced | A5 reset detection (marker and sample file both gone) |
| E8 | Bucket unreachable when reading the marker | No writes to that bucket this request. Reads continue. Retries follow the normal rules |
| E9 | Two requests on the owner write at once | Per-bucket lock around the sequence increase and marker write |
| E10 | Staging pushed while a live cron batch is running | Treated like a mid-request snapshot (B3). Behind detection then covers it |
| E11 | Staging changed bucket, credential or backup settings | Not possible: settings are read-only on a copy (B5), so a push can't bring changed settings onto live |
| E12 | A bucket belongs to two networks | Not supported. The marker shows Conflict. A bucket, including the backup bucket, belongs to one network |
| E13 | Staging deleted a subsite | Its file rows are gone from the pushed database. Its files stay in the bucket as untracked objects, never touched (Safety Rule 5) |
| E14 | Different plugin versions on staging and live | A full push brings the code with the database, so they match. A database-only push onto newer code is handled by `Schema::maybeMigrate()`. A database-only push onto **older** code is not supported. The runbook says to push files and database together |
| E15 | Only some tables restored or imported by hand | Not supported: always move the whole database. The plugin's tables and `wp_posts` must come from the same moment |
| E16 | LocalWP or another dev copy of live | A copy. Read-only against live buckets, the same as staging |
| E17 | Queue or backup health notices on a copy | Replaced by the single copy notice, so staging doesn't warn about a stuck queue it isn't meant to run |
| E18 | Uninstall | Markers are left in the buckets. Uninstall never deletes bucket objects |
| E19 | A host where database names repeat across environments | `NETWORK_MEDIA_OFFLOAD_INSTALL_ID` override (B1) |
| E20 | `DB_HOST` written differently after a host change (`localhost` vs `127.0.0.1`) | Fingerprint changes and the install shows Conflict. That is safe, and **Make this the live install** fixes it |
| E21 | `search-replace` across all tables, run by a tool or by hand | Nothing the plugin decides with contains a domain: the fingerprint is a hash, object keys are upload paths, and bucket names aren't site domains. One exposure: a **delivery domain** or **bucket name** containing the site's domain (for example `media.gonsd.com`) would be rewritten on staging and break image URLs there. The settings screen warns when either contains a domain from this network |
| E22 | Two installs with identical fingerprints | Sequence safety net (B1, last paragraph). Recommend the constant |
| E23 | A push overwrites live's uploads folder | Local copies may appear or disappear. The audit corrects `has_local_copy`, staging's uploads arrive with their files, and nothing in the bucket is affected |
| E24 | A backup from before Phase 8 is restored (database and files) | Old code with no guard comes back with it. Nothing can prevent that. Re-deploy the current plugin, then the restored database is handled as behind |
| E25 | A backup plugin restores an archive onto live | Same as any older database: behind, audit, accept |

### B9. Part B tests

A fingerprint override (the B1 constant) simulates other installs on the
local site, against the test buckets only.

- A copy: run every entry point (queue, Process queue now, sweep, Back up
  now, restore, push, delete, settings save) and confirm the bucket
  listing and marker are unchanged afterwards, and no job used an attempt
  or changed status.
- Staging push simulation: snapshot the plugin's tables, make writes,
  put the snapshot back. Behind is detected. Pushes work, deletes and
  the sweep don't. The audit runs, accept unlocks, and everything
  resumes.
- Equal sequences after a push with no live writes: nothing pauses.
- First claim, silent adoption, Conflict, and taking over (including the
  24-hour typed confirmation).
- Marker missing with the bucket intact, marker missing with the bucket
  emptied, bucket unreachable.
- Two concurrent writers never move the marker's sequence backwards.
- The `SpacesClient` backstop: a write called directly while blocked
  throws and sends no request (unit test with `MockHandler`).
- Locks: two fingerprints with the same table prefix don't block each
  other.
- Two installs with identical fingerprints: whichever writes second is
  behind and can't delete, and they can never both be current.
- `wp search-replace` across all tables (a domain swap, as run after a
  push): the plugin's state, owner and sequences are unchanged.

### B10. As built (2026-10-30)

Built as planned, with D2, D3 and D5 as recommended. Where the build
differed or added detail:

- **Where it lives.** `BucketOwnership` (Services) decides everything and
  is `SpacesClient`'s `WriteGuard`: `put()` and `copy()` ask
  `beforeWrite()`, `delete()` and `deletePrefix()` ask `beforeDelete()`,
  and a refusal (`BucketWriteRefused`) is thrown before any request is
  sent. Only `SpacesClient::forBucket()` attaches the guard, and every
  production client is built through it. The marker is read and written
  by an unguarded client (`readOwnerMarker()`/`writeOwnerMarker()`),
  since the guard itself relies on it.
- **The marker handshake runs on the first actual write** to a bucket in
  a request, not when a service checks. Checks (`isBlocked()`) only read
  the marker, once per bucket per request.
- **Behind is persistent.** Once found, `behind_since` keeps the bucket
  behind until "Mark this database as current", even after pushes while
  behind have raised the sequence past the marker's.
- **Unreachable is not an ownership block.** Work against a bucket that
  can't be read is tried and fails as a connection failure, as before
  (E8), and the write itself is still refused. Otherwise a misnamed
  bucket would leave jobs waiting forever instead of failing visibly.
- **Queue.** A copy or an unclaimed network claims only the job types
  that never write to a bucket (`remove_local_copy`, `pull_attachment`,
  `regenerate_derivatives`). The owner claims everything and puts back
  (`MediaJobRepository::release()`) any job whose bucket it may not
  change right now, with its attempt given back and a five-minute wait.
  "Process queue now" finishes when no job is due, rather than when none
  is pending. A push that finds ownership changed mid-request
  (`PushResult::NOT_OWNER`) waits rather than fails.
- **Site actions on a copy** (push existing media, retry, audit, the
  Media Library bulk push) are refused at the start with the reason,
  instead of queueing jobs that only wait. The shared popup now shows a
  refused start's message.
- **The audit on a copy doesn't run** (it can copy files back into the
  bucket, which is a write). The plan table listed audit checks as
  allowed on a copy; in practice they come with recovery, so the audit
  runs on live.
- **"Restore from backup" (overwrite) needs the current owner**, not
  just an owner: on a database older than the bucket, the "different"
  file may be one live uploaded since.
- **E5/E6 notice** is cleared when the audit for that bucket is started.
- **The backup sweep pauses while any bucket it deletes from is
  blocked** (the backup bucket and every live bucket with tracked
  files), not only the backup bucket. Found by the browser test: a
  staging push that left only the live bucket behind still let a
  backup start (its deletes were refused by the backstop).
- **Each marker is read once per request** and the per-request check
  runs once. The network screen had been reading every bucket's marker
  four times per load. The handshake and "mark current" still read
  fresh.
- **E21** is a warning on the network screen when a delivery domain or
  bucket name contains one of the network's domains.
- **Not built:** the D4 timezone question needed no change: every
  subsite uses the same WordPress timezone (D4 answer), so archive dates
  stay as they are.
- **Tests:** unit tests for the state decision, the marker, the
  fingerprint, the backstop (no request is sent when refused) and the
  queue's claim and release SQL. `tests/Integration/ownership-e2e.php`
  runs B9 against the test buckets (47 checks), on throwaway tables,
  playing other installs through the fingerprint filter and a staging
  push by putting back an earlier copy of the ownership rows. Two
  guards were deliberately broken (a delete ignoring "behind", and the
  sequence comparison) and the suite caught both. The browser test
  covers claiming, a simulated staging push through to "Mark current",
  and a staging copy, in Chrome.

## 5. Runbooks

Plain steps for whoever runs the network. These go into `README.md` when
each part ships.

**R1. Files deleted from the live bucket outside the plugin** (dashboard,
script, compromised key). Run **Audit all sites using this bucket**.
Recoverable files are copied back from the backup. Anything still
listed as missing had no copy anywhere.

**R2. Live bucket lost entirely.** Re-create it with the same name and
region. Run **Audit all sites using this bucket**.

**R3. Backup bucket lost.** Live is unaffected. Re-create it (or point
the setting at a new empty bucket in the same region). The next backup
mirrors everything again. Restore points from before the loss are gone.

**R4. Restore the network to an earlier point (bucket and database).**
1. Restore the bucket to the backup run closest to the target time
   (Restore section). This must come first, because the plugin's records
   live in the database.
2. Restore the database from the server backup for the same time.
3. The plugin shows Owner, behind. Run **Audit all sites using this
   bucket**, then **Mark this database as current**.

Done in the wrong order, step 3 still repairs what it can, because the
audit looks for files in the archive.

**R5. Push staging to live, or restore a full backup onto live (any
tool).** Move the database and the files together, so the plugin code
matches the database and media uploaded on staging arrives with its
files. Fix the subsite domains as usual; the plugin doesn't depend on
them. Then do step 3 of R4. Media uploaded on live since staging was
created drops out of the library (a database push effect, not a plugin
one). Avoid uploading on live while staging work is in progress.

**R5a. Push live to staging (refresh staging).** Nothing to do. Staging
stays a copy.

**R6. Move live to a new server.** After the move, the new install shows
Conflict or Copy. Click **Make this the live install** on the new server
only.

## 6. Not covered, stated plainly

- **One access key for live and backup.** The plugin uses one Spaces key
  for both buckets, so a leaked key can delete both. Protection against
  that needs something outside the plugin. Options are a separate
  DigitalOcean account for backups, a key limited to specific buckets,
  or bucket versioning with expiry on the backup bucket. A decision for
  the network owner, not part of this build.
- **A whole-region outage.** The backup bucket must be in the same
  region (#53). Cross-region copies would route every file through the
  WordPress server.
- **Media uploaded on live and dropped by a database push.** The files
  stay in the bucket, untracked. Bringing them back into the library
  would mean re-importing them. Out of scope.
- **Database-level history.** Rows deleted from the plugin's tables
  (for example by deleting a subsite) take their restore history with
  them (#54).

## 7. Decisions needed before building

- **D1. Two copies before local removal (A6).** Decided and built as
  recommended (2026-10-30).
- **D2. Unclaimed means no writes until claimed (B6).** Decided as
  recommended (2026-10-30). One click on live right after deploying.
- **D3. Storage and backup settings read-only on a copy (B5).** Decided
  as recommended (2026-10-30).
- **D4. Timezones.** Answered (2026-10-30): every production subsite
  uses the same WordPress timezone (Settings > General), so nothing
  changes.
- **D5. Setting the install-ID constant on live.** Decided as
  recommended (2026-10-30): the screen and the README suggest it; it is
  not required.

## Sources

- [Cloudways: create a staging environment](https://support.cloudways.com/create-staging-environment-site)
- [Cloudways feedback: staging to live push, URL replacement issue](https://feedback.cloudways.com/forums/961346-product-improvements-add-ons/suggestions/51149248-staging-to-live-push-url-replacement-issue)
- [Cloudways feedback: subsite URL management for staging apps](https://feedback.cloudways.com/forums/961346-product-improvements-add-ons/suggestions/50203590-add-wordpress-subsite-url-management-tool-to-stag)
- [Cloudways blog: WordPress staging](https://www.cloudways.com/blog/wordpress-staging/)
