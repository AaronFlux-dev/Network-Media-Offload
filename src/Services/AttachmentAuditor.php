<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\GroupFilesByBucket;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind an `audit_attachment` job — checks
 * every current file of one offloaded (or previously missing) attachment
 * against the bucket by size-independent content (ETag), and against
 * local disk. This is the one place in the whole plugin that ever
 * re-verifies a file after its original push-time verification; every
 * other code path trusts the stored `verified` flag.
 *
 * A file gone from the live bucket is copied back from the backup when
 * one is configured and holds it, or else uploaded again from this
 * server's copy, file by file; only with neither is it missing. A
 * different file at the key is never overwritten here. See
 * plan/07-OPEN-QUESTIONS.md #47 and
 * plan/12-STAGING-AND-DISASTER-RECOVERY.md A1–A3.
 */
final class AttachmentAuditor
{
    public const FILE_OK = 'ok';
    public const FILE_RECOVERED = 'recovered';
    public const FILE_DIFFERENT = 'different';
    public const FILE_LOST = 'lost';

    public const OUTCOME_OK = 'ok';
    public const OUTCOME_DIFFERENT = 'different';
    public const OUTCOME_LOST = 'lost';

    // `missing` reasons. Only `not_found` (the original itself is gone
    // everywhere) offers removing the attachment: with only some sizes
    // lost, the rest is still served from the bucket.
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_SIZES_LOST = 'sizes_lost';
    public const REASON_DIFFERENT_FILE = 'different_file';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly BackupFileCopier $copier = new BackupFileCopier()
    ) {
    }

    /**
     * @return bool true if the audit actually ran — whatever it found,
     *     including a real drift it corrected — false if a bucket couldn't
     *     be reached, so nothing could be determined (Safety Rule 10: do
     *     nothing destructive when uncertain, let the job retry instead of
     *     guessing).
     */
    public function audit(int $blogId, int $attachmentId): bool
    {
        return $this->inBlog($blogId, fn () => $this->doAudit($blogId, $attachmentId, false));
    }

    /**
     * The admin's confirmed **Restore from backup** for an attachment the
     * audit found with a different file at one of its keys: replaces
     * those files with the backup copy, then audits again.
     */
    public function restoreFromBackup(int $blogId, int $attachmentId): bool
    {
        return $this->inBlog($blogId, fn () => $this->doAudit($blogId, $attachmentId, true));
    }

    /**
     * How one attachment ends up, from what was found for each of its
     * files. A different file anywhere wins, since only an admin may
     * decide to overwrite it. Every file the backup or this server could
     * supply is already back by now, so anything else is lost.
     *
     * @param array<int, string> $fileResults FILE_* values
     */
    public static function outcome(array $fileResults): string
    {
        if (in_array(self::FILE_DIFFERENT, $fileResults, true)) {
            return self::OUTCOME_DIFFERENT;
        }

        return in_array(self::FILE_LOST, $fileResults, true) ? self::OUTCOME_LOST : self::OUTCOME_OK;
    }

    /**
     * Why a lost attachment is missing: the original itself, or only
     * some of its sizes (which "Regenerate missing derivatives" rebuilds
     * once the original is on this server).
     *
     * @param array<int, MediaObjectFile> $files
     * @param array<int, string> $results FILE_* per file id
     */
    public static function lostReason(array $files, array $results): string
    {
        foreach ($files as $file) {
            if ($file->fileRole === 'original' && ($results[$file->id] ?? self::FILE_OK) === self::FILE_LOST) {
                return self::REASON_NOT_FOUND;
            }
        }

        return self::REASON_SIZES_LOST;
    }

    /**
     * @param \Closure(): bool $work
     */
    private function inBlog(int $blogId, \Closure $work): bool
    {
        switch_to_blog($blogId);

        try {
            return $work();
        } finally {
            restore_current_blog();
        }
    }

    private function doAudit(int $blogId, int $attachmentId, bool $overwriteDifferent): bool
    {
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        // Status may have moved on since the job was created (a fresh
        // push, a concurrent audit run) — only ever act on what's still
        // offloaded, or was marked missing by an earlier audit.
        if ($mediaObject === null || ! in_array($mediaObject->status, ['offloaded', 'missing'], true)) {
            return true;
        }

        $files = $this->objectFiles->getTrackedForRevision($mediaObject->id, $mediaObject->currentRevision);

        if ($files === []) {
            // Nothing tracked for the current revision — nothing this
            // audit can compare against.
            return true;
        }

        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials()) {
            return false;
        }

        // Overwriting a different file needs the current owner: on a
        // database older than the bucket, that file may be one live
        // uploaded since (Safety Rule 13). The screen's notice says why.
        if ($overwriteDifferent) {
            foreach (GroupFilesByBucket::group($files) as $bucketName => $filesInBucket) {
                if ($bucketName !== '' && BucketOwnership::instance()->isBlocked($bucketName, true)) {
                    return false;
                }
            }
        }

        $results = $this->checkFiles($networkSettings, $mediaObject, $files, $overwriteDifferent);

        if ($results === null) {
            return false;
        }

        $this->apply($mediaObject, $files, $results);

        return true;
    }

    /**
     * @param array<int, MediaObjectFile> $files
     * @return array<int, string>|null FILE_* per file id, or null if a
     *     bucket couldn't be read
     */
    private function checkFiles(NetworkSettings $networkSettings, MediaObject $mediaObject, array $files, bool $overwriteDifferent): ?array
    {
        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $results = [];

        foreach (GroupFilesByBucket::group($files) as $bucketName => $filesInBucket) {
            try {
                $client = SpacesClient::forBucket($networkSettings, $bucketName);

                // A HEAD 404 can't tell a missing file from a missing
                // bucket; without this, a misnamed or deleted bucket would
                // read as every file gone (Safety Rule 12).
                if ($bucketName === '' || ! $client->bucketExists()) {
                    return null;
                }

                foreach ($filesInBucket as $file) {
                    $live = $client->head($file->objectKey);

                    if ($live !== null && BackupFileCopier::copyMatches($live['etag'], $file)) {
                        $results[$file->id] = self::FILE_OK;

                        continue;
                    }

                    $recovery = $live === null || $overwriteDifferent
                        ? $this->copier->recover($networkSettings, $file, $overwriteDifferent)
                        : BackupFileCopier::RECOVER_OCCUPIED;

                    if ($recovery === BackupFileCopier::RECOVER_ERROR) {
                        return null;
                    }

                    $localPath = $basedir . $file->relativeLocalPath;

                    $results[$file->id] = match (true) {
                        $recovery === BackupFileCopier::RECOVER_DONE => self::FILE_RECOVERED,
                        $live !== null => self::FILE_DIFFERENT,
                        file_exists($localPath) => $this->uploadFromServer($client, $mediaObject, $file, $localPath),
                        default => self::FILE_LOST,
                    };
                }
            } catch (\Throwable) {
                // Could not determine the bucket side — leave everything
                // exactly as it was and let the job retry, per Safety
                // Rule 10.
                return null;
            }
        }

        return $results;
    }

    /**
     * A file gone from the bucket (with no backup copy) but still on this
     * server goes back to its own, empty key, and is verified the same way
     * a push is. Just this file: the rest of the attachment stays served
     * from the bucket meanwhile. If this server's copy has changed since,
     * the row is updated to describe what is now in the bucket, and the
     * next backup copies it. Throws if the upload can't be confirmed, so
     * the audit is retried.
     */
    private function uploadFromServer(SpacesClient $client, MediaObject $mediaObject, MediaObjectFile $file, string $localPath): string
    {
        $client->put($file->objectKey, $localPath, $file->mimeType, [
            'attachment-id' => (string) $mediaObject->attachmentId,
            'blog-id' => (string) $mediaObject->blogId,
        ]);

        $uploaded = $client->head($file->objectKey);
        $checksum = (string) hash_file('md5', $localPath);

        if ($uploaded === null || $uploaded['etag'] !== $checksum || $uploaded['size'] !== (int) filesize($localPath)) {
            throw new \RuntimeException('The re-uploaded file could not be verified.');
        }

        $checksum === $file->etag
            ? $this->objectFiles->markFound($file->id, $file->backedUpAt !== null)
            : $this->objectFiles->markVerified($file->id, $uploaded['size'], $uploaded['etag'], $checksum);

        return self::FILE_RECOVERED;
    }

    /**
     * @param array<int, MediaObjectFile> $files
     * @param array<int, string> $results
     */
    private function apply(MediaObject $mediaObject, array $files, array $results): void
    {
        $originalOnDisk = AttachmentFiles::originalExists($mediaObject->attachmentId);
        $outcome = self::outcome(array_values($results));

        if ($outcome === self::OUTCOME_OK) {
            foreach ($files as $file) {
                if ($file->status !== 'verified') {
                    $this->objectFiles->markFound($file->id, $file->backedUpAt !== null);
                }
            }

            if ($mediaObject->status !== 'offloaded') {
                $this->objects->markOffloaded($mediaObject->id, $originalOnDisk);
            } elseif ($mediaObject->hasLocalCopy !== $originalOnDisk) {
                $this->objects->updateHasLocalCopy($mediaObject->id, $originalOnDisk);
            }

            return;
        }

        $lost = 0;
        $different = 0;

        // Only the affected files leave `verified`: every other file of a
        // `missing` attachment is still served from the bucket. A
        // different file is not served either, since it isn't this one.
        foreach ($files as $file) {
            $result = $results[$file->id] ?? self::FILE_OK;

            if ($result === self::FILE_LOST || $result === self::FILE_DIFFERENT) {
                $result === self::FILE_LOST ? $lost++ : $different++;
                $this->objectFiles->markMissing($file->id);
            }
        }

        if ($outcome === self::OUTCOME_DIFFERENT) {
            $this->objects->markMissing($mediaObject->id, self::REASON_DIFFERENT_FILE, sprintf(
                /* translators: %d: number of files */
                __('%d file(s) in the bucket have been replaced by a different file. Nothing was overwritten.', 'network-media-offload'),
                $different
            ));

            return;
        }

        if (self::lostReason($files, $results) === self::REASON_SIZES_LOST) {
            $this->objects->markMissing($mediaObject->id, self::REASON_SIZES_LOST, sprintf(
                /* translators: %d: number of files */
                __('%d image size(s) are not on this server, in the bucket, or in the backup. Everything else is still served. "Pull media back to server" and then "Regenerate missing derivatives" rebuild them from the original.', 'network-media-offload'),
                $lost
            ));

            return;
        }

        $this->objects->markMissing($mediaObject->id, self::REASON_NOT_FOUND, sprintf(
            /* translators: %d: number of files */
            __('%d file(s), including the original, are not on this server, in the bucket, or in the backup.', 'network-media-offload'),
            $lost
        ));
    }
}
