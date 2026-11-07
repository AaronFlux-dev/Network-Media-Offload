# Staging Copies and Disaster Recovery

Status: **Part A is built** (Phase 7 completion) and **Part B is built**
(Phase 8), both 2026-10-30, released in 0.2.0. This file describes the
design as built. Why each part was needed, the approaches rejected and
what the reviews found are in `07-OPEN-QUESTIONS.md` #54 and #55.

## 1. The problem

Two gaps, found while reviewing Phase 7 against how the network is
actually run.

1. **A file lost from the live bucket outside the plugin couldn't be
   brought back**, even though the backup bucket held a copy. With
   "remove local copy after verified" on, the audit had no local copy
   to re-push, so it marked the attachment Missing. Restore only undoes
   removals the plugin itself made.
2. **A copy of the site wrote to the live buckets.** A staging site,
   from any host or tool, is a copy of the live database, and the
   database holds the Spaces credentials (the encryption key is a
   network option, not a `wp-config.php` value, see
   `07-OPEN-QUESTIONS.md` #8), the bucket names and the queue. So
   staging could push, delete, run backups and run restores against the
   live buckets. The same is true of a copy pulled into LocalWP, and of
   the live site itself after its database is replaced by an older one
   (a staging push, or a server backup restore).

The goal for both parts is the same: no state of the network, however it
was reached, lets the plugin delete or overwrite a file it can't prove is
its own, and every file the plugin has ever verified can be brought back
from a copy it can prove is correct.

## 2. What the design relies on

**From the code:**

- A file's bucket key is its uploads path (`ObjectKeyGenerator::generate()`),
  for example `uploads/2026/10/photo.jpg`. Two separate servers can each
  create a different `photo.jpg` in the same month, and both would map
  to the same key.
- A push never overwrites a different object: an existing object with a
  different ETag is reported as a collision.
- Stored times come from each subsite's WordPress timezone setting
  (`current_time()`), not the server's clock (D4).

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

Built from existing pieces: the audit job, `BackupFileCopier`, the
`current/` and `archive/` layout, and the review-table popup.

### A1. The audit checks every file, by content

For each attachment the audit visits, every current-revision file row
(original and each size) is checked with one HEAD, comparing the ETag
with the row's recorded MD5, not only existence
(`AttachmentAuditor`). On Spaces requests are not billed, so ten HEADs
per attachment is a time cost only.

Before any 404 is trusted, the audit confirms the bucket itself exists
(`SpacesClient::bucketExists()`). If it doesn't, or can't be read, the
job fails as a connection failure and retries, and nothing is changed
(Safety Rules 10 and 12).

The audit also visits attachments already marked `missing`, so files
that earlier audits gave up on are re-checked now that a backup copy
may exist.

### A2. Outcomes per file

| Live bucket | Result |
|---|---|
| matches the row | ok; `has_local_copy` corrected if wrong |
| missing | **copied back from the backup (A3)** if a copy exists. Otherwise, if this server still has the file, it is uploaded again on its own to its empty key and verified like a push. Otherwise lost |
| a different file | **never overwritten automatically.** Reported as "a different file is at this location", with a per-attachment **Restore from backup** action that needs confirmation |

Recovery is preferred over re-uploading even when a local copy exists:
it avoids the upload and keeps the row's verified history.

The attachment's outcome is one pure function,
`AttachmentAuditor::outcome()`: a different file anywhere wins, then
lost, otherwise ok. An ok attachment is `offloaded`. Otherwise it is
`missing`, with a reason in `last_error_code`:

- `different_file`: some key holds a different file.
- `sizes_lost`: only some sizes are gone everywhere. The message points
  to Pull media back to server, then Regenerate missing derivatives.
- `not_found`: the original itself is gone everywhere. Only this reason
  offers **Remove attachment**.

Only the lost or replaced files leave `verified`. Every other file of a
`missing` attachment is still served from the bucket
(`MediaObject::isServedFromBucket()`), and a lost size falls back to the
original. A replaced file's wrong content is not served.

The "different file" case covers two situations that look the same from
the bucket and must be treated the same way. One is a file overwritten
out of band, for example with a compromised key. The other is a file
that now belongs to an attachment this database doesn't know about,
after an older database is restored. Overwriting is only right in the
first case, so it is never automatic. **Restore from backup**
(`AttachmentAuditor::restoreFromBackup()`) runs the audit again with
overwriting allowed, and needs the current owner (B10).

### A3. Where a backup copy is looked for

In order, stopping at the first copy whose ETag matches the row's
recorded MD5 (`BackupFileCopier::findBackupCopy()`):

1. `<backup>/<source>/current/<key>`, the mirror.
2. `<backup>/<source>/archive/<date>/<row id>/<key>` for each dated
   folder, newest first. The folder list comes from one `listFolders()`
   call per request. Row ids survive a database restore, so this finds
   a file that live archived after the database being audited was
   taken, when `archived_at` is no longer recorded.

A missing backup bucket is an error (the job retries), not "no copy",
which would mark recoverable files missing. A found copy is copied back
with `SpacesClient::copy()` as public-read and verified by ETag, the
same check every Phase 7 copy uses. It is only written if the live key
is still empty when checked immediately before the copy.

### A4. Audit all sites

Recovering from a bulk delete in the DigitalOcean dashboard, or from a
whole bucket being lost, means auditing every site that uses that
bucket. The network settings screen has **Audit all sites using this
bucket** (`NetworkAuditService`), which queues the same
`audit_attachment` job for every attachment with a current file in that
bucket and shows progress from the queue's own counts. Its run state is
kept in `RunState`. Stop only stops watching. This is the "recover a
whole bucket" action too: re-create the bucket with the same name and
region, then run it.

### A5. Backup and restore safeguards

Every delete or overwrite first confirms the object is the row's own
file (Safety Rule 12):

- **Mirror checks the source before copying.** If the live object is
  gone or its ETag doesn't match the row, the mirror is skipped and the
  row is left for the audit, so a wrong file never replaces a good
  `current/` copy.
- **Archive checks the live object before copying and again before
  deleting.** A key holding a different file is never copied into the
  archive or deleted. A row whose `archived_at` is set is trusted only if
  that archive copy still exists and matches. If another live row uses
  the same key, the object is that row's, and this row is just retired.
- **Archive with the source already gone.** Once the bucket is confirmed
  to exist, the file is looked for in the backup (A3). If a matching
  copy is found, `archived_at` is recorded from it and the row is marked
  `deleted`. If not, the row is marked `missing` and logged. Either way
  the row stops failing every backup.
- **Bring back checks the destination.** If the key already holds the
  same file, the row is just marked restored. If it holds a different
  file, it is skipped and logged, never overwritten. It is only copied
  when the key is empty and no other live row uses it.
- **Immediate delete (backup off) checks the object first**
  (`DeleteRemoteFilesService::removeFromLiveBucket()`). An object whose
  ETag doesn't match the row isn't this row's file and is left alone. A
  404 counts as gone only once the bucket is confirmed.
- **Backup bucket reset detection.** At the start of each backup run,
  the most recently mirrored file's `current/` copy is checked. If the
  backup bucket exists and that copy is gone, the bucket was emptied or
  replaced: every mirrored marker is cleared so the run mirrors
  everything again, restore points made with that backup bucket before
  the reset are hidden because their archives are gone, and the health
  notice says so. Resets are recorded per backup bucket, so another
  backup bucket's restore points are unaffected.

### A6. Two copies before local removal (decision D1)

With a backup bucket configured, "remove local copy after verified"
waits until the file is also mirrored (`backed_up_at` set), so a new file
always exists in two places. The backup queues the existing
`remove_local_copy` job once every current file of an attachment is
mirrored. All three local-removal paths (after a push, the
`remove_local_copy` job, and "Free local disk space") check the same
condition. With backup off, nothing changes.

Cost: local copies stay on disk until the next backup run, at most a day
with a schedule. With no schedule, they stay until "Back up now" is
clicked, which the overdue notice already covers.

### A7. Part A tests

Unit tests include `BackupFileCopierTest` (with the SDK `MockHandler`)
and `AuditOutcomeTest`. Real-bucket runs use only
the test buckets `spacestest` and `nmo-test-backup-20261028`, never
production buckets: `tests/Integration/backup-restore-e2e.php`
section 10 (recovery) and `tests/Integration/backup-admin-entry-points.php`
section 5 (the network audit and "Restore from backup" over real HTTP,
including a forged nonce). They cover: a lost size or a whole
attachment recovered from `current/`; a file archived after an older
copy of the rows was taken, recovered from `archive/`; no copy anywhere;
a wrong or deleted bucket (nothing changes); a different file at the
key (not overwritten until confirmed); the mirror, archive, bring-back
and backup-off delete guards; an emptied backup bucket; and local
removal waiting for the mirror. The browser test (`tests/Browser/`)
drives the same screens in Chrome.

### A8. Build notes

Where the build added to or differed from the original plan:

- **Restore points record their backup bucket** (column
  `network_media_backup_runs.backup_bucket_name`, database version
  1.9.2). Restore only offers runs made with the current backup bucket,
  so switching away and back doesn't hide good restore points. Runs
  from before 1.9.2 are attributed to the bucket configured at upgrade
  time, and runs with no recorded bucket (backup was off at the
  upgrade) are matched to the current one.
- **"Different file" is stored as status `missing`** with
  `last_error_code = 'different_file'`, reusing the existing Missing
  section, filter and counts instead of adding a new status.
- **"Push existing media" skips Missing attachments**, matching
  `MediaObject::canBePushed()`. A push could only fail or collide for
  them. Found by the browser test.
- The first build reset a whole attachment to `local_only` to re-push
  it when one file was gone. An independent review found this stopped
  serving every other file and could leave rows `failed` forever, so
  the single-file upload in A2 replaced it.

## 4. Part B: only the owning install changes a bucket (Phase 8)

### B1. How an install knows who it is

Each install computes an **install fingerprint** at runtime
(`InstallFingerprint`) from values that are never stored in the database
and that a push never replaces: a hash of `DB_HOST`, `DB_NAME`,
`DB_USER`, the table prefix, and the WordPress install path (`ABSPATH`).
Two installs with separate databases must differ in at least the
connection or the prefix, on any host. A database copied somewhere else
keeps its data but runs under the target's `wp-config.php`, so the
fingerprint changes. A database pushed onto live takes live's
fingerprint, because live's connection doesn't change.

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
the hash) and server, so live and staging can be compared side by side.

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
constant isn't set.

