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
 * one is configured and holds it; only then does a local copy decide
 * (re-push), and only with neither is it missing. A different file at
 * the key is never overwritten here. See plan/07-OPEN-QUESTIONS.md #47
 * and plan/12-STAGING-AND-DISASTER-RECOVERY.md A1–A3.
 */
final class AttachmentAuditor
{
    public const FILE_OK = 'ok';
    public const FILE_RECOVERED = 'recovered';
    public const FILE_DIFFERENT = 'different';
    public const FILE_LOCAL_ONLY = 'local_only';
    public const FILE_LOST = 'lost';

    public const OUTCOME_OK = 'ok';
    public const OUTCOME_REPUSH = 'repush';
    public const OUTCOME_DIFFERENT = 'different';
    public const OUTCOME_LOST = 'lost';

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
     * files. A different file anywhere wins: re-pushing would overwrite
     * it, so nothing may run until an admin decides. Otherwise a missing
     * file with the original still on disk is re-pushed (the push rebuilds
     * the whole set from disk); with no original, it's lost.
     *
     * @param array<int, string> $fileResults FILE_* values
     */
    public static function outcome(array $fileResults, bool $originalOnDisk): string
    {
        if (in_array(self::FILE_DIFFERENT, $fileResults, true)) {
            return self::OUTCOME_DIFFERENT;
        }

        $incomplete = in_array(self::FILE_LOST, $fileResults, true) || in_array(self::FILE_LOCAL_ONLY, $fileResults, true);

        if (! $incomplete) {
            return self::OUTCOME_OK;
        }

        return $originalOnDisk ? self::OUTCOME_REPUSH : self::OUTCOME_LOST;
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

        $results = $this->checkFiles($networkSettings, $files, $overwriteDifferent);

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
    private function checkFiles(NetworkSettings $networkSettings, array $files, bool $overwriteDifferent): ?array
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

                    $results[$file->id] = match (true) {
                        $recovery === BackupFileCopier::RECOVER_DONE => self::FILE_RECOVERED,
                        $live !== null => self::FILE_DIFFERENT,
                        file_exists($basedir . $file->relativeLocalPath) => self::FILE_LOCAL_ONLY,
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
     * @param array<int, MediaObjectFile> $files
     * @param array<int, string> $results
     */
    private function apply(MediaObject $mediaObject, array $files, array $results): void
    {
        $originalOnDisk = AttachmentFiles::originalExists($mediaObject->attachmentId);
        $outcome = self::outcome(array_values($results), $originalOnDisk);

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

        if ($outcome === self::OUTCOME_REPUSH) {
            $this->resetForRepush($mediaObject->id, $mediaObject->currentRevision);

            return;
        }

        $lost = 0;
        $different = 0;

        foreach ($files as $file) {
            $result = $results[$file->id] ?? self::FILE_OK;

            if ($result === self::FILE_LOST || $result === self::FILE_LOCAL_ONLY) {
                $lost++;
                $this->objectFiles->markMissing($file->id);
            } elseif ($result === self::FILE_DIFFERENT) {
                $different++;
            }
        }

        if ($outcome === self::OUTCOME_DIFFERENT) {
            $this->objects->markMissing($mediaObject->id, 'different_file', sprintf(
                /* translators: %d: number of files */
                __('%d file(s) in the bucket have been replaced by a different file. Nothing was overwritten.', 'network-media-offload'),
                $different
            ));

            return;
        }

        $this->objects->markMissing($mediaObject->id, 'not_found', sprintf(
            /* translators: %d: number of files */
            __('%d file(s) are not on this server, in the bucket, or in the backup.', 'network-media-offload'),
            $lost
        ));
    }

    /**
     * Reverting the object to `local_only` alone isn't enough to make
     * the next push actually re-upload anything:
     * `MediaObjectFileRepository::upsertPending()` returns an existing
     * row as-is when one already exists for the same
     * `(media_object_id, revision, relative_local_path)`, and
     * `PushAttachmentService::push()` skips any row that's already
     * `verified` — so without this, clicking "Push to bucket" again
     * would silently do nothing and still report success. Resetting
     * every one of this revision's file rows, not just the main file's
     * own row, because the push loop re-pushes the whole current file
     * set together. See plan/07-OPEN-QUESTIONS.md #47.
     */
    private function resetForRepush(int $mediaObjectId, int $revision): void
    {
        $this->objects->markLocalOnly($mediaObjectId);

        foreach ($this->objectFiles->getTrackedForRevision($mediaObjectId, $revision) as $file) {
            $this->objectFiles->markFailed($file->id);
        }
    }
}
