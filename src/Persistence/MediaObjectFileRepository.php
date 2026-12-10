<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

final class MediaObjectFileRepository
{
    use RepositoryWrites;

    /**
     * Every verified file across every revision — used when an
     * attachment is deleted outright and Safety Rule 3 no longer
     * applies (there's no "new" revision to replace it with, so
     * everything still in the bucket for this object should go).
     *
     * @return array<int, MediaObjectFile>
     */
    public function getAllVerifiedForObject(int $mediaObjectId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE media_object_id = %d AND status = 'verified'",
            $mediaObjectId
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * Verified files left behind by a revision this attachment has
     * since moved past — Safety Rule 3 ("replace before delete") is
     * what these are for: safe to clean up once, and only once, the
     * new revision now current has itself been verified.
     *
     * @return array<int, MediaObjectFile>
     */
    public function getVerifiedForPreviousRevisions(int $mediaObjectId, int $currentRevision): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE media_object_id = %d AND revision < %d AND status = 'verified'",
            $mediaObjectId,
            $currentRevision
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * Every verified file for one media object at one specific
     * revision — the current file set a push would act on. Used by
     * Phase 6's audit (to reset the whole current file set off
     * `verified` when the bucket copy is gone, not just the main file's
     * own row — `PushAttachmentService::push()` re-pushes the current
     * file set together) and by "pull media back to server" /
     * "regenerate missing derivatives" (to know every file that's
     * supposed to exist and where it lives in the bucket). See
     * plan/07-OPEN-QUESTIONS.md #47/#48.
     *
     * @return array<int, MediaObjectFile>
     */
    public function getVerifiedForRevision(int $mediaObjectId, int $revision): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE media_object_id = %d AND revision = %d AND status = 'verified'",
            $mediaObjectId,
            $revision
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * The current file set the audit checks: verified files, plus any
     * an earlier audit marked `missing`, so a file once given up on is
     * looked for again now that a backup copy may exist. See
     * plan/12-STAGING-AND-DISASTER-RECOVERY.md A1.
     *
     * @return array<int, MediaObjectFile>
     */
    public function getTrackedForRevision(int $mediaObjectId, int $revision): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE media_object_id = %d AND revision = %d AND status IN ('verified', 'missing')",
            $mediaObjectId,
            $revision
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * Whether every current file of this attachment has a copy in the
     * backup bucket — the condition for removing its local copy while
     * backup is configured, so a new file is never in only one place.
     * See plan/12-STAGING-AND-DISASTER-RECOVERY.md A6.
     */
    public function allBackedUp(int $mediaObjectId, int $revision): bool
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS total, SUM(backed_up_at IS NULL) AS pending FROM ' . Tables::objectFiles() . "
             WHERE media_object_id = %d AND revision = %d AND status = 'verified'",
            $mediaObjectId,
            $revision
        ), ARRAY_A);

        return is_array($row) && (int) $row['total'] > 0 && (int) $row['pending'] === 0;
    }

    /**
     * The verified file most recently mirrored into the backup bucket:
     * its `current/` copy must still be there unless the backup bucket
     * was emptied or replaced.
     */
    public function findLatestMirrored(string $backupBucket): ?MediaObjectFile
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE status = 'verified' AND backed_up_at IS NOT NULL
             AND bucket_name <> '' AND bucket_name <> %s ORDER BY backed_up_at DESC, id DESC LIMIT 1",
            $backupBucket
        ), ARRAY_A);

        return is_array($row) ? $this->fromRow($row) : null;
    }

    /**
     * The file most recently verified in one bucket: if even this is gone
     * along with the ownership marker, the bucket was probably emptied
     * (plan/12-STAGING-AND-DISASTER-RECOVERY.md E5).
     */
    public function findLatestVerifiedInBucket(string $bucketName): ?MediaObjectFile
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE status = 'verified' AND bucket_name = %s ORDER BY verified_at DESC, id DESC LIMIT 1",
            $bucketName
        ), ARRAY_A);

        return is_array($row) ? $this->fromRow($row) : null;
    }

    /**
     * Used only when the owning media objects' site has just been
     * deleted (SiteDeletedSubscriber) — these rows are this plugin's
     * own bookkeeping, not remote bucket content.
     *
     * @param array<int, int> $mediaObjectIds
     */
    public function deleteForMediaObjects(array $mediaObjectIds): void
    {
        if ($mediaObjectIds === []) {
            return;
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($mediaObjectIds), '%d'));

        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::objectFiles() . " WHERE media_object_id IN ({$placeholders})",
            ...$mediaObjectIds
        ));
    }

    public function findByRelativePath(int $mediaObjectId, int $revision, string $relativeLocalPath): ?MediaObjectFile
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d AND revision = %d AND relative_local_path = %s',
            $mediaObjectId,
            $revision,
            $relativeLocalPath
        ), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * File names this site's records still hold in one uploads folder,
     * lowercased, limited to names starting with `$namePrefix`. Every
     * status but `deleted` counts: verified, obsolete and missing files
     * are (or may come back) in the bucket at that key, and pending or
     * failed ones are about to be. WordPress only checks the local
     * folder when it names an upload, so once retention removed the
     * local copy it would hand the same name to a new file. See
     * plan/07-OPEN-QUESTIONS.md #57.
     *
     * @return array<int, string>
     */
    public function heldFilenamesInFolder(int $blogId, string $relativeDir, string $namePrefix): array
    {
        global $wpdb;

        $folder = $relativeDir === '' ? '' : trailingslashit($relativeDir);

        $paths = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT f.relative_local_path FROM ' . Tables::objectFiles() . ' f
             JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id
             WHERE o.blog_id = %d AND f.status <> 'deleted' AND f.relative_local_path LIKE %s",
            $blogId,
            $wpdb->esc_like($folder . $namePrefix) . '%'
        ));

        $names = [];

        foreach ($paths as $path) {
            $path = (string) $path;
            $name = substr($path, strlen($folder));

            // The LIKE is a prefix match, so a subfolder whose name
            // starts the same way would match too.
            if (! str_contains($name, '/')) {
                $names[] = strtolower($name);
            }
        }

        return array_values(array_unique($names));
    }

    public function findVerifiedCurrentByRelativePath(int $blogId, string $relativeLocalPath): ?MediaObjectFile
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT f.* FROM ' . Tables::objectFiles() . ' f
             JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id AND o.current_revision = f.revision
             WHERE o.blog_id = %d
               AND o.status = 'offloaded'
               AND f.relative_local_path = %s
               AND f.status = 'verified'
             LIMIT 1",
            $blogId,
            $relativeLocalPath
        ), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * Finds the existing row for this exact physical file (by
     * revision + relative path) or creates one as `pending` —
     * repository-level idempotency, since the schema itself has no
     * unique constraint on that combination (Safety Rule #6: retries
     * never duplicate a record).
     */
    public function upsertPending(
        int $mediaObjectId,
        int $revision,
        string $relativeLocalPath,
        string $objectKey,
        string $bucketName,
        ?string $deliveryDomain,
        string $fileRole,
        string $mimeType,
        int $expectedSize
    ): MediaObjectFile {
        $existing = $this->findByRelativePath($mediaObjectId, $revision, $relativeLocalPath);

        if ($existing !== null) {
            return $existing;
        }

        global $wpdb;

        $now = current_time('mysql');

        $wpdb->insert(Tables::objectFiles(), [
            'media_object_id' => $mediaObjectId,
            'revision' => $revision,
            'relative_local_path' => $relativeLocalPath,
            'object_key' => $objectKey,
            'bucket_name' => $bucketName,
            'delivery_domain' => $deliveryDomain,
            'file_role' => $fileRole,
            'mime_type' => $mimeType,
            'expected_size' => $expectedSize,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']);

        return $this->findByRelativePath($mediaObjectId, $revision, $relativeLocalPath)
            ?? throw new \RuntimeException('Failed to create or read media object file row.');
    }

    public function markUploading(int $id): void
    {
        $this->update($id, ['status' => 'uploading'], ['%s']);
    }

    /**
     * `archived_at`/`backed_up_at` are cleared because they describe an
     * earlier copy of this row's file: a row can come back to `verified`
     * after being removed (a restore, then a re-push), and the new bytes
     * have neither been mirrored nor archived. Left in place, a stale
     * `archived_at` would make a later sweep trust an archive copy that
     * isn't of these bytes.
     */
    public function markVerified(int $id, int $remoteSize, string $etag, string $checksum): void
    {
        $this->update($id, [
            'status' => 'verified',
            'remote_size' => $remoteSize,
            'etag' => $etag,
            'checksum' => $checksum,
            'verified_at' => current_time('mysql'),
            'archived_at' => null,
            'backed_up_at' => null,
        ], ['%s', '%d', '%s', '%s', '%s', '%s', '%s']);
    }

    public function markFailed(int $id): void
    {
        $this->update($id, ['status' => 'failed'], ['%s']);
    }

    /**
     * Carries a verified file into a newer revision of its attachment,
     * unchanged: same key, bucket, checksum and backup state. Used for
     * WordPress's kept originals after an edit (plan/07-OPEN-QUESTIONS.md
     * #64), which stay in use although the new revision didn't push them.
     */
    public function moveToRevision(int $id, int $revision): void
    {
        $this->update($id, ['revision' => $revision], ['%d']);
    }

    public function markMissing(int $id): void
    {
        $this->update($id, ['status' => 'missing'], ['%s']);
    }

    public function markDeleted(int $id): void
    {
        $this->update($id, ['status' => 'deleted'], ['%s']);
    }

    /**
     * Phase 7: removed from use but still in the live bucket, waiting
     * for the next backup sweep to archive it and then delete it. Only
     * ever set while a backup bucket is configured — see
     * `DeleteRemoteFilesService::removeFromLiveBucket()`.
     */
    public function markObsolete(int $id): void
    {
        $this->update($id, ['status' => 'obsolete'], ['%s']);
    }

    public function markBackedUp(int $id): void
    {
        $this->update($id, ['backed_up_at' => current_time('mysql')], ['%s']);
    }

    /**
     * Set the moment this file's archive copy is confirmed, before the
     * live copy is deleted. Its date is the `archive/<date>/` folder that
     * holds the bytes, which is how a restore finds them later.
     */
    public function markArchived(int $id, string $archivedAt): bool
    {
        return $this->touchedUpdateIfMatches(Tables::objectFiles(), ['id' => $id], ['%d'], ['archived_at' => $archivedAt], ['%s']);
    }

    /**
     * Whether a different row currently has this bucket and object key
     * as a live (verified) file. Keys come from the file's path, not the
     * row, so a re-uploaded or edited-in-place file can share a key with
     * an older row — and the object in the bucket is then the live
     * row's, whatever the older row says.
     */
    public function hasOtherLiveRowForKey(string $bucketName, string $objectKey, int $exceptId): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::objectFiles() . " WHERE bucket_name = %s AND object_key = %s AND status = 'verified' AND id <> %d",
            $bucketName,
            $objectKey,
            $exceptId
        )) > 0;
    }

    /**
     * When the backup bucket changes, nothing is in the new one yet:
     * every file has to be mirrored again. `archived_at` is left alone,
     * since the archive step re-checks that its copy exists.
     */
    public function clearBackedUp(): void
    {
        global $wpdb;

        $result = $wpdb->query('UPDATE ' . Tables::objectFiles() . ' SET backed_up_at = NULL WHERE backed_up_at IS NOT NULL');

        if ($result === false) {
            error_log('[network-media-offload] Could not reset backed_up_at after the backup bucket changed: ' . $wpdb->last_error);
        }
    }

    /**
     * Back in the live bucket after a restore. `archived_at` is cleared
     * because that archive copy is no longer this row's latest history
     * (and may be pruned later), and `backed_up_at` because the sweep's
     * `current/` mirror of it was removed when it was archived.
     */
    public function markRestored(int $id): void
    {
        $this->update($id, ['status' => 'verified', 'archived_at' => null, 'backed_up_at' => null], ['%s', '%s', '%s']);
    }

    /**
     * Copied back into the live bucket by the audit (or found there
     * after all). `backed_up_at` is only kept when the copy came from
     * the `current/` mirror, which is then still in place; a file brought
     * back from an archive folder is mirrored again by the next backup.
     */
    public function markFound(int $id, bool $mirrorStillInPlace): void
    {
        $mirrorStillInPlace
            ? $this->update($id, ['status' => 'verified'], ['%s'])
            : $this->update($id, ['status' => 'verified', 'backed_up_at' => null], ['%s', '%s']);
    }

    /**
     * Superseded or deleted files waiting to be archived, network-wide.
     * Paged by id so one sweep visits each row once, even ones that fail
     * — those stay `obsolete` and the next sweep retries them.
     *
     * @return array<int, MediaObjectFile>
     */
    public function findObsoleteForBackup(string $backupBucket, int $afterId, int $limit): array
    {
        return $this->findForBackup("status = 'obsolete'", [], $backupBucket, $afterId, $limit);
    }

    /**
     * Verified files not yet mirrored into the backup bucket's
     * `current/` folder.
     *
     * @return array<int, MediaObjectFile>
     */
    public function findUnmirroredForBackup(string $backupBucket, int $afterId, int $limit): array
    {
        return $this->findForBackup("status = 'verified' AND backed_up_at IS NULL", [], $backupBucket, $afterId, $limit);
    }

    /**
     * Restore, "remove" half: files in this bucket that are live now
     * (verified, or obsolete and not yet archived) but didn't exist yet
     * at `$restorePoint`. See plan/07-OPEN-QUESTIONS.md #53.
     *
     * @return array<int, MediaObjectFile>
     */
    public function findAddedSince(string $bucketName, string $restorePoint, int $afterId, int $limit): array
    {
        return $this->findForBackup(...$this->addedSinceCondition($bucketName, $restorePoint), afterId: $afterId, limit: $limit);
    }

    public function countAddedSince(string $bucketName, string $restorePoint): int
    {
        return $this->countWhere(...$this->addedSinceCondition($bucketName, $restorePoint));
    }

    /**
     * Restore, "bring back" half: files in this bucket that existed at
     * `$restorePoint` and were archived out of the live bucket after it.
     *
     * @return array<int, MediaObjectFile>
     */
    public function findRemovedSince(string $bucketName, string $restorePoint, int $afterId, int $limit): array
    {
        return $this->findForBackup(...$this->removedSinceCondition($bucketName, $restorePoint), afterId: $afterId, limit: $limit);
    }

    public function countRemovedSince(string $bucketName, string $restorePoint): int
    {
        return $this->countWhere(...$this->removedSinceCondition($bucketName, $restorePoint));
    }

    /**
     * Every source bucket the backup bucket holds copies for — what the
     * restore screen offers to pick from.
     *
     * @return array<int, string>
     */
    public function bucketsWithBackups(): array
    {
        global $wpdb;

        return $wpdb->get_col(
            'SELECT DISTINCT bucket_name FROM ' . Tables::objectFiles() . "
             WHERE bucket_name <> '' AND (backed_up_at IS NOT NULL OR archived_at IS NOT NULL)
             ORDER BY bucket_name"
        );
    }

    /**
     * Every attachment with a current file in this bucket that the audit
     * should check — what "Audit all sites using this bucket" queues.
     *
     * @return array<int, array{blog_id: int, media_object_id: int, revision: int}>
     */
    public function findAuditTargetsInBucket(string $bucketName): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT o.blog_id, o.id AS media_object_id, o.current_revision AS revision FROM ' . Tables::objects() . ' o
             JOIN ' . Tables::objectFiles() . " f ON f.media_object_id = o.id AND f.revision = o.current_revision
             WHERE o.status IN ('offloaded', 'missing') AND f.status IN ('verified', 'missing') AND f.bucket_name = %s
             ORDER BY o.id",
            $bucketName
        ), ARRAY_A);

        return array_map(static fn (array $row) => [
            'blog_id' => (int) $row['blog_id'],
            'media_object_id' => (int) $row['media_object_id'],
            'revision' => (int) $row['revision'],
        ], $rows);
    }

    /**
     * Every live bucket this plugin has files in, for picking which one
     * to audit.
     *
     * @return array<int, string>
     */
    public function bucketsInUse(): array
    {
        global $wpdb;

        return $wpdb->get_col(
            'SELECT DISTINCT bucket_name FROM ' . Tables::objectFiles() . "
             WHERE bucket_name <> '' AND status IN ('verified', 'missing') ORDER BY bucket_name"
        );
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function addedSinceCondition(string $bucketName, string $restorePoint): array
    {
        return ["bucket_name = %s AND status IN ('verified', 'obsolete') AND created_at > %s", [$bucketName, $restorePoint]];
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function removedSinceCondition(string $bucketName, string $restorePoint): array
    {
        return [
            "bucket_name = %s AND status = 'deleted' AND archived_at IS NOT NULL AND created_at <= %s AND archived_at > %s",
            [$bucketName, $restorePoint, $restorePoint],
        ];
    }

    /**
     * The one query shape every backup/restore batch uses: a condition,
     * paged by id. The backup bucket itself is always excluded as a
     * source, so a misconfigured "back up into the live bucket" can
     * never copy a bucket into itself.
     *
     * @param array<int, string|int> $args
     * @return array<int, MediaObjectFile>
     */
    private function findForBackup(string $condition, array $args, string $backupBucket = '', int $afterId = 0, int $limit = 25): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::objectFiles() . " WHERE {$condition} AND bucket_name <> '' AND bucket_name <> %s AND id > %d ORDER BY id LIMIT %d",
            ...[...$args, $backupBucket, $afterId, $limit]
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * @param array<int, string|int> $args
     */
    private function countWhere(string $condition, array $args): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::objectFiles() . " WHERE {$condition}",
            ...$args
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function update(int $id, array $data, array $formats): void
    {
        $this->touchedUpdate(Tables::objectFiles(), $id, $data, $formats);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): MediaObjectFile
    {
        return new MediaObjectFile(
            id: (int) $row['id'],
            mediaObjectId: (int) $row['media_object_id'],
            revision: (int) $row['revision'],
            relativeLocalPath: (string) $row['relative_local_path'],
            objectKey: (string) $row['object_key'],
            bucketName: (string) $row['bucket_name'],
            deliveryDomain: $row['delivery_domain'] !== null ? (string) $row['delivery_domain'] : null,
            fileRole: (string) $row['file_role'],
            mimeType: (string) $row['mime_type'],
            expectedSize: $row['expected_size'] !== null ? (int) $row['expected_size'] : null,
            remoteSize: $row['remote_size'] !== null ? (int) $row['remote_size'] : null,
            etag: $row['etag'],
            checksum: $row['checksum'],
            status: (string) $row['status'],
            verifiedAt: $row['verified_at'],
            backedUpAt: $row['backed_up_at'] ?? null,
            archivedAt: $row['archived_at'] ?? null,
            createdAt: $row['created_at'] ?? null
        );
    }
}