### B2. Two records of ownership

1. **In the database:** `network_media_network_settings.owner_fingerprint`,
   set when the network claims its buckets. A copy carries live's value
   but computes its own fingerprint, so **a copy knows it is a copy from
   its own database, without reading the bucket.** This costs nothing
   per request.
2. **In each bucket the plugin writes to** (live buckets and the backup
   bucket): a private object at `.network-media-offload/owner.json`
   (`OwnerMarker`) holding the owner's fingerprint, a readable label
   (network domain and server hostname, for messages only), a
   **sequence number**, and the time of the last write (UTC). The
   leading dot keeps it apart from every key the plugin generates
   (`uploads/...`, `sites/...`) and from every backup namespace, since
   bucket names can't start with a dot. Retention pruning never touches
   it.

The table `network_media_bucket_state` holds, per bucket name, the
sequence this database last wrote, when it was found to be behind, and
when its reconciliation audit started.

### B3. The sequence number: is this database older than the bucket?

Before an install's first write to a bucket in a request, under a
per-bucket `NamedLock` (waiting up to 5 seconds):

1. Read the marker fresh.
2. If the marker's sequence is higher than this database's, **this
   database is behind**: live wrote to this bucket after this database
   was taken. Record `behind_since`. Writes continue (pushes are
   allowed while behind), but deletes are refused.
