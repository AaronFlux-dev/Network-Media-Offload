# Safety Rules (non-negotiable)

These are architectural invariants, not a nice-to-have layer on top of
the plugin — they're the actual product. Any feature or shortcut that
would violate one of these is not acceptable no matter how convenient
it is.

1. **Verify before trust.** A file in the bucket is never treated as
   the authoritative copy until the plugin has confirmed it's actually
   there and correct (size/checksum match).

2. **Verify before delete.** The local file is never removed until its
   remote copy has been successfully verified. Not "upload succeeded"
   — verified.

3. **Replace before delete.** When a file changes (new upload
   replacing an attachment, regenerated derivatives), the old remote
   copy is never removed until the new one is uploaded and verified.

4. **Never overwrite someone else's object.** If the target bucket
   path is already claimed by a different attachment, stop and report
   it. Never silently overwrite.

4a. **Remote deletion on attachment delete is explicit and off by
    default.** Whether deleting a WordPress attachment also deletes
    its bucket files is a setting the network admin turns on
    deliberately, not implied behavior. Default is off (files stay in
    the bucket, orphaned, rather than risk deleting something a user
    didn't mean to). See `04-UPLOAD-AND-QUEUE-FLOW.md` §6.

5. **Never touch what the plugin doesn't recognize.** An object in the
   bucket that isn't tracked in `network_media_object_files` is never
   auto-deleted or auto-modified.

6. **Retries never corrupt state.** Every job is safe to run twice.
   Running it again converges to the same correct result — it never
   duplicates a record, never re-deletes something already deleted,
   never re-triggers a destructive step that already happened.

7. **Stale jobs never win.** If a job was created for an older version
   of an attachment and the attachment has changed since, the job is
   skipped, not applied.

8. **No silent destructive actions.** Any action that removes a local
   file requires that the user was told, in advance, that this would
   happen — either by explicitly turning on "remove after verified" as
   a retention policy (with a clear explanation shown at the moment
   they turn it on) or by explicitly confirming a bulk action that
   includes deletion.

9. **Secrets never appear in logs, error messages, or the UI in plain
   text after being saved.** Access key and secret key are stored
   encrypted; only a masked value is ever shown after initial save.

10. **When uncertain, keep the local file.** If verification is
    unclear, if the bucket connection fails mid-check, if anything
    about the state is ambiguous — the default is to do nothing
    destructive and surface the uncertainty to the user instead.

11. **A side-effecting hook callback must confirm its trigger reflects
    a real change, and must confirm its own precondition holds before
    enqueuing further work.** A WordPress hook that can fire more than
    once per logical user action (metadata writes during a single
    upload, save routines called from more than one place) must not
    treat every firing as "something changed" — and before creating a
    job whose failure is treated as permanent (no retry), confirm the
    job can actually succeed (e.g. a local file still exists to push)
    rather than discovering it can't only after the job has already
    flipped a healthy record to a failure state. Found by a full-
    codebase audit: `AttachmentEditedSubscriber` re-queued a push job
    on every `wp_update_attachment_metadata` call regardless of
    whether the file actually changed, which — for an attachment
    whose local copy had already been removed by retention — turned a
    correct `offloaded` status into a permanent, unrecoverable
    `Failed` with no bucket-side problem at all. See
    `07-OPEN-QUESTIONS.md` #38.

12. **Check the object, not just the record, before deleting or
    overwriting it.** A record can be out of date (a restored database,
    a file changed outside the plugin), so any delete or overwrite in a
    bucket first confirms the object there is the one the record
    describes (same ETag). If it isn't, leave it alone and report it.
    Before treating a 404 as "missing", confirm the bucket itself is
    reachable. In effect since Phase 7 completion; see
    `12-STAGING-AND-DISASTER-RECOVERY.md` A5.

13. **Only the owning install changes a bucket.** A copy of the
    database (staging, a local copy) never writes to a bucket. The owner,
    running on a database older than the bucket, never deletes from it
    until an audit has reconciled the two. In effect since Phase 8:
    every bucket write goes through `SpacesClient`, which asks
    `BucketOwnership` first and refuses before sending anything. See
    `12-STAGING-AND-DISASTER-RECOVERY.md` Part B and B10.
