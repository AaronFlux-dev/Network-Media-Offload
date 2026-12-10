# Network Media Offload

Pushes WordPress Media Library files to DigitalOcean Spaces, safely,
across a WordPress Multisite network. Each site can use a dedicated
bucket or share one bucket with the rest of the network.

## Status

Version 0.2.5. Phases 1 to 8 of
[`plan/06-ROADMAP.md`](plan/06-ROADMAP.md) are built. In short:

- Media Library files are pushed to the bucket manually (one at a time
  or as a selection), automatically (every new upload, in the
  background), or as a whole site's backlog from a per-site screen.
  Every file is verified in the bucket before it is trusted.
- Depending on each site's retention setting, local copies are removed
  once verified, and media keeps displaying from the bucket.
- Offload status is shown throughout the Media Library.
- Per-site tools find and repair files deleted outside the plugin
  (from the bucket or from the server).
- An optional backup bucket keeps a copy of every file, with
  point-in-time restore of a bucket.
- Only the live install changes the buckets: a staging site, a local
  copy, or an older database restored over live never deletes or
  overwrites live files.

The technical plan lives in [`plan/`](plan/00-OVERVIEW.md); this file
only describes what works right now.

## Requirements

- WordPress Multisite, 6.4+
- PHP 8.1+
- Composer
- A DigitalOcean Spaces account and access key/secret key
- On Apache: one `.htaccess` line so a missing `wp-content/uploads/`
  file falls through to WordPress instead of a bare server 404.
  WordPress core's own standard Multisite rewrite rule doesn't do this
  on its own — see `.htaccess-example` in the plugin root for the
  exact line and why. Without it, the raw-upload-link redirect
  described under "Rewrite embedded uploads links" below never runs.

## Setup

1. Run `composer install` in the plugin directory.
2. Network Activate the plugin from Network Admin → Plugins.
3. Go to **Network Admin → Network Media Offload** (its own top-level
   menu item).
4. Enter your DigitalOcean Spaces region (e.g. `nyc3`), access key, and
   secret key.
5. Choose **Shared bucket** or **Dedicated bucket per site**, and
   enter at least one real bucket name.
6. Click **Test Connection** to confirm the plugin can actually reach
   the shared bucket, or every configured dedicated bucket, with those
   credentials.
7. Click **Save Changes**.
8. On the **live site only**, click **Claim these buckets for this
   install** in the "This install" section. Until then nothing is
   uploaded to the buckets or deleted from them. Recommended: first add
   `define('NETWORK_MEDIA_OFFLOAD_INSTALL_ID', 'live');` to the live
   site's `wp-config.php`.

Credentials are encrypted at rest; after saving, only a masked value
(e.g. `••••ab12`) is ever shown again — use **Replace** to change
them.

### Pushing a file

