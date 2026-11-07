<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

final class MediaObjectRepository
{
    use RepositoryWrites;

    public function findByAttachment(int $blogId, int $attachmentId): ?MediaObject
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::objects() . ' WHERE blog_id = %d AND attachment_id = %d',
            $blogId,
            $attachmentId
        ), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    public function findById(int $id): ?MediaObject
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::objects() . ' WHERE id = %d',
            $id
        ), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * @return array<int, int>
     */
    public function idsForSite(int $blogId): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM ' . Tables::objects() . ' WHERE blog_id = %d',
            $blogId
        )));
    }

    /**
     * Used only when the site itself has just been deleted
     * (SiteDeletedSubscriber) — these rows are this plugin's own
     * bookkeeping for a site that no longer exists, not remote bucket
     * content, so removing them isn't the kind of destructive action
     * Safety Rule 8 is about.
     */
    public function deleteAllForSite(int $blogId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::objects() . ' WHERE blog_id = %d',
            $blogId
        ));
    }

    public function findOrCreate(int $blogId, int $attachmentId): MediaObject
    {
        $existing = $this->findByAttachment($blogId, $attachmentId);

        if ($existing !== null) {
            return $existing;
        }

        global $wpdb;

        $now = current_time('mysql');

        $wpdb->insert(Tables::objects(), [
            'blog_id' => $blogId,
            'attachment_id' => $attachmentId,
            'current_revision' => 1,
            'status' => 'local_only',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%d', '%s', '%s', '%s']);

        // findByAttachment rather than trust insert_id, in case a
        // concurrent request already created the row (unique key on
        // blog_id+attachment_id makes the insert fail, not duplicate).
        return $this->findByAttachment($blogId, $attachmentId)
            ?? throw new \RuntimeException('Failed to create or read media object row.');
    }

    /**
     * Every un-offloaded attachment on a site — never-touched ones
     * (no row here yet) and ones stuck at `queued`/`pushing`/`failed`
     * alike. This is the target set for the "push existing media"
     * button, per plan/04-UPLOAD-AND-QUEUE-FLOW.md §3. Excludes
     * `missing`, matching `MediaObject::canBePushed()`: those wait in
     * the site screen's Missing section, where a push could only fail
     * (no local file) or collide (a different file at the key).
     *
     * @return array<int, int>
     */
    public function findUnoffloadedAttachmentIdsForSite(int $blogId): array
    {
        switch_to_blog($blogId);

        try {
            global $wpdb;

            $rows = $wpdb->get_col($wpdb->prepare(
                'SELECT p.ID FROM ' . $wpdb->posts . ' p
                 LEFT JOIN ' . Tables::objects() . " o ON o.attachment_id = p.ID AND o.blog_id = %d
                 WHERE p.post_type = 'attachment' AND p.post_status != 'trash'
                 AND (o.id IS NULL OR o.status NOT IN ('offloaded', 'missing'))",
                $blogId
            ));

            return array_map('intval', $rows);
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Every currently-offloaded attachment on a site, regardless of
     * `has_local_copy` — the Phase 6 audit's candidate set. Deliberately
     * not `findAttachmentIdsForStatusFilter($blogId, 'offloaded')`: that
     * method's `offloaded` option is one specific filter-dropdown value
     * (has_local_copy = 0 only, paired with a separate
     * `offloaded_local_intact` option for the other half) — the audit
     * needs every offloaded attachment, not one half of them.
     *
     * @return array<int, int>
     */
    public function findOffloadedAttachmentIdsForSite(int $blogId): array
    {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            'SELECT attachment_id FROM ' . Tables::objects() . " WHERE blog_id = %d AND status = 'offloaded'",
            $blogId
        ));

        return array_map('intval', $rows);
    }

    /**
     * The audit's candidate set: every offloaded attachment, plus every
     * one an earlier audit marked `missing`, which may be recoverable
     * from the backup now. See plan/12-STAGING-AND-DISASTER-RECOVERY.md A1.
     *
     * @return array<int, int>
     */
    public function findAuditableAttachmentIdsForSite(int $blogId): array
    {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            'SELECT attachment_id FROM ' . Tables::objects() . " WHERE blog_id = %d AND status IN ('offloaded', 'missing')",
            $blogId
        ));

        return array_map('intval', $rows);
    }

    /**
     * Resolves one `OffloadStatusFilter` option to the matching
     * attachment IDs on this site — the same query shape as
     * `findUnoffloadedAttachmentIdsForSite()` for `not_yet_pushed`
     * (no row yet, or `local_only`), a plain status match otherwise.
     * Caller (`MediaLibraryStatusFilter`) is responsible for validating
     * `$status` against `OffloadStatusFilter::isValid()` first — this
     * method doesn't re-check, matching how other status-accepting
     * methods on this class (e.g. `markFailed()`) already trust their
     * caller.
     *
     * @return array<int, int>
     */
    public function findAttachmentIdsForStatusFilter(int $blogId, string $status): array
    {
        global $wpdb;

        if ($status === 'not_yet_pushed') {
            // `$wpdb->posts` is the current site's table, so it must be
            // $blogId's, same as findUnoffloadedAttachmentIdsForSite()
            // (plan/07-OPEN-QUESTIONS.md #56, M4).
            switch_to_blog($blogId);

            try {
                $rows = $wpdb->get_col($wpdb->prepare(
                    'SELECT p.ID FROM ' . $wpdb->posts . ' p
                     LEFT JOIN ' . Tables::objects() . " o ON o.attachment_id = p.ID AND o.blog_id = %d
                     WHERE p.post_type = 'attachment' AND p.post_status != 'trash'
                     AND (o.id IS NULL OR o.status = 'local_only')",
                    $blogId
                ));
            } finally {
                restore_current_blog();
            }

            return array_map('intval', $rows);
        }

        if ($status === 'offloaded' || $status === 'offloaded_local_intact') {
            $rows = $wpdb->get_col($wpdb->prepare(
                'SELECT attachment_id FROM ' . Tables::objects() . ' WHERE blog_id = %d AND status = %s AND has_local_copy = %d',
                $blogId,
                'offloaded',
                $status === 'offloaded_local_intact' ? 1 : 0
            ));

            return array_map('intval', $rows);
        }

        $rows = $wpdb->get_col($wpdb->prepare(
            'SELECT attachment_id FROM ' . Tables::objects() . ' WHERE blog_id = %d AND status = %s',
            $blogId,
            $status
        ));

        return array_map('intval', $rows);
    }

    /**
     * Counts for the per-site status summary. Attachments with no row
     * here yet (never touched) count as `local_only`, same as an
     * explicit row in that state.
     *
     * @return array{local_only: int, queued: int, pushing: int, offloaded: int, failed: int, missing: int}
     */
    public function statusCountsForSite(int $blogId): array
    {
        global $wpdb;

        switch_to_blog($blogId);

        try {
            $total = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash'"
            );
        } finally {
            restore_current_blog();
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) as count FROM ' . Tables::objects() . ' WHERE blog_id = %d GROUP BY status',
            $blogId
        ), ARRAY_A);

        $counts = ['local_only' => 0, 'queued' => 0, 'pushing' => 0, 'offloaded' => 0, 'failed' => 0, 'missing' => 0];
        $touched = 0;

        foreach ($rows as $row) {
            $status = (string) $row['status'];
            $count = (int) $row['count'];

            // A status outside this set (`deleted_locally`) means the
            // WordPress post is gone — plan/04-UPLOAD-AND-QUEUE-FLOW.md
            // §6 keeps the row forever, but it can never be one of the
            // $total currently-existing posts, so it must not count
            // against them here (it previously did, undercounting
            // "local only" by stealing from $total - $touched below).
            if (! isset($counts[$status])) {
                continue;
            }

            $counts[$status] += $count;
            $touched += $count;
        }

        $counts['local_only'] += max(0, $total - $touched);

        return $counts;
    }

    /**
     * Failed pushes, plus (Phase 6) any attachment whose deletion failed
     * to clean up its bucket files — a `deleted_locally` row still
     * carrying a `remote_delete_failed` last error. The latter has no
     * WordPress attachment left to look up, so the "Needs attention"
     * view branches its File/Retry columns on `status` rather than
     * assuming every row here is a live, pushable attachment. See
     * plan/07-OPEN-QUESTIONS.md #46.
     *
     * @return array<int, MediaObject>
     */
    public function findFailedForSite(int $blogId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objects() . " WHERE blog_id = %d
             AND (status = 'failed' OR (status = 'deleted_locally' AND last_error_code = 'remote_delete_failed'))
             ORDER BY updated_at DESC",
            $blogId
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * Every attachment the Phase 6 audit found with neither a local
     * file nor a bucket object — the per-site "Missing" section's data
     * source, each row offering a **Remove attachment** action since
     * there's nothing left anywhere to repair from. See
     * plan/07-OPEN-QUESTIONS.md #47.
     *
     * @return array<int, MediaObject>
     */
    public function findMissingForSite(int $blogId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objects() . " WHERE blog_id = %d AND status = 'missing' ORDER BY updated_at DESC",
            $blogId
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    public function markQueued(int $id): void
    {
        $this->update($id, ['status' => 'queued'], ['%s']);
    }

    public function markPushing(int $id): void
    {
        $this->update($id, ['status' => 'pushing'], ['%s']);
    }

    /**
     * Reverts a `queued`/`pushing` object back to not-yet-started —
     * used when Stop cancels the job that would have moved it
     * forward, per plan/07-OPEN-QUESTIONS.md #23.
     */
    public function markLocalOnly(int $id): void
    {
        $this->update($id, ['status' => 'local_only'], ['%s']);
    }

    /**
     * `$hasLocalCopy` is known directly by the caller at push time
     * (whether retention removed the local file or left it alone) —
     * cheaper and more certain than a second file_exists() check here,
     * and lets `has_local_copy` stay accurate without ever needing a
     * live filesystem scan for display. See
     * plan/07-OPEN-QUESTIONS.md #36.
     */
    public function markOffloaded(int $id, bool $hasLocalCopy): void
    {
        $now = current_time('mysql');

        $this->update($id, [
            'status' => 'offloaded',
            'offloaded_at' => $now,
            'verified_at' => $now,
            'last_error_code' => null,
            'last_error_message' => null,
            'has_local_copy' => $hasLocalCopy ? 1 : 0,
        ], ['%s', '%s', '%s', '%s', '%s', '%d']);
    }

    /**
     * Updates just the local-copy flag — used by `LocalCopyReconciler`
     * (a live re-check while an admin is viewing one specific
     * attachment) and `LocalCleanupService` (right after it removes a
     * file, so it doesn't need to re-check what it just did).
     */
    public function updateHasLocalCopy(int $id, bool $hasLocalCopy): void
    {
        $this->update($id, ['has_local_copy' => $hasLocalCopy ? 1 : 0], ['%d']);
    }

    public function markFailed(int $id, string $errorCode, string $errorMessage): void
    {
        $this->update($id, [
            'status' => 'failed',
            'last_error_code' => $errorCode,
            'last_error_message' => $errorMessage,
        ], ['%s', '%s', '%s']);
    }

    public function markDeletedLocally(int $id): void
    {
        $this->update($id, ['status' => 'deleted_locally'], ['%s']);
    }

    /**
     * The audit found a file of this attachment that it couldn't repair:
     * gone from the local uploads directory, the bucket and the backup
     * (`not_found`), or replaced in the bucket by a different file that
     * is never overwritten without confirmation (`different_file`). The
     * reason is what the per-site "Missing" section shows. See
     * plan/07-OPEN-QUESTIONS.md #47 and
     * plan/12-STAGING-AND-DISASTER-RECOVERY.md A2.
     */
    public function markMissing(int $id, string $reasonCode, string $reasonMessage): void
    {
        $this->update($id, [
            'status' => 'missing',
            'last_error_code' => $reasonCode,
            'last_error_message' => $reasonMessage,
        ], ['%s', '%s', '%s']);
    }

    public function recordRemoteDeleteFailure(int $id, string $errorMessage): void
    {
        $this->update($id, [
            'last_error_code' => 'remote_delete_failed',
            'last_error_message' => $errorMessage,
        ], ['%s', '%s']);
    }

    /**
     * The counterpart to `recordRemoteDeleteFailure()` — nothing
     * cleared this on a later successful retry, so a `deleted_locally`
     * row that failed once but has since actually succeeded kept
     * showing in "Needs attention" forever even though there was
     * nothing left to do. See plan/07-OPEN-QUESTIONS.md #51.
     */
    public function clearRemoteDeleteFailure(int $id): void
    {
        $this->update($id, [
            'last_error_code' => null,
            'last_error_message' => null,
        ], ['%s', '%s']);
    }

    /**
     * Non-blocking note only — status stays `offloaded` (the bucket
     * copy really is verified good; see PushAttachmentService::
     * removeLocalFiles()). Surfaced by OffloadStatusPresenter so it's
     * not silently invisible, per Safety Rule 10.
     */
    public function recordLocalDeleteFailure(int $id, string $errorMessage): void
    {
        $this->update($id, [
            'last_error_code' => 'local_delete_failed',
            'last_error_message' => $errorMessage,
        ], ['%s', '%s']);
    }

    /**
     * Bumps the object to a new revision and returns it — used when
     * the underlying attachment's content changes after it was
     * already tracked (see AttachmentEditedSubscriber), so any job
     * still pending at the old revision is discarded as stale rather
     * than run against data that's no longer current (Safety Rule 7).
     */
    public function bumpRevision(int $id): int
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::objects() . ' SET current_revision = current_revision + 1, updated_at = %s WHERE id = %d',
            current_time('mysql'),
            $id
        ));

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT current_revision FROM ' . Tables::objects() . ' WHERE id = %d',
            $id
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function update(int $id, array $data, array $formats): void
    {
        $this->touchedUpdate(Tables::objects(), $id, $data, $formats);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): MediaObject
    {
        return new MediaObject(
            id: (int) $row['id'],
            blogId: (int) $row['blog_id'],
            attachmentId: (int) $row['attachment_id'],
            currentRevision: (int) $row['current_revision'],
            status: (string) $row['status'],
            offloadedAt: $row['offloaded_at'],
            verifiedAt: $row['verified_at'],
            lastErrorCode: $row['last_error_code'],
            lastErrorMessage: $row['last_error_message'],
            hasLocalCopy: $row['has_local_copy'] !== null ? (bool) $row['has_local_copy'] : null
        );
    }
}
