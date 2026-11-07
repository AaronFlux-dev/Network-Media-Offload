<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

use NetworkMediaOffload\Queue\RetryPolicy;

if (! defined('ABSPATH')) {
    exit;
}

final class MediaJobRepository
{
    use RepositoryWrites;

    private const STALE_LOCK_MINUTES = 15;

    /**
     * How many jobs have been sitting `pending`, due to run, for
     * longer than $olderThanMinutes without being claimed — the
     * signal behind the queue-health notice in
     * plan/07-OPEN-QUESTIONS.md #22.
     */
    public function countStalePending(int $olderThanMinutes): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE status = 'pending' AND available_at < %s",
            gmdate('Y-m-d H:i:s', current_time('timestamp') - $olderThanMinutes * MINUTE_IN_SECONDS)
        ));
    }

    /**
     * Audit jobs created since `$since` for attachments with a file in
     * one bucket that are still waiting, running, or failed. "Mark this
     * database as current" waits for this to be zero
     * (plan/12-STAGING-AND-DISASTER-RECOVERY.md B6).
     */
    public function countUnfinishedAuditsInBucketSince(string $bucketName, string $since): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::jobs() . " j
             WHERE j.job_type = 'audit_attachment' AND j.status IN ('pending', 'processing', 'failed') AND j.created_at >= %s
             AND EXISTS (SELECT 1 FROM " . Tables::objectFiles() . ' f WHERE f.media_object_id = j.media_object_id AND f.bucket_name = %s)',
            $since,
            $bucketName
        ));
    }

    /**
     * Pending jobs due to run now — "Process queue now" is finished once
     * there are none. Jobs held back for the bucket's owner (`release()`)
     * wait with a later `available_at`, so they don't keep it running.
     */
    public function countDuePending(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE status = 'pending' AND available_at <= %s",
            current_time('mysql')
        ));
    }

    /**
     * Network-wide count of jobs still waiting to be claimed — used by
     * `QueueDrainService` to know when "Process queue now" has nothing
     * left to do, independent of the batch-size-limited count any one
     * `dispatch()` call just processed.
     */
    public function countPending(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE status = 'pending'");
    }

    /**
     * Returns null if no job could be created: the insert failed and no
     * other request created one meanwhile. Logged, never thrown, since
     * this runs inside upload and edit hooks where an exception would
     * break the upload itself. Callers must not record the object as
     * queued in that case (plan/07-OPEN-QUESTIONS.md #56, M2).
     */
    public function create(int $blogId, int $mediaObjectId, int $revision, string $jobType = 'push_attachment'): ?MediaJob
    {
        $existing = $this->findPendingOrProcessing($mediaObjectId, $revision, $jobType);

        if ($existing !== null) {
            return $existing;
        }

        global $wpdb;

        $now = current_time('mysql');

        $wpdb->insert(Tables::jobs(), [
            'job_type' => $jobType,
            'blog_id' => $blogId,
            'media_object_id' => $mediaObjectId,
            'revision' => $revision,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s']);

        // insert_id is 0 after a failed insert, so it can't be trusted;
        // the row is read back instead, which also picks up a job a
        // concurrent request created first.
        $job = $this->findPendingOrProcessing($mediaObjectId, $revision, $jobType);

        if ($job === null) {
            error_log(sprintf('[network-media-offload] Could not create a %s job for media object %d: %s', $jobType, $mediaObjectId, $wpdb->last_error));
        }

        return $job;
    }

    /**
     * A job already pending or processing for this exact (media
     * object, revision, job type) makes a new one redundant — returned
     * instead of inserted, so every caller (`BatchJobRunner`'s
     * per-attachment loop, `AttachmentEditedSubscriber`, a
     * double-clicked "Start") gets the same duplicate-job protection
     * for free, without each needing its own check. Best-effort, not a
     * hard concurrency guarantee — a SELECT-then-INSERT has its own
     * narrow race under two truly simultaneous callers. That's an
     * acceptable gap: the actual hard guarantee against two workers
     * running the *same claimed row* twice is `claimBatch()`'s atomic
     * `UPDATE`, and every job here is safe to run twice regardless
     * (Safety Rule 6). This exists to stop obviously-redundant rows
     * from being created in the first place, not to replace that
     * guarantee. See `07-OPEN-QUESTIONS.md` #38.
     */
    private function findPendingOrProcessing(int $mediaObjectId, int $revision, string $jobType): ?MediaJob
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::jobs() . " WHERE media_object_id = %d AND revision = %d AND job_type = %s AND status IN ('pending', 'processing') LIMIT 1",
            $mediaObjectId,
            $revision,
            $jobType
        ), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * Terminal-status tally for a specific set of job rows — the
     * generic progress source for any queue-driven batch (used by
     * `BatchJobRunner` for job types, like `remove_local_copy`, whose
     * per-item work isn't reflected in a `MediaObject.status` value the
     * way a push is).
     *
     * @param array<int, int> $jobIds
     * @return array{done: int, failed: int, remaining: int}
     */
    public function statusCountsForIds(array $jobIds): array
    {
        if ($jobIds === []) {
            return ['done' => 0, 'failed' => 0, 'remaining' => 0];
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($jobIds), '%d'));

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) as count FROM ' . Tables::jobs() . " WHERE id IN ({$placeholders}) GROUP BY status",
            ...$jobIds
        ), ARRAY_A);

        $counts = ['pending' => 0, 'processing' => 0, 'done' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['count'];
        }

        return [
            'done' => $counts['done'],
            'failed' => $counts['failed'],
            'remaining' => $counts['pending'] + $counts['processing'],
        ];
    }

    /**
     * A job claimed but never marked done/failed (worker crash, PHP
     * timeout mid-run) would otherwise stay `processing` forever.
     * Resetting it back to `pending` here is what makes the queue
     * "survive a cron/worker restart" per the Phase 3 exit condition
     * in plan/06-ROADMAP.md.
     */
    public function reclaimStaleLocks(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::jobs() . "
             SET status = 'pending', locked_at = NULL, lock_token = NULL, updated_at = %s
             WHERE status = 'processing' AND locked_at < %s",
            current_time('mysql'),
            gmdate('Y-m-d H:i:s', current_time('timestamp') - self::STALE_LOCK_MINUTES * MINUTE_IN_SECONDS)
        ));
    }

    /**
     * Atomically claims up to $limit pending, due jobs — a single
     * UPDATE ... LIMIT tagged with a fresh, unique lock_token, then a
     * SELECT for exactly that token. No transaction needed: the
     * UPDATE itself is what prevents two near-simultaneous dispatches
     * (e.g. two sites' wp-cron.php firing close together) from
     * claiming the same row twice.
     *
     * @param array<int, string>|null $jobTypes only these types; null for
     *     all. A copy of the database claims only jobs that don't write to
     *     a bucket (plan/12-STAGING-AND-DISASTER-RECOVERY.md B5).
     * @return array<int, MediaJob>
     */
    public function claimBatch(int $limit, ?array $jobTypes = null): array
    {
        global $wpdb;

        $lockToken = bin2hex(random_bytes(16));
        $now = current_time('mysql');
        $typeFilter = '';

        if ($jobTypes !== null) {
            if ($jobTypes === []) {
                return [];
            }

            $typeFilter = $wpdb->prepare(' AND job_type IN (' . implode(',', array_fill(0, count($jobTypes), '%s')) . ')', ...$jobTypes);
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::jobs() . "
             SET status = 'processing', locked_at = %s, lock_token = %s, attempts = attempts + 1, updated_at = %s
             WHERE status = 'pending' AND available_at <= %s{$typeFilter}
             ORDER BY available_at ASC
             LIMIT %d",
            $now,
            $lockToken,
            $now,
            $now,
            $limit
        ));

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM ' . Tables::jobs() . ' WHERE lock_token = %s', $lockToken),
            ARRAY_A
        );

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * Every still-`pending` job for these media objects, of any type —
     * used when the attachment itself is being deleted
     * (`DeleteAttachmentSubscriber`). One already `processing` is left
     * alone to finish. A batch's Stop uses `deletePendingByIds()`
     * instead. Returns the media object ids whose jobs were removed.
     *
     * @param array<int, int> $mediaObjectIds
     */
    public function deletePendingForMediaObjects(array $mediaObjectIds): array
    {
        if ($mediaObjectIds === []) {
            return [];
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($mediaObjectIds), '%d'));

        $cancelled = $wpdb->get_col($wpdb->prepare(
            'SELECT media_object_id FROM ' . Tables::jobs() . " WHERE status = 'pending' AND media_object_id IN ({$placeholders})",
            ...$mediaObjectIds
        ));

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::jobs() . " WHERE status = 'pending' AND media_object_id IN ({$placeholders})",
            ...$mediaObjectIds
        ));

        return array_map('intval', $cancelled);
    }

    /**
     * Stop for one batch: removes only that batch's own jobs that are
     * still `pending`, by id. Deleting by media object instead would
     * also cancel other work on the same files (an edit's push, a
     * `delete_remote_files` job) and other batches' jobs
     * (plan/07-OPEN-QUESTIONS.md #56, M6). Returns the media object ids
     * whose jobs were removed.
     *
     * @param array<int, int> $jobIds
     * @return array<int, int>
     */
    public function deletePendingByIds(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($jobIds), '%d'));

        $cancelled = $wpdb->get_col($wpdb->prepare(
            'SELECT media_object_id FROM ' . Tables::jobs() . " WHERE status = 'pending' AND id IN ({$placeholders})",
            ...$jobIds
        ));

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::jobs() . " WHERE status = 'pending' AND id IN ({$placeholders})",
            ...$jobIds
        ));

        return array_map('intval', $cancelled);
    }

    /**
     * Removes every job for a site outright, regardless of status —
     * used when the site itself has just been deleted (SiteDeletedSubscriber),
     * so there's nothing left to retry, resume, or report on.
     * deletePendingForMediaObjects() above only ever removes `pending`
     * rows because Stop needs to leave an already-`processing` job to
     * finish; that distinction doesn't matter once the site it would
     * have pushed to no longer exists.
     */
    public function deleteAllForSite(int $blogId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::jobs() . ' WHERE blog_id = %d',
            $blogId
        ));
    }

    /**
     * `$lockToken` null means "no lock context to check" (a caller
     * that didn't go through `claimBatch()`) — falls back to the plain
     * by-id update rather than silently no-op every call. Every real
     * `JobDispatcher` call site has a real token, since it only ever
     * finalizes jobs it just claimed.
     *
     * @return bool whether this caller still owned the row (false
     *     means its lock was reclaimed and someone else already
     *     finalized this job — see H3, plan/07-OPEN-QUESTIONS.md #24).
     */
    public function markDone(int $id, ?string $lockToken): bool
    {
        if ($lockToken === null) {
            $this->update($id, ['status' => 'done'], ['%s']);

            return true;
        }

        return $this->updateIfLocked($id, $lockToken, ['status' => 'done'], ['%s']);
    }

    /**
     * Discarded because the attachment moved on since this job was
     * created (Safety Rule 7, "stale jobs never win") — not a
     * failure, so it's marked `done`, just with a note of why no work
     * happened. Not lock-guarded: this only ever runs before any real
     * work (push or removal) has started, so there's no outcome yet
     * for a second worker to race against or overwrite.
     */
    public function markStale(int $id): void
    {
        $this->update($id, [
            'status' => 'done',
            'last_error_code' => 'stale_revision',
            'last_error_message' => __('Skipped: this attachment changed after the job was created.', 'network-media-offload'),
        ], ['%s', '%s', '%s']);
    }

    /**
     * Puts a claimed job back, untouched, for later: this install may not
     * do it right now (a copy, or a database older than the bucket). The
     * claim's attempt is given back, so waiting never uses up retries or
     * turns into a failure (Safety Rule 13). Lock-guarded like
     * `markDone()`.
     */
    public function release(int $id, string $lockToken, int $delaySeconds, string $reason): bool
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::jobs() . "
             SET status = 'pending', attempts = GREATEST(attempts, 1) - 1, locked_at = NULL, lock_token = NULL,
                 available_at = %s, last_error_code = 'waiting_for_owner', last_error_message = %s, updated_at = %s
             WHERE id = %d AND lock_token = %s",
            gmdate('Y-m-d H:i:s', current_time('timestamp') + $delaySeconds),
            $reason,
            current_time('mysql'),
            $id,
            $lockToken
        ));

        return $result !== false && $result > 0;
    }

    /**
     * Retries are instant (no backoff delay) up to $maxAttempts, per
     * plan/07-OPEN-QUESTIONS.md #21 — decided directly, not a default.
     * See `markDone()` for `$lockToken`/return semantics.
     */
    public function markFailed(int $id, ?string $lockToken, int $attemptsSoFar, int $maxAttempts, string $errorCode, string $errorMessage): bool
    {
        $status = RetryPolicy::nextStatus($attemptsSoFar, $maxAttempts, $errorCode);

        $data = [
            'status' => $status,
            'available_at' => current_time('mysql'),
            'last_error_code' => $errorCode,
            'last_error_message' => $errorMessage,
        ];
        $formats = ['%s', '%s', '%s', '%s'];

        if ($lockToken === null) {
            $this->update($id, $data, $formats);

            return true;
        }

        return $this->updateIfLocked($id, $lockToken, $data, $formats);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function update(int $id, array $data, array $formats): void
    {
        $this->touchedUpdate(Tables::jobs(), $id, $data, $formats);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function updateIfLocked(int $id, string $lockToken, array $data, array $formats): bool
    {
        return $this->touchedUpdateIfMatches(
            Tables::jobs(),
            ['id' => $id, 'lock_token' => $lockToken],
            ['%d', '%s'],
            $data,
            $formats
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): MediaJob
    {
        return new MediaJob(
            id: (int) $row['id'],
            jobType: (string) $row['job_type'],
            blogId: (int) $row['blog_id'],
            mediaObjectId: (int) $row['media_object_id'],
            revision: (int) $row['revision'],
            status: (string) $row['status'],
            attempts: (int) $row['attempts'],
            lastErrorCode: $row['last_error_code'],
            lastErrorMessage: $row['last_error_message'],
            lockToken: $row['lock_token'] ?? null
        );
    }
}