3. Increase the database's sequence first, then write the marker. If
   the marker write fails, the request makes no writes to that bucket,
   and the action fails as a connection failure.

Database first, then marker: a crash between them leaves the database
ahead, which is harmless. The reverse order would make live flag itself
as behind. The lock stops two concurrent requests from writing the
marker out of order.

This is per bucket. If live never wrote to bucket C after the database
was taken, the database's view of C is still accurate and C needs no
reconciliation.

A snapshot taken partway through a request (after the increase, before
the writes) isn't caught by the number. What it can miss is that one
batch's in-flight work, and the existing retry rules already handle
that: a re-run push finds its own upload by ETag, and an archive with
its source gone is resolved by A5.

An hourly cron check, and every load of the network screen, reads each
bucket's marker (never writing), so a database that went behind is
flagged even if nothing tries to write.

### B4. States

| State | Meaning | How it's detected |
|---|---|---|
| **Owner, current** | This is the live install, and its database is up to date | Fingerprint matches; marker sequence not ahead |
| **Owner, behind** | Live install, but its database is older than the bucket (after a staging push, or a database restore) | Marker sequence ahead of the database, or `behind_since` already set |
| **Copy** | Staging, or any other copy of the database | Stored owner fingerprint differs from this install's |
| **Unclaimed** | No owner recorded yet (first run after this update) | No stored owner |
| **Conflict** | This database says it is the owner, but the bucket says another install is | Marker owner differs |