Once connected, open any site's **Media Library** (list view) and use
the **Push to bucket** row action on a single attachment, or select
several and choose **Push to bucket** from the Bulk Actions dropdown
(the Grid view's **Bulk Select** toolbar has the same button).
The row action pushes immediately. The bulk action opens a review
table listing exactly what was selected (already-offloaded attachments
are excluded automatically, with a note if any were). Uncheck anything
you want to skip, then **Start** enqueues the rest through the
background queue with a live progress popup, the same mechanism "push
existing media" uses below.
Either way, pushing uploads the current attachment file, every
derivative size, and WordPress's retained unscaled original for scaled
images, verifies each one actually landed in the bucket correctly, and
marks the attachment offloaded. If "remove local files after verified
upload" is turned on for that site, the local copies are deleted only
after every file verifies — and the attachment keeps displaying
correctly afterward, served from the bucket instead.

Bucket object keys follow WordPress's stored attachment path relative
to the uploads directory. If WordPress says a file lives at
`2025/09/photo.jpg`, the bucket key keeps that `2025/09` path even if
the attachment's post date is in a different month.

A plain-language offload status, shown as a colored pill (Not yet
pushed / Queued / Pushing… / Offloaded / **Offloaded, local copy
intact** / Failed: *reason* / Missing), is shown in the list view's own
column, and in the Grid view attachment details popup and the single
attachment edit screen. Those last two also have their own **Push to
bucket** button (hidden once an attachment is Offloaded or Missing),
and are the only places that status is re-checked live against the
actual file on disk before being shown. The list view and the filter
trust the last known value, for speed. Grid view cards show a small colored status dot in
the top-right corner for at-a-glance scanning. Both the list view and
the Grid view also have a
**Filter by offload status** dropdown (Not yet pushed / Queued /
Pushing… / Offloaded / Offloaded, local copy intact / Failed /
Missing), next to WordPress's own mime-type and date filters.

### Automatic push on new upload

Every new attachment on a connected site (automatic offloading on) is
queued and pushed in the background, with no manual step. A
network-wide cron dispatcher checks the queue every 5 minutes, from
whichever site's WordPress cron happens to fire, since the queue is
shared across the whole network. Because WordPress's own cron only
runs on real site visits, a low-traffic network can see this lag.
Pointing a real server-level crontab at any one site's `wp-cron.php`
keeps it running regardless of traffic. If jobs sit un-pushed for more
than 30 minutes, a network admin sees a plain-language notice about
this in wp-admin, pointing at that fix.

A new upload never takes the name of a file the plugin still holds in
the bucket. If retention removed `report.pdf`'s local copy and someone
uploads `report.pdf` again, the new file is saved as `report-1.pdf`,
just as it would be if the old file were still on disk.

Retries are instant (no waiting between attempts) up to 3 tries by
default, after which the attachment shows `Failed: <reason>` and stays
that way until it's retried (see below). A failure that can never
succeed (no bucket configured, no local file, a different file already
in the bucket) gives up at once. The attempt limit and how many jobs
are processed per check are network-wide filters, with no screen
setting: `network_media_offload_max_attempts` (default 3) and
`network_media_offload_batch_size` (default 5). The 30-minute notice
threshold is `network_media_offload_stale_queue_minutes`.

A network admin can also click **Process queue now** on the network
settings screen to open a progress popup that keeps running the queue
immediately, instead of waiting for the next automatic check — useful
right after configuring things, or on a quiet network where visits
(and so WordPress's own cron) are rare. It keeps going until the
network-wide queue is empty or **Stop** is clicked; stopping only
stops watching — anything already processed stays processed.

Deleting a WordPress attachment also deletes it from the bucket only
if the network admin has turned on "also delete from the bucket" —
off by default, so deleted files' bucket copies are left in place with
no built-in cleanup tool yet. When it's on, the removal goes through
the same background queue every push does, so a failed attempt retries
automatically instead of only ever trying once; if it still can't be
removed after retrying, that shows up in the per-site "Needs attention"
section with its own **Retry delete** action. New sites default to
automatic offloading turned on; the first time a new site's own admin visits
wp-admin, a dismissible notice explains this.

### Per-site screen

Connected sites get a **Network Media Offload** item under their own
**Media** menu, showing which bucket and delivery domain they're using
(set by the network admin), a status summary (Local only / Queued /
Pushing / Offloaded / Failed / Missing), and three settings the site's
own admin controls:

- **Retention** — keep local files as a backup, or remove them once
  confirmed safe in the bucket. Switching to "remove" shows a
  one-time confirmation dialog explaining what that means — including
  that anything reading files directly from the server instead of
  through WordPress's own media URLs (backup plugins, malware
  scanners, some image-editing tools) won't be able to see them
  anymore once removed.
- **Automatic offloading** — on/off for this site's new uploads only.
  Turning it off doesn't affect anything already offloaded, and
  doesn't disable manual pushing (the row action, Bulk Actions, Retry,
  and "push existing media" below all still work) — it only stops new
  uploads from being queued automatically.
- **Rewrite embedded uploads links** — on/off for frontend rendered
  content that contains direct `/wp-content/uploads/` links, including
  the inline `@font-face` stylesheet Elementor Pro's Custom Fonts
  feature prints on every page. It does not run in wp-admin, AJAX,
  REST, or Elementor editor/preview contexts, and it does not disable
  the normal WordPress attachment URL serving for already-offloaded
  media. This setting only covers content WordPress actually renders —
  a direct request for a raw uploads URL from somewhere this plugin
  never gets to rewrite (a link already sent in an old email, a
  bookmark, a hotlink) is handled separately and always, regardless of
  this setting: if the local file is gone, WordPress's own 404 for that
  URL redirects to the verified bucket copy instead. On an Apache
  Multisite install this needs one `.htaccess` line to actually fire —
  see Requirements above and `.htaccess-example` in the plugin root.

**Push existing media to bucket** pushes everything on the site not
yet offloaded (Missing attachments are skipped), through the same
background queue as automatic pushes. It shows the real file count and size first
(cached for a few minutes on a large library, with a **Recalculate**
link to force a fresh count); clicking it opens a review table of
every un-offloaded file (uncheck anything to skip it this run), then
**Start** opens a live progress popup with a working **Stop** button.
Closing the popup or the browser tab doesn't stop it; reopening the
screen while one is still running resumes watching it instead of
starting a second one. Failed attachments show up in a **Needs
attention** list with a per-file **Retry** link and a **Retry all**
button that opens the same kind of review table — over just the
currently-failed files — before re-queuing whatever's still checked.

