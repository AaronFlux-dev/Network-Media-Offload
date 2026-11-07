# Multisite and Storage Configuration

## 1. Two settings screens, two audiences

**Network Settings** (its own top-level Network Admin menu item,
super admin only):

- DigitalOcean Spaces access key / secret key.
- Region (the API endpoint is derived from it).
- Bucket mode: **Shared bucket** or **Dedicated bucket per site**.
- If shared: the one bucket name; each site's files are kept under
  that site's fixed `sites/{blog_id}/uploads/{relative_path}` key
  prefix.
- If dedicated: a list of every site on the network with a bucket
  name field for each (blank = not yet configured, offloading stays
  off for that site until it's set).
- Delivery domain per bucket (§5).
- Backup bucket name, retention period, and scheduled hour (Phase 7 —
  see `06-ROADMAP.md` Phase 7 and `07-OPEN-QUESTIONS.md` #53). One
  shared backup bucket for the whole network, same reasoning as
  everything else on this list: one decision, not one per site.

The full screen, including the remaining network-wide options, is in
`05-ADMIN-UI.md` §2.

Site admins cannot see credentials, and cannot change bucket names or
bucket mode (their screen shows their bucket read-only). This was your
explicit call — one centralized point of control
for where data actually goes and what can access it.

**Per-Site Settings** (each site's own Admin → Media → Network Media
Offload):

- Read-only display of which bucket/mode applies to this site (so the
  site admin knows where their files are going, even though they
  can't change it).
- Retention policy for this site: **Keep local files** or **Remove
  local files after verified upload** (your call: site admins choose
  this for themselves).
- On/off toggle: pause automatic offloading for this site.
- Serving toggle: rewrite embedded `/wp-content/uploads/` links in
  public rendered content after local files are removed; the scan does
  not run in admin, AJAX, REST, or Elementor editor/preview contexts.
- Status of this site's media (counts by state), the "push existing
  media" action (see `04-UPLOAD-AND-QUEUE-FLOW.md`), and the cleanup,
  audit, recovery and restore actions described in `05-ADMIN-UI.md`
  §3.

## 2. Bucket mode details

### Shared bucket

One DigitalOcean Space, one set of credentials, every site's files
live under their own folder:

```text
sites/7/uploads/2026/08/photo.jpg
sites/12/uploads/2026/08/photo.jpg
```

### Dedicated bucket per site

Same DigitalOcean Spaces account/credentials, but each site's files go
into that site's own separate Space:

```text
Site 7  → bucket "clientname-media"       → uploads/2026/08/photo.jpg
Site 12 → bucket "clientname-media-two"   → uploads/2026/08/photo.jpg
```

Both modes use one DigitalOcean account and one credential set. The
choice is the network admin's bucket-mode setting (`05-ADMIN-UI.md`
§2).

## 3. Switching bucket mode after sites already have media offloaded

Per safety rule 8 in `02-SAFETY.md` (no silent destructive actions),
changing bucket mode or a bucket name **never** triggers an automatic
move of already-offloaded files. Each `network_media_object_files` row
records the bucket and delivery domain it was pushed with, so existing
files keep being served from wherever they actually are. Only new
pushes/replacements use the new setting. If you later want a real
"migrate existing files to the new bucket" tool, that's a distinct,
explicit, separately-confirmed action — not something a settings
change does on its own.

## 4. Object key format

Fixed for v1, not a user-editable template with arbitrary variables:

- Dedicated mode: `uploads/{relative_path}`
- Shared mode: `sites/{blog_id}/uploads/{relative_path}`

`{relative_path}` is WordPress's own attachment path relative to the
uploads base directory, e.g. `2025/09/photo.jpg`. This is the only path
input and the source of truth: if an attachment's post date is October
but WordPress stored the physical file under `2025/09`, the bucket key
follows `2025/09`. The object key is not a stored or user-editable
template, and any legacy prefix-pattern columns already present in a
database are ignored by current runtime code.

The settings screen shows a live example of what a real key would look
like given the current settings, so the admin isn't guessing.

## 5. Delivery domain

The object key (§4) decides where a file lives *inside* a bucket. The
delivery domain decides what URL WordPress actually shows for it —
these are separate settings.

**Default: the DigitalOcean-provided domain for that bucket.** Each
bucket's public URL is built from the standard DigitalOcean Spaces
domain pattern for that bucket and region:
`https://{bucket}.{region}.digitaloceanspaces.com`
(`Storage\DeliveryUrl::build()`).

**Overridable per bucket, at any time.** Both `shared_delivery_domain`
(shared mode) and each site's `dedicated_delivery_domain` (dedicated
mode) can be set to a custom domain later — a CDN in front of the
bucket, a branded domain, whatever it ends up being. Leaving it blank
always means "use the DigitalOcean-provided domain."

**What a change affects:** the delivery domain in effect is recorded
on each `network_media_object_files` row at push time, and the URL is
built at render time from that row's bucket, domain and object key.
Full URLs are never written into this plugin's tables or WordPress's
own rows. A new delivery domain therefore applies to files pushed
after the change; files already offloaded keep the domain they were
pushed with, so a change never breaks an existing URL. There is no
tool to move existing files to a new domain. See
`07-OPEN-QUESTIONS.md` #24.