### B5. What each state may do

Every bucket write goes through `SpacesClient`, so its write methods
(`put`, `copy`, `delete`, `deletePrefix`) check the guard as a final
backstop, and fail closed. Services check the state before starting, so
blocked work is never started, never uses up retry attempts, and never
flips a record to Failed. The queue only runs job types the current
state allows. Blocked jobs stay pending.

| Action | Owner, current | Owner, behind | Copy / Unclaimed / Conflict |
|---|---|---|---|
| Show media from the bucket | yes | yes | yes |
| Read the bucket (pull to server, regenerate derivatives from the bucket, restore preview, Test Connection) | yes | yes | yes |
| Push new files (never overwrites, by design) | yes | yes | **no** |
| Audit, including recovering a file from backup into an empty key (A3) | yes | yes | **no** |
| Restore from backup over a different file (A2) | yes | **no** | **no** |
| Delete from a bucket, archive, backup run, restore, retention pruning | yes | **no** | **no** |
| Change storage or backup settings | yes | yes | **no** (shown read-only, explained) |
| Remove local copies (affects only this server) | yes | yes | yes |
| Database-only bookkeeping (marking obsolete) | yes | yes | yes |

Why a copy can't even push new files: a staging upload pushed to the
live bucket can take a key that live needs later. Live's own upload of
another `photo.jpg` that month would then fail as a collision. Copies
stay strictly read-only.

Why the owner may push while behind: a push never overwrites anything,
and blocking it would stop every live upload from offloading until the
reconciliation audit finishes. That would be after every staging push,
which is a routine event.

### B6. Leaving a state

- **Unclaimed → Owner.** If every bucket marker that exists already
  names this install's fingerprint, it is adopted silently. This
  happens when live claimed first and a database from before the update
  was pushed or restored onto it. Otherwise a network admin clicks
  **Claim these buckets for this install**. The confirmation shows the
  network domain, the server hostname and every bucket involved, and
  says to do this only on the live site.
- **Copy or Conflict → Owner (a deliberate move).** **Make this the live
  install** is for real moves (a server migration, a new host). If
  another install wrote to the buckets within the last 24 hours, the
  confirmation names it and when it wrote, and the admin also has to
  type the network domain, because the other install is probably still
  running. Each marker is rewritten to name this install, keeping its
  sequence. The old install finds itself in Conflict on its next
  request and changes nothing.
