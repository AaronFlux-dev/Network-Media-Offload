# Technical Identity and Coding Standards

## Technical identity

```text
Plugin directory:        network-media-offload
Text domain:             network-media-offload
Namespace:               NetworkMediaOffload
DB table prefix:         {$wpdb->base_prefix}network_media_   (network-wide tables, see 01-ARCHITECTURE-AND-DATA.md §3)
Options, hooks, actions: network_media_offload_
PHP constants:           NETWORK_MEDIA_OFFLOAD_
Script/style handles:    network-media-offload-
CSS classes and IDs:     nmo-
```

## Platform

- PHP 8.1+
- WordPress 6.4+, Multisite enabled
- Composer for dependency management and PSR-4 autoloading
  (`NetworkMediaOffload\` → `src/`), matching the `src/` layout in
  `01-ARCHITECTURE-AND-DATA.md` §1.
- `aws/aws-sdk-php` as the S3-compatible client for DigitalOcean
  Spaces (the only runtime dependency).

## Code rules

- Modern PHP with strict typing (`declare(strict_types=1);`) where
  practical.
- All database access goes through `$wpdb` with prepared statements.
  No raw string-concatenated SQL.
- Admin screens, AJAX handlers, and the cron processor are thin —
  they translate WordPress input into a call on a Service class (see
  `01-ARCHITECTURE-AND-DATA.md` §2). No business logic lives directly
  in a hook callback, an admin form handler, or an AJAX callback.
- No duplicated logic between the admin UI, the AJAX batch handler,
  and the cron dispatcher for the same operation — same rule as §2,
  restated because it's the easiest discipline to accidentally break
  under time pressure.
- **Before writing a new repeated code shape — a capability+nonce AJAX
  guard, an ID-array-from-`$_POST` extractor, a repository's
  timestamped-update helper, an AJAX batch-handler skeleton
  (candidates/start/tick/stop), a "confirm before enabling" toggle —
  check whether this shape already exists elsewhere in the codebase
  and extend or reuse it.** This generalizes the rule above: the
  duplication risk isn't only within one operation's admin-UI/AJAX/
  cron layers, it's any structurally repeated pattern anywhere in the
  codebase, including ones that look like "just a few lines" each
  time they're retyped. See `07-OPEN-QUESTIONS.md` #38 for the
  duplicated patterns an audit found.
- **Before creating a new class, support file, JS module, or helper,
  first identify the existing class/module that already owns that
  responsibility and extend it when the new behavior fits there.**
  "Small" one-purpose helpers still add a new convention for future
  readers to learn; they are only justified when the codebase does
  not already have an appropriate home, or when extracting the helper
  removes real complexity from multiple existing owners. Do not
  reinvent a parallel abstraction for behavior WordPress core or an
  existing plugin helper already provides.
- **When every caller is inside this plugin and is being updated in
  the same change, update the contract directly instead of adding
  backward-compatibility fallbacks for the old shape.** Internal
  compatibility branches make the current contract harder to see and
  should be reserved for public APIs, persisted data, migrations, or
  cases where old callers can genuinely still exist.
- **When a task explicitly rules out migrations or backward
  compatibility, remove the old internal contract from runtime code,
  tests, and docs in the same change.** Before finishing, grep for the
  old function names, option names, schema columns, placeholders, and
  UI globals. Keeping an old branch "just in case" requires explicit
  approval and a concrete public/persisted-data reason documented in
  the plan.
- **Every table meant to hold at most one row per natural key needs an
  actual database-level `UNIQUE` constraint enforcing it, and every
  "is there already a row for this?" write path uses a real atomic
  upsert (`INSERT ... ON DUPLICATE KEY UPDATE`), never an application-
  level `SELECT` followed by a conditional `INSERT`/`UPDATE`.** A
  look-then-write pattern is a race between the read and the write no
  matter how unlikely two simultaneous callers seem.
- **Every `$wpdb->insert()`/`update()`/`delete()` call's return value
  gets checked**, or the decision not to check it is a one-line
  comment explaining why (e.g. best-effort logging). A silently-failed
  write must never present as a successful save to the admin.
- **Before creating a new queue job, check for an existing pending/
  processing job for the same target** (same media object, same
  revision) rather than trusting the caller not to double-enqueue —
  duplicate jobs racing each other is exactly the class of bug the
  atomic `claimBatch()` design already prevents at the claiming end;
  it needs the same discipline at the creating end.
  `MediaJobRepository::create()` does this check for every caller.
- **Logic implemented in both PHP and JavaScript for the same
  computation (a live preview mirroring a server-side transform, a
  formatter, a validator) must be checked for identical semantics, not
  just visual similarity.** Standard library functions with the same
  name across languages don't always behave the same — e.g.
  `String.prototype.replace()` replaces only the first match;
  PHP's `str_replace()` replaces every match.
- **A method's return type must reflect its actual possible
  outcomes.** Don't declare `bool` for a method that can only ever
  return `true` or throw — either make failure a real return value, or
  use `void` and let the exception be the failure signal.
- Capability checks and nonces on every admin action and AJAX
  endpoint. Sanitize input, escape output.
- Secrets (access key, secret key) never appear in logs, error
  messages, or plain text anywhere after initial save — see
  `02-SAFETY.md` rule 9.
- Every schema change is a versioned migration, forward-only for v1
  (no automatic rollback required, but don't silently alter a
  production table in place).
- **An action that can safely no-op needs that outcome designed as
  its own case, not folded into the same result as actually doing the
  work.** That means: deciding whether the trigger should even be
  shown once there's nothing left to do, and returning a distinct
  result/message for "already done, nothing to change" rather than
  reusing the success path's wording. Being safe to repeat (idempotent,
  won't corrupt anything) is a different property from being honest
  about what repeating it did — found the hard way: pushing an
  already-offloaded attachment safely skipped every file, then
  reported "Pushed and verified N file(s)" as if it had just done the
  work. See `07-OPEN-QUESTIONS.md` #20.

## Testing

- Unit-testable logic (object key generation, state transitions,
  retry/backoff scheduling, idempotency) should not require a full
  WordPress bootstrap to test.
- Every phase's failure paths get tested, not just the happy path —
  see the failure-path list in `06-ROADMAP.md` Phase 5 as the minimum
  bar, applied incrementally as each relevant phase is built rather
  than saved entirely for the end.
- **Verifying a WordPress admin action means driving the real
  WordPress entry point** (`wp-admin/network/edit.php`,
  `wp-admin/admin-post.php`, `wp-admin/admin-ajax.php`), with genuine
  auth/nonce state, not calling the controller's PHP method directly.
  Direct method calls skip WordPress core's own routing/dispatch
  logic — which is exactly where real bugs live (found the hard way:
  a settings-save button silently redirected to the Network Dashboard
  because `network/edit.php` reads its action from `$_GET`, not
  `$_POST`, and no direct-method-call test could ever have caught
  that).
- **Verifying anything meant to be publicly reachable means an actual
  unauthenticated fetch of it**, not just a successful API call with
  the plugin's own credentials. An authenticated `head()` check against
  a bucket can succeed even when the object is private and unreachable
  by a real site visitor — found exactly this way when newly-uploaded
  files returned 403 on a real public fetch despite every authenticated
  check passing.
- **For anything idempotent, test the no-op/already-done case as its
  own scenario — not just the first-time/happy-path case.** A test
  matrix that only ever triggers an action for the first time will
  never exercise the second trigger, which is exactly where a
  misleading result can hide. Applies together with the rule above:
  first-time push, repeat push on the same item, and (for anything
  that operates on a selection) a mixed batch of both are three
  different cases, not one.
- **Never mutate real, currently-in-use credentials or settings to
  force a failure condition, even temporarily and even with a
  programmatic restore step planned.** Force the failure at a layer
  that can't take production configuration down with it instead — a
  disposable test bucket/site, a throwaway client instance built with
  bad credentials rather than the stored ones. Found the hard way: a
  test script overwrote the real stored access key to force an
  auth-failure test, then crashed (on the real bug it was trying to
  expose) before its own restore call ran, leaving production
  credentials broken until manually re-entered. The crash between the
  corrupting step and the restore step is exactly the kind of failure
  a test like this is supposed to be probing for in the first place —
  planning to restore it in code doesn't protect against that. See
  `07-OPEN-QUESTIONS.md` #27.

## When something isn't covered here

If an implementation choice isn't decided by this plan, don't invent
silent behavior — add it to `07-OPEN-QUESTIONS.md`, make a reasonable
default call if one exists, and flag it. See `08-WORKING-RULES.md` for
how these documents stay in sync with what's actually built.