### Freeing local disk space

Switching a site's retention to "remove after verified" only affects
files pushed from that point on — anything already offloaded while
"keep local files as a backup" was selected keeps its local copy
forever unless something removes it. Two ways to do that
retroactively, both never touching the bucket copy either way:

- **Free local disk space**, on the per-site screen — a review table
  of every offloaded file on the site that still has a local copy
  (with how much space each uses), uncheck anything to keep it for
  now, then remove the rest.
- **Remove local copy from server**, a Media Library Bulk Actions
  entry (also in the Grid view's Bulk Select toolbar) — the same review
  table, but scoped to whatever's selected;
  anything in the selection that isn't offloaded yet or already has no
  local copy is excluded automatically.

Every removal, including the automatic one after "remove after
verified", deletes a local file only when the bucket holds a verified
copy of exactly those bytes: same path, size and MD5 as the current
version's record. Anything else (a file the attachment lists but that
was never pushed, or one whose bytes changed) stays on the server, and
the attachment shows "local copy could not be removed" with how many
files were kept. Push the attachment again, then free its space.

An image edited in WordPress's image editor is pushed as a new version
even when its original was already removed from the server. The
pre-edit files WordPress keeps for **Restore original image** are
pushed and kept in the bucket too, so restoring works after the local
copies are gone.

**Push to bucket** on an offloaded attachment is offered when a
cleanup kept files; it pushes only the files that aren't in the bucket
yet, without changing what's already there.

### Reconciliation and recovery

This plugin verifies a file once, at push time, and trusts that result
afterward — it does not keep re-checking the bucket on its own. If
something outside the plugin entirely deletes a file directly from the
bucket, or directly from the server, nothing notices until one of
these three per-site, on-demand actions is run. None of them run on a
schedule, and none of them take a destructive action automatically —
anything that needs one (pushing again, or removing an attachment with
nothing left anywhere) gets its own button afterward instead.

- **Audit this site** — checks every file of every offloaded attachment
  (the original and each size), and any found missing by an earlier
  audit, against both this server and the bucket, comparing content,
  not just whether a file exists. If the local copy is simply gone but
  the bucket copy is fine, nothing is actually broken (the bucket copy
  is already being served automatically) and the status is just
  quietly corrected. If a file is gone from the bucket and a backup
  bucket is set up (see below), it is copied back from the backup
  automatically. Otherwise, if the file is still on this server, it is
  uploaded again on its own, to its empty location. If no copy exists
  anywhere, the attachment's status becomes **Missing**, listed in its
  own section; every other file of it is still served from the bucket.
  When the original itself is lost, the section offers **Remove
  attachment**. When only some image sizes are lost, **Pull media back
  to server** and then **Regenerate missing derivatives** rebuild them.
  If the bucket now holds a
  *different* file where this one should be, the audit never
  overwrites it (it may belong to another attachment, for example after
  a database restore); it is listed as Missing, with a **Restore from
  backup** button (when a backup bucket is set) that replaces it only
  after you confirm. If the
  bucket itself can't be reached (wrong name, deleted, or a connection
  problem), the audit changes nothing and tries again later.
- **Pull media back to server** — the reverse of "Push existing
  media": downloads any file that's verified in the bucket but missing
  from this server, back to where it was. The bucket copy is never
  touched.
- **Regenerate missing derivatives** — for an attachment whose
  original file is still on this server, restores any missing size
  from the bucket if a verified copy exists there, or regenerates it
  from the original otherwise. Regenerating recreates every current
  size from the original, not only the missing one(s) — WordPress has
  no built-in way to regenerate just one size.

### Backup and restore

Once retention removes a local file, the bucket holds the only copy.
Your host's server backup covers this server's disk and database, not
the bucket. The **Backup** section of the network settings screen
closes that gap.

- **Setup**: create a separate, empty DigitalOcean Space used only for
  backups, and enter its name. It **must be in the same region** as
  your other buckets: DigitalOcean can only copy files between buckets
  in one region. **Test Connection** checks it, and saving warns if it
  can't be reached. Set how many days to keep archived files (default
  30), and optionally an hour for a daily backup. Leaving the bucket
  name blank keeps backup off.