- **Behind → Owner, current.** **Audit all sites using this bucket**
  (A4) runs, then **Mark this database as current** becomes available.
  It stays unavailable until an audit was started after the bucket was
  found behind and none of that audit's jobs is still pending,
  processing or failed. Accepting sets the database's sequence to the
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
   "This database is older than the bucket" and what to do.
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
tool).** Same as a staging push: behind, then audit, then accept. Files
deleted since the backup point are recovered from the archive (A3
step 2), because the restored database no longer records where they
were archived.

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
| E1 | Staging and live on the same server or database server, or in one database with different prefixes | Connection or prefix differs, so different fingerprints. `NamedLock` names include the fingerprint so the two don't block each other |
| E2 | Subsites come back as subdomains of the main domain after a push, until fixed by hand | Domains are not used for detection (B1). The plugin behaves the same before and after the domain fix |
| E3 | A push replaces only the files, not the database | The database and its sequence are unchanged, so nothing changes for the plugin. The plugin code may now be a different version (E14) |
| E4 | Both servers live at once during a migration | Only the marker's owner writes. The other is Conflict |
| E5 | Marker deleted, database says owner | Re-created by the owner on its next write. If the most recently verified file in that bucket is gone too, the bucket was probably emptied, and a notice says to run A4. The notice clears when that audit starts |
| E6 | Live bucket deleted and re-created empty | Same as E5, then A4 recovers every file from backup |
| E7 | Backup bucket emptied or replaced | A5 reset detection (the most recently mirrored file's `current/` copy is gone while the bucket exists) |
| E8 | Bucket unreachable when reading the marker | Not an ownership block: the work is tried and fails as a connection failure under the normal retry rules, and the write itself is still refused |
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
| E19 | A host where database names repeat across environments | `NETWORK_MEDIA_OFFLOAD_INSTALL_ID` constant (B1) |
| E20 | `DB_HOST` written differently after a host change (`localhost` vs `127.0.0.1`) | Fingerprint changes, so the install shows as a copy (`BucketOwnership::installState()`). That is safe, and **Make this the live install** fixes it |
| E21 | `search-replace` across all tables, run by a tool or by hand | Nothing the plugin decides with contains a domain: the fingerprint is a hash, object keys are upload paths, and bucket names aren't site domains. One exposure: a **delivery domain** or **bucket name** containing the site's domain (for example `media.gonsd.com`) would be rewritten on staging and break image URLs there. The network settings screen warns when either contains one of the network's domains |
| E22 | Two installs with identical fingerprints | Sequence safety net (B1, last paragraph). Recommend the constant |
| E23 | A push overwrites live's uploads folder | Local copies may appear or disappear. The audit corrects `has_local_copy`, staging's uploads arrive with their files, and nothing in the bucket is affected |
| E24 | A backup from before Phase 8 is restored (database and files) | Old code with no guard comes back with it. Nothing can prevent that. Re-deploy the current plugin, then the restored database is handled as behind |
| E25 | A backup plugin restores an archive onto live | Same as any older database: behind, audit, accept |

### B9. Part B tests

`tests/Integration/ownership-e2e.php` runs these against the test buckets
only, on throwaway tables, playing other installs through the
`network_media_offload_install_fingerprint` filter:

- A copy: every entry point (queue, Process queue now, backup, Back up
  now, restore, push, delete, settings save) leaves the bucket listing
  and marker unchanged, and no job uses an attempt or changes status.
- Staging push simulation: snapshot the plugin's tables, make writes,
  put the snapshot back. Behind is detected. Pushes work, deletes and
  the backup don't. The audit runs, accept unlocks, and everything
  resumes.
- Equal sequences after a push with no live writes: nothing pauses.
- First claim, silent adoption, Conflict, and taking over (including the
  24-hour typed confirmation).
- Marker missing with the bucket intact, marker missing with the bucket
  emptied, bucket unreachable.
- Two concurrent writers never move the marker's sequence backwards.
- Two installs with identical fingerprints: whichever writes second is
  behind and can't delete, and they can never both be current.
- `wp search-replace` across all tables: the plugin's state, owner and
  sequences are unchanged.

Unit tests cover the state decision, the marker, the fingerprint, the
`SpacesClient` backstop (no request is sent when refused, with
`MockHandler`) and the queue's claim and release SQL. The browser test
covers claiming, a simulated staging push through to "Mark current",
and a staging copy, in Chrome.

### B10. Build notes

- **Where it lives.** `BucketOwnership` (Services) decides everything and
  is `SpacesClient`'s `WriteGuard`: `put()` and `copy()` ask
  `beforeWrite()`, `delete()` and `deletePrefix()` ask `beforeDelete()`,
  and a refusal (`BucketWriteRefused`) is thrown before any request is
  sent. Only `SpacesClient::forBucket()` attaches the guard, and every
  production client is built through it. The marker is read and written
  by an unguarded client (`readOwnerMarker()`/`writeOwnerMarker()`),
  since the guard itself relies on it.
- **The marker handshake (B3) runs on the first actual write** to a
  bucket in a request, not when a service checks. Checks (`isBlocked()`)
  only read the marker, once per bucket per request.
- **Behind is persistent.** Once found, `behind_since` keeps the bucket
  behind until "Mark this database as current", even after pushes while
  behind have raised the sequence past the marker's.
- **Queue.** A copy or an unclaimed network claims only the job types
  that never write to a bucket (`remove_local_copy`, `pull_attachment`,
  `regenerate_derivatives`). The owner claims everything and puts back
  (`MediaJobRepository::release()`) any job whose bucket it may not
  change right now, with its attempt given back and a five-minute wait.
  "Process queue now" finishes when no job is due, rather than when none
  is pending. A push that finds ownership changed mid-request
  (`PushResult::NOT_OWNER`) waits rather than fails.
- **Site actions on a copy** (push existing media, retry, audit, the
  Media Library bulk push) are refused at the start with the reason
  (`BucketOwnership::refusal()`), instead of queueing jobs that only
  wait. The shared popup shows a refused start's message.
- **The audit doesn't run on a copy**, because it can copy files back
  into the bucket, which is a write.
- **"Restore from backup" (overwrite) needs the current owner**, not
  just an owner: on a database older than the bucket, the "different"
  file may be one live uploaded since.
- **The backup run pauses while any bucket it deletes from is
  blocked** (the backup bucket and every live bucket with tracked
  files), not only the backup bucket.

## 5. Runbooks

Plain steps for whoever runs the network. `README.md` carries the
operator version of these.

**R1. Files deleted from the live bucket outside the plugin** (dashboard,
script, compromised key). Run **Audit all sites using this bucket**.
Recoverable files are copied back from the backup. Anything still
listed as missing had no copy anywhere.

**R2. Live bucket lost entirely.** Re-create it with the same name and
region. Run **Audit all sites using this bucket**.

**R3. Backup bucket lost.** Live is unaffected. Re-create it (or point
the setting at a new empty bucket in the same region). The next backup
copies everything again. Restore points from before the loss are no
longer offered.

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
as a copy. Click **Make this the live install** on the new server only.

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

## 7. Decisions

All decided 2026-10-30.

- **D1. Two copies before local removal (A6).** Built as recommended.
- **D2. Unclaimed means no writes until claimed (B6).** One click on
  live right after deploying.
- **D3. Storage and backup settings read-only on a copy (B5).** The form
  is disabled and a save is refused on the server too.
- **D4. Timezones.** Every production subsite uses the same WordPress
  timezone (Settings > General), so archive dates needed no change.
- **D5. Setting the install-ID constant on live.** Recommended on the
  screen and in the README, not required.

## Sources

- [Cloudways: create a staging environment](https://support.cloudways.com/create-staging-environment-site)
- [Cloudways feedback: staging to live push, URL replacement issue](https://feedback.cloudways.com/forums/961346-product-improvements-add-ons/suggestions/51149248-staging-to-live-push-url-replacement-issue)
- [Cloudways feedback: subsite URL management for staging apps](https://feedback.cloudways.com/forums/961346-product-improvements-add-ons/suggestions/50203590-add-wordpress-subsite-url-management-tool-to-stag)
- [Cloudways blog: WordPress staging](https://www.cloudways.com/blog/wordpress-staging/)
