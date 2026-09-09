# Comparison: media-r2-offload ("bucket-sync" site)

A review of a sibling plugin — `media-r2-offload`, found on the local
"bucket-sync" WP install (`wp-content/plugins/media-r2-offload/`) — which
offloads media to Cloudflare R2 instead of DigitalOcean Spaces. It's a
substantially larger, older, more iterated-on plugin (shared media across
a network, a network-wide "virtual filesystem" of folders, a duplicate
finder, an activity log). This doc is a straight inventory of what it does
differently, read from its own `plan/plan.md`, `plan/feature-change-log.md`,
`plan/client-facing-plugin-overview.md`, `plan/future-ideas.md`, `README.md`,
and verified against its actual source (excluding `vendor/`). It is not a
plan to build any of this — just a record of what exists elsewhere, for
deciding later what (if anything) is worth pulling into this plugin.

Their file/class names are prefixed `MRO_` or `mro_` throughout; kept as-is
below so it's clear which side of the comparison a name belongs to.

## 1. Background job handling — the main point of interest

This is the most relevant section to our own `JobDispatcher`/cron design,
and it comes with a real incident behind it.

**There is almost no cron in their current design.** They started with
WP-Cron (like we did), and deliberately removed nearly all of it. Their own
change log documents why, and it's a stronger version of the same problem
our `05-ADMIN-UI.md` §6 queue-health notice already works around rather
than solves: WP-Cron's pseudo-cron only fires on a real site visit, and in
their production environment it was additionally unreliable — blocked by a
WAF/security plugin, or effectively dead when `DISABLE_WP_CRON` is set
without a real system crontab behind it. Rather than lean harder into "tell
the admin to configure a real crontab" (our current answer, Open Question
#22), they replaced cron-driven batch processing with **admin-browser-poll-
driven** processing:

- A bulk action (their equivalent of our "push existing media") doesn't run
  on a queue a cron dispatcher works through over time. It runs in fixed-size
  chunks, and **each chunk only advances when the browser's own progress-bar
  poll request checks in.** The AJAX endpoint that answers "what's the
  status?" (`mro_get_action_status`) is the same request that triggers the
  next chunk's actual work, if the action is still `running`. No separate
  cron tick exists for these at all.
- The one place they kept true background scheduling is retry-with-backoff
  for a single failed item: `as_schedule_single_action()` if Action
  Scheduler happens to be present, else `wp_schedule_single_event()` as a
  fallback — exponential backoff (30s, 60s, 120s… capped at 15 minutes),
  not our flat "instant retry, 3 attempts" policy.
- **The incident**: an earlier version kept a WP-Cron tick running
  *alongside* the poll, meant as a harmless assist for when nobody had the
  tab open. It wasn't harmless — two independent drivers reading and
  overwriting the same saved progress state raced, and a real batch's
  results (a shared-media duplicate scan) were silently lost in production.
  The fix was removing the second driver entirely, not just locking around
  it, plus switching every progress poller from a naive fixed `setInterval`
  to a self-rescheduling `setTimeout` that only re-polls after the previous
  request actually returns (`MROCommon.createPoller()`,
  `assets/js/mro-common.js`).
- Concurrency is otherwise guarded by a plain transient lock
  (check-then-set, not atomic) per action, adequate in their design only
  because the sole real racer is the same admin's own sequenced poller — not
  a substitute for real locking if two admins could plausibly run the same
  action at once.
- Duplicate/racing writes at the data layer are guarded harder than the
  transient lock alone would suggest: a real unique key
  (`attachment_id`, `r2_key`) on their tracking table with insert-then-
  fallback-to-update on collision; an actual compare-and-swap `UPDATE ...
  WHERE folder_id IS NULL` for claiming a shared-media slot (a losing race
  returns a real conflict error, not a silent overwrite); and a genuine
  MySQL `GET_LOCK()`/`RELEASE_LOCK()` around cross-attachment delete
  decisions for a shared R2 key, closing a window where two attachments
  sharing one object could each see the other's row still present and both
  skip the real delete.

**Where this differs from us, concretely**: our `JobDispatcher` is a real
persistent job queue (`network_media_jobs` table) that a network-wide cron
tick works through regardless of whether anyone has a tab open — closer to
the "actual queue" they still keep for nothing but retries. Their bulk
actions have no such persistent, cron-advanced queue at all; progress only
moves while a browser is actively polling. This is a real tradeoff, not a
strict downgrade: it sidesteps WP-Cron's reliability problem entirely for
the case that problem actually threatens (a large one-time batch an admin
is watching), at the cost of a batch job doing nothing at all if every tab
watching it is closed mid-run. Our own automatic-per-upload queue doesn't
have this problem today since it's not something an admin watches — but
our "push existing media" flow is exactly the case their fix targets, and
it currently depends on the same AJAX-loop-plus-cron-safety-net model they
found could race.

