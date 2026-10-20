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

    public function markVerified(int $id, int $remoteSize, string $etag, string $checksum): void
    {
        $this->update($id, [
            'status' => 'verified',
            'remote_size' => $remoteSize,
            'etag' => $etag,
            'checksum' => $checksum,
            'verified_at' => current_time('mysql'),
        ], ['%s', '%d', '%s', '%s', '%s']);
    }

    public function markFailed(int $id): void
    {
        $this->update($id, ['status' => 'failed'], ['%s']);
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
            verifiedAt: $row['verified_at']
        );
    }
}