- **What a backup does**: copies every newly offloaded file into the
  backup bucket, and archives any file that was replaced (an edited
  image's previous version) or deleted (with "also delete from the
  bucket" on) into a dated folder. Only then is it removed from the
  live bucket. With backup on, nothing leaves the live bucket without a
  backup copy, but that removal waits for the next backup rather than
  happening immediately. Archived files older than the retention
  period are cleaned up automatically. All copying happens on
  DigitalOcean's side, never through this server.
- **When it runs**: daily at the chosen hour, through WordPress's
  background tasks (a notice appears if no backup has finished in over
  a day, or if the last backup couldn't copy some files). With no hour set, a **Back up now** button appears instead,
  with an optional name and note. Closing its progress window doesn't
  stop the backup.
- **Restore from backup**: pick one bucket and any finished backup
  within the retention period. The screen shows how many files will be
  put back and how many added since will be removed (removed files are
  archived, not destroyed), then restores the bucket to how it was at
  that point. Stop really stops a restore; running it again picks up
  where it left off.
- **Restoring a whole site to a past point**: this restores the bucket
  only. Run it **first**, then restore your host's database backup for
  the same time. This plugin keeps its file history in that database,
  so restoring the database first leaves the bucket restore nothing to
  work from. Afterward, run **Audit all sites using this bucket**: it
  copies back any file the restored database still uses that was
  archived after that point.
- **Local copies wait for the backup**: with a backup bucket set, a
  site set to "remove local copy after verified" keeps each new file's
  local copy until the next backup has copied it, so every file is
  always in at least two places. The backup then removes the local
  copy. "Free local disk space" also skips files not yet backed up.
- **Files deleted from the bucket outside WordPress** (in the
  DigitalOcean dashboard, by a script, or with a leaked key), or a
  whole bucket lost: re-create the bucket with the same name and region
  if needed, then use **Audit all sites using this bucket** on the
  network settings screen. It runs the audit for every site with files
  in that bucket and copies every lost file back from the backup. It
  never overwrites a file that's there.
- **The backup bucket emptied or replaced**: the next backup notices,
  copies everything into it again, and stops offering restore points
  from before, since the archived files they need are gone. A notice
  says so. Each backup also records which backup bucket it used, so
  after switching the backup bucket only backups made with the current
  one are offered for restore.

### Live, staging and restored databases

A staging site, a local copy, or a backup restored on another server
carries this network's whole database, credentials and bucket settings
included. Any hosting setup or tool works the same way here, because
the plugin never relies on the domain (a push rewrites it) or on the
host.

- **Who may change the buckets.** Each install has an **install ID**,
  shown in the "This install" section of the network screen. It comes
  from that server's own database connection, table prefix and path, so
  a copied database gets a different ID on its new server. The database
  records which install owns the buckets, and each bucket holds a small
  private marker naming its owner. Only the owner uploads, deletes,
  backs up or restores.
- **On a staging site or any other copy**: media shows normally from
  the buckets, but nothing is uploaded to them or deleted from them, new
  uploads stay on that server, and the storage and backup settings are
  read only. Every admin screen says so.
- **An older database on live** (a staging site pushed to live, or a
  host or plugin backup restored): the marker shows the bucket is newer
  than the database. Uploads keep going to the bucket, but deletes,
  backups and restores pause, and the network screen says what to do:
  run **Audit all sites using this bucket**, then click **Mark this
  database as current**. The audit brings back any file the database
  still uses that was deleted since.

What to do in each case:

| Situation | Steps |
|---|---|
| Deploying this version | Update live first and claim there. A staging site made afterwards is a copy automatically. Never claim on staging |
| Push staging to live (database and files) | Push database and files together, fix the subsite domains as usual, then audit and mark current as above. Media uploaded on live since staging was made drops out of the library (its files stay in the bucket, untouched) |
| Refresh staging from live | Nothing to do |
| Restore live from any full backup | Restore it, then audit and mark current |
| Put the bucket and the site back to an earlier day | Restore the bucket from its backup **first**, then the database backup for the same time, then audit and mark current |
| Move live to a new server or host | On the new server only, click **Make this the live install**. If the old server wrote within the last day, type the network's domain to confirm. The old server then changes nothing |
| Files deleted from a bucket outside WordPress, or a bucket lost | Re-create the bucket with the same name and region if needed, then run **Audit all sites using this bucket** |

Notes:
- Adding the install-ID constant to live changes its ID once; use
  **Make this the live install** there after adding it.
- A delivery domain or bucket name containing the site's own domain
  (for example `media.example.com`) is rewritten by the usual staging
  search-replace, so media won't load on the copy. The settings screen
  warns about this. The live site is not affected.
- A database-only push onto older plugin code isn't supported: push
  files and database together.

### One-off repair scripts

The plugin does not expose a general WP-CLI command surface, but the
`scripts/` directory contains targeted `wp eval-file` repairs for
specific site issues. They are dry-run first by default.

`scripts/repair-elementor-bucket-upload-links.php` scans Elementor's
`_elementor_data` for verified bucket URLs produced by this plugin and
maps them back to root-relative uploads URLs, for example
`/wp-content/uploads/2026/03/test.txt`. Run it with `blog-id=<id>`
and optionally `post-id=<id>` to inspect the affected posts; add
`execute` only after the dry run shows the expected changes.

`scripts/repair-scaled-original-images.php` scans already-offloaded
scaled images for a missing tracked `_wp_attachment_metadata['original_image']`
file, then pushes and verifies that retained original image into the
same bucket/key scheme as the current attachment file. Run it with
`blog-id=<id>` and `attachment-id=<id>` for a targeted repair, or pass
`all` plus an optional `limit=<n>` for a site scan; add `execute` only
after the dry run shows the expected files.

`scripts/repair-unconfigured-site-push-jobs.php` scans pending
`push_attachment` jobs for sites that are not connected under the
current bucket mode. Run it with optional `blog-id=<id>` and
`limit=<n>` to inspect affected jobs; add `execute` only after the dry
run shows the expected rows. It marks those pending jobs done and
returns queued/pushing media objects to `local_only`.

`scripts/repair-no-local-file-failures.php` scans attachments stuck
`Failed` with a `no_local_file` error (a permanent, unretryable status
this plugin can no longer produce going forward, but pre-existing rows
from before that fix stay stuck) whose local file has since actually
arrived, and re-queues them. Run it with optional `blog-id=<id>` and
`limit=<n>` to inspect affected rows; add `execute` only after the dry
run shows the expected attachments.

`scripts/repair-reused-filename.php` repairs an attachment saved under
the same file names as an older, offloaded one, from before the
held-name check above existed. Its push failed as a collision, and its
files on disk are its only copy. Run it with `blog-id=<id>`,
`attachment-id=<the newer one>` and `held-by=<the older one>`. It
checks that the local files are the newer attachment's (not the
bucket's copy), that no jobs are running for either, and that the new
names are free, then prints the renames. With `execute` it renames the
newer attachment's files to `-1`, updates its metadata (which queues
its push), removes its old never-pushed file rows, and records that
the older attachment has no local copy. The older attachment and its
bucket files are not touched.

`scripts/stop-using-buckets.php` moves every site back to serving its
media from its own server. Dry run by default; with `execute` it turns
automatic offloading off and sets "keep local files" on every site,
pulls all media back, checks every file by size and MD5 (and stops
before changing any URL if one is missing or different), rewrites
bucket URLs saved in content to the local upload URLs, regenerates
Elementor CSS and flushes caches. The buckets themselves are not
touched. It prints how to deactivate the plugin afterwards.

### Deleting this plugin

By default, deleting the plugin through wp-admin leaves every setting
and offload record in place — nothing is destroyed automatically. A
network admin can turn on **"Remove all plugin data if this plugin is
deleted"** on the network settings screen (off by default, one-time
confirmation dialog) if they want a clean uninstall instead. Either
way, nothing already in the bucket is ever touched by uninstalling —
only this plugin's own local settings and offload history.