**Worth adopting, most likely**: their diagnosis that a page-visible bulk
action doesn't need cron as its actual driver — the browser tab open to
watch it can drive it directly, with cron (or nothing) as the true
fallback for "what if nobody's watching," rather than both driving it at
once. If we ever have two drivers touching the same progress state (cron
tick + AJAX poll) at the same time, that's the exact bug they hit — worth
auditing for in `ExistingMediaPushService`. Their self-rescheduling
`setTimeout` poller (versus a fixed-interval one) is a small, cheap fix
worth checking our own JS against regardless of the rest.

**Probably not worth adopting**: replacing our persistent cron-driven queue
with pure browser-poll-driven advancement for automatic per-upload pushes.
Their model works because their heavy batch actions are always admin-
initiated and admin-watched; our automatic upload path has no admin
watching by design, so a real queue a cron tick advances is the right tool
for that case, and is already what we have.

## 2. Progress tracking / progress popup

Also directly relevant to our own popup (`nmo-existing-push-progress`).

- Pure AJAX polling against `admin-ajax.php` — no Server-Sent Events, no
  WebSockets, same category of mechanism we use.
- A small custom modal/progress-bar system of their own
  (`assets/js/mro-modal.js`, `assets/js/mro-dashboard.js`) rather than a
  WordPress or third-party dialog component — a stat-tile dashboard
  (Synced/Pending/Retrying/Failed counts) where each tile opens a popup
  instead of an always-rendered table.
- Progress state lives in a plain WP option per action key
  (`mro_action_status_{key}`, or a site option for the two network-wide
  actions), holding status (`idle`/`queued`/`awaiting_selection`/`running`/
  `complete`/`error`/`stopped`), a message, and while running,
  `units_completed`/`units_total`/`current_label`. We use a transient for
  the same purpose; theirs is a durable option, which is why their popups
  can resume cleanly after a full page reload with no TTL to outlive.
