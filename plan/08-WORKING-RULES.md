# Working Rules for Development

Three documents stay live for the whole build. None of them are
written once and left alone — all three get touched as part of the
same work that changes what they describe, not reconstructed later
from memory or git log.

```text
plan/          — the technical plan (this folder)
README.md      — plugin root, what the plugin actually does right now
CHANGELOG.md   — plugin root, one entry per meaningful change
```

## 1. `plan/*.md`

If an implementation decision made while coding contradicts, corrects,
or adds detail to something written in `plan/`, the plan gets updated
in the same piece of work — not "later," not "at the end of the
phase." A plan file that no longer matches what the code actually does
is a bug in the documentation and gets treated like one.

This includes updating `07-OPEN-QUESTIONS.md` the moment a real
question comes up during implementation — it's the running list of
things that need a decision, not a one-time artifact from planning.

**Scope changes get planned before (or as part of) the work that
implements them — never after.** This applies whether the scope change
turns up while coding (a gap the plan didn't cover) or is asked for
directly in conversation (a new feature, a bulk action, a UI addition).
Either way: figure out which phase it actually belongs in, update
`06-ROADMAP.md` (and whichever other plan file the feature touches —
`05-ADMIN-UI.md` for UI, `01-ARCHITECTURE-AND-DATA.md` for schema,
etc.), and log the phase-placement reasoning in
`07-OPEN-QUESTIONS.md` — all before or alongside writing the code, not
as a cleanup pass afterward. "We built it, then wrote it down" is the
same bug as a stale doc: the plan stops being a reliable description
of what the plugin actually does the moment code and documentation
diverge, even briefly.

## 2. `README.md`

User/operator facing. Describes what the plugin can actually do
**right now** — not the roadmap, not what's planned, not what a
future phase will add. If Phase 3 (automatic new-upload offload) isn't
built yet, the README doesn't mention it as something the plugin does.

Update it at the close of every phase in `06-ROADMAP.md`, before that
phase is considered done (see §6 below).

Minimum contents once there's something to say:
- What the plugin does, in plain language.
- Requirements (WordPress/PHP versions, DigitalOcean Spaces account).
- Setup steps as they actually exist today.
- What's NOT yet built, briefly — so nobody reports a missing feature
  as a bug.

## 3. `CHANGELOG.md`

One entry per meaningful change, added as part of the commit/work that
made the change. [Keep a Changelog](https://keepachangelog.com) style:

```text
## [Unreleased]
### Added
### Changed
### Fixed
### Removed
```

Each entry: one line, plain language, no jargon that isn't already
explained elsewhere. Reference the phase where it's useful context,
e.g. "Phase 2: attachment push now verifies checksum before marking
offloaded."

**Don't log:** internal refactors invisible to behavior, formatting-
only changes, or plan-doc-only edits (those are just doc history, not
a product change).

**Do log:** anything that changes what the plugin does, any schema
change, any new setting, any fixed bug — especially anything touching
a rule in `02-SAFETY.md`.

## 4. Migration/repair scripts for anything beyond automatic migration

`Schema::maybeMigrate()` already handles ordinary schema evolution on
its own, automatically, the moment new code loads — no manual step,
covered in `01-ARCHITECTURE-AND-DATA.md`. Most changes don't need
anything more than that: `status`/`job_type` columns are free-text
`VARCHAR`, so a new value (a new status, a new job type) never needs a
migration at all, and a straightforward backfill belongs as its own
method inside `Schema::migrate()` (see its existing
`backfill*`/`migrate*` methods) so it runs unattended, not as a
separate script someone has to remember to execute.

Write a script under `scripts/` instead — as part of the same piece of
work that makes the change, not a follow-up — only when fixing or
deploying something requires an action `Schema::migrate()` genuinely
can't take unattended: recovering specific rows a bug already left in
a bad state before the fix landed, re-deriving a value from an
external system (the bucket) rather than a pure DB read, or anything
an admin should be able to review/scope/approve before it runs rather
than have happen silently on the next page load.

Follow the pattern already established in this folder (e.g.
`scripts/repair-no-local-file-failures.php`), not a one-off shape per
script:
- A WP-CLI `wp eval-file` script — refuses to run at all unless
  `WP_CLI` is defined, never a raw PHP file meant to be hit over HTTP
  or run bare.
- **Dry-run by default.** Reports exactly what it would change and
  changes nothing until re-run with an explicit `--execute` flag.
- Re-checks each row's live state at execute time, not just whatever
  it saw during the dry-run scan — something else (a real push, a
  manual edit, another admin) may have already moved it on since.
- Scoped filters (`--blog-id`, `--limit`, etc.) wherever it's plausible
  an admin would want to run it against one site or a bounded batch
  first, rather than the whole network in one pass.
- Explicit, line-by-line reporting via `WP_CLI::log()` /
  `WP_CLI::success()` / `WP_CLI::warning()` — never a silent change.

Log it in `CHANGELOG.md` like any other change, and reference it from
the `07-OPEN-QUESTIONS.md` entry for whatever it's fixing or enabling,
the same way existing repair scripts are already cross-referenced.

## 5. Periodic independent audits

At meaningful milestones (end of a phase, before a release, after a
run of related feature work), run a code audit by a reviewer with no
prior context on the recent work — deliberately not primed with
`plan/`, `README.md`, or the conversation history that produced the
code, the same way `10-BUCKET-SYNC-COMPARISON.md`'s original review
was run. Focus areas: DRY violations (duplicated logic, parallel
implementations of the same concept) and correctness edge cases
(races, silent failures, multisite pitfalls, security). A reviewer who
already knows the design rationale tends to unconsciously accept it; a
fresh read catches what a spec-anchored review won't. Findings get
logged in `07-OPEN-QUESTIONS.md` and fixed or explicitly deferred with
a stated reason — never left silently unaddressed.

## 6. Definition of done for a phase

A phase in `06-ROADMAP.md` isn't done because its exit condition
technically passed. It's done when, additionally:

1. `plan/*.md` matches what was actually built — no stale or
   contradicted docs.
2. `README.md` describes only what's actually usable right now.
3. `CHANGELOG.md` has entries for what changed in that phase.
4. No rule in `02-SAFETY.md` was weakened to get there.
5. If anything in the phase needs action on an already-live install
   beyond what `Schema::maybeMigrate()` already does automatically, a
   `scripts/` migration/repair script covers it (see §4) — not a note
   to "remember to run something by hand" when it ships.

If any of these five are missing, the phase isn't finished yet, even
if the feature works.