Once the plugin is deactivated that screen is gone. To remove the data
then, add this to wp-config.php before deleting the plugin:

```php
define('NETWORK_MEDIA_OFFLOAD_REMOVE_DATA_ON_UNINSTALL', true);
```

Deactivating or deleting always removes the plugin's scheduled tasks
from every site. These stay behind by design and are yours to remove
if you want to:

- the `.htaccess` rule from `.htaccess-example`
  (`RewriteRule ^wp-content/uploads/ index.php [L]`), if you added it;
- in each bucket, the ownership marker
  (`.network-media-offload/owner.json`), and everything in the backup
  bucket;
- `_elementor_inline_svg` meta, which is Elementor's own cache of SVG
  icons and still valid.

To move every site back to serving media from its own server before
removing the plugin, use `scripts/stop-using-buckets.php` (below).

## What's NOT yet built

- No dry-run mode, no detailed job/queue internals screen, no
  operation history log — deliberately out of scope for v1, see
  `plan/05-ADMIN-UI.md` §5.
- **One access key for live and backup.** A leaked key can still delete
  from both buckets. Protecting against that needs something outside
  the plugin, such as a separate account or bucket versioning for
  backups (`plan/12-STAGING-AND-DISASTER-RECOVERY.md` §6).

## What this plugin does not do

See [`plan/00-OVERVIEW.md`](plan/00-OVERVIEW.md) for what's
deliberately out of scope (migration between buckets, general WP-CLI
commands, REST API, private/signed media, and so on).