- **A "review before running" step we don't have**: three of their five
  bulk actions compute the full candidate list on the very first tick and
  pause in an `awaiting_selection` state, showing every candidate in a
  checkbox table (all pre-checked) instead of immediately processing. The
  admin can uncheck specific items before clicking Start. Closing the popup
  while still in this pre-run review state is treated as cancellation
  (their modal's close handler calls the stop endpoint); once Start is
  actually clicked, closing the popup no longer stops anything. This is a
  materially different shape than our "Push existing media to bucket"
  button, which has no review/selection step before starting.
- Resume-after-close works the same way ours is intended to: state persists
  server-side, so reopening the popup (even after a real reload) re-polls
  and picks up wherever the run actually is. The caveat above (their
  advancement is tied to the poll itself, not to a cron tick) means a run
  they'd call "resumed" only keeps moving while *something* is actively
  polling it — ours keeps moving via cron even with the popup fully closed,
  which is arguably the stronger guarantee given the tradeoff described in
  §1.
- Every batched action, not just destructive ones, gets a visible Stop
  button. Stopping never undoes completed work — same principle we already
  follow.

**Worth adopting**: the pre-run review/selection table for a bulk action is
a genuinely different, more cautious UX than "click one button and it just
starts," and would slot naturally alongside our existing "push existing
media" preview count — right now we show a count and a size, then just
start; they show the actual list and let the admin narrow it first. Also
worth copying outright: closing an *unstarted* review popup should cancel
it, exactly as theirs does, rather than leaving an orphaned queued state
around.

**Not obviously worth adopting**: moving our progress state from a
transient to a plain option purely for durability — our transient already
has a long enough TTL for this use case (Open Question #17), and a
transient's built-in expiry is a feature, not a gap, against a truly
abandoned run.

## 3. Everything else notable

Broader inventory, not scored for adoption — some of this only makes sense
given their extra scope (shared media, a virtual folder tree) and has no
direct equivalent in what we've scoped:

- **Shared Library / "virtual filesystem"** is not a real PHP stream-wrapper
  filesystem — it's a database-only virtual folder tree (two tables:
  shared folders, shared media placement) layered on top of real R2
  objects. Moving an item between folders only ever moves a database row;
  it never touches the bucket. Nothing in our plan has an equivalent
  feature (we have no cross-site media sharing at all), so this is scope,
  not a technique to borrow.
- **Per-site participation gate**: a network setting can exclude specific
  sites from the plugin entirely — no automatic offload, no dashboard menu,
  no REST routes, real 404s rather than a permission error — without
  orphaning that site's already-synced files (URLs and deletes for already-
  offloaded media keep working). Our per-site "automatic offloading" toggle
  is narrower by design (pauses new uploads only, per your existing
  decision in Open Question #23) — this is a materially bigger switch than
  ours, closer to "this site doesn't exist to the plugin," and not
  something we've been asked to build.
- **No encryption of stored credentials** for their own R2 keys — relies
  entirely on transport-level HTTPS. Notably weaker than our own approach
  (network option, AES-256-GCM at rest), not something to adopt.
- **No multipart upload** — reads the whole file into memory and does one
  signed PUT, guarded by refusing files over ~40% of PHP's memory limit
  rather than streaming. We reached a related but distinct conclusion this
  session (§ Open Question #30): we also don't do multipart, but for a
  different reason (multipart's ETag breaks our checksum verification, not
  a memory concern) — worth knowing both plugins land on "no multipart,"
  for different reasons, since it suggests multipart is a rare need for
  this class of plugin generally.
- **Hand-rolled SigV4 signing**, not through an SDK — we use
  `aws/aws-sdk-php` for this; no reason to prefer their approach.
- **URL rewriting keyed only on sync status**, independent of whether the
  local file was actually deleted — different from our pinned-bucket
  approach (Open Question #24's fix) of trusting `file_exists()` over
  current settings. Ours is the more defensive of the two given the exact
  bug we found and fixed this session (URLs breaking after a settings
  change); no reason to move toward theirs.
- **A durable "recovery marker"**: every synced attachment gets its R2 key
  stored in its own postmeta, independent of their tracking table, so a
  lost/reset tracking table can still be reconciled directly against the
  bucket. We don't have an equivalent — our per-file `bucket_name`/
  `delivery_domain` pinning (added this session) covers URL-correctness
  but not "what if the whole `network_media_objects` table were lost."
  Possibly worth a future Open Question if that scenario ever seems
  plausible for this project; not raised as urgent here.
- **"Sync from bucket" derivative grouping**: recognizes filename suffix
  patterns (`-{width}x{height}`, `-scaled`, `-e{timestamp}`) so a
  reconciliation import folds derivatives back into one attachment instead
  of creating a disconnected attachment per file. We have no
  bucket-to-WordPress import feature at all, so this has no direct
  equivalent to compare against.
- **Duplicate finder** across manually-copied "Shared/"-prefixed objects,
  offering delete-or-replace-with-shared-reference (using WordPress's
  `import_id` attachment-ID-reuse trick). Out of our scope entirely.
- **Activity log**, capped at 200 most-recent rows, oldest pruned on write,
  recording completed operations only. We deliberately chose not to build
  an operation history log (`plan/05-ADMIN-UI.md` §5, restated in
  `README.md`'s "What's NOT yet built") — worth knowing this is exactly
  the kind of thing that gap refers to, in case it's revisited later.
- **Retry philosophy**: exponential backoff, and a distinct terminal
  `local_missing` status for genuinely unrecoverable items with no retry
  button offered at all — stronger than our flat instant-retry policy
  (though we do already skip retrying our own set of permanent error
  codes, added this session, which is the same idea in a narrower form).
- **Uninstall/deactivation**: same core philosophy as ours (uninstall drops
  plugin data only, never touches the bucket; deactivation does nothing
  destructive) — but their deactivation flow intercepts the Plugins-page
  link with a confirm dialog offering site-only vs. network-wide data
  purge, gated by a scope embedded directly in the nonce action name
  rather than trusted from a posted field. That specific detail exists
  because they found and fixed a real vulnerability where
  `is_network_admin()` was unconditionally false inside their AJAX handler
  — worth remembering as a class of bug (trusting a request-scoped
  capability check inside `admin-ajax.php`, where that context doesn't
  exist) if we ever add a scope-sensitive AJAX action of our own.
- **Testing approach**: two PHPUnit suites — one integration, one fully
  offline against a hand-built fake `$wpdb`/WP-function bootstrap with no
  real WordPress install at all. No JS test harness; JS changes are
  verified by live browser passes instead. We've stayed closer to "always
  real WordPress, real API calls" throughout (per our own standing testing-
  rigor rule) — their offline suite is a different tradeoff (faster,
  broader unit coverage) we haven't needed, not a gap in what we've done.
- **Doc-sync discipline**: their `.claude/CLAUDE.md` requires three docs
  (`README.md`, `plan/plan.md`, `plan/feature-change-log.md`) to be updated
  together for any user-facing or architectural change, changelog written
  first. This is close to the same discipline we've already been keeping
  across `README.md`, `CHANGELOG.md`, and `plan/07-OPEN-QUESTIONS.md` this
  session — not a new idea, just confirmation the same discipline holds up
  on a much larger, longer-lived plugin too.
