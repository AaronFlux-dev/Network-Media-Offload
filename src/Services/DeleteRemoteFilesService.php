<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Support\GroupFilesByBucket;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind a `delete_remote_files` job — pulled
 * out of what was `DeleteAttachmentSubscriber`'s own synchronous bucket
 * call so `JobDispatcher` can run it the same way it runs
 * `LocalCopyRemover::remove()` for a `remove_local_copy` job: through
 * the real queue, with the same attempt-limited retry every other job
 * type already has, instead of a network call made directly inside the
 * `delete_attachment` hook. See plan/07-OPEN-QUESTIONS.md #46.
 */
final class DeleteRemoteFilesService
{
    /**
     * @param (\Closure(NetworkSettings, string): SpacesClient)|null $clientFactory
     *     only passed by unit tests; defaults to `SpacesClient::forBucket()`
     */
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly ?\Closure $clientFactory = null
    ) {
    }

    /**
     * Every revision's verified files, not just the current one — same
     * reasoning as `PushAttachmentService::cleanupSupersededRevisions()`:
     * an attachment deleted after being edited still has earlier
     * revisions' files sitting in the bucket, and there's no "new"
     * revision left to wait for once the whole attachment is gone.
     * Grouped by each file's own stored `bucket_name`, not recomputed
     * from current settings, since an old revision may have been
     * pushed to a bucket that's since changed.
     *
     * @return bool true if every verified file was removed or handed to
     *     the backup sweep (or there was nothing left to remove) — false
     *     if any file failed to
     *     delete, or credentials aren't configured to even try.
     */
    public function delete(int $mediaObjectId): bool
    {
        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials()) {
            $this->objects->recordRemoteDeleteFailure(
                $mediaObjectId,
                __('Could not delete remote files: DigitalOcean Spaces credentials are not configured.', 'network-media-offload')
            );

            return false;
        }

        $files = $this->objectFiles->getAllVerifiedForObject($mediaObjectId);

        if ($files === []) {
            // Also reached by a retry whose earlier attempt already
            // deleted everything but failed to record success — clear
            // any stale failure note rather than leave a fully-resolved
            // row looking like it still needs attention. See
            // plan/07-OPEN-QUESTIONS.md #51.
            $this->objects->clearRemoteDeleteFailure($mediaObjectId);

            return true;
        }

        $failures = $this->removeFromLiveBucket($networkSettings, $files);

        if ($failures > 0) {
            $this->objects->recordRemoteDeleteFailure($mediaObjectId, sprintf(
                /* translators: %d: number of files that failed to delete */
                __('%d file(s) could not be deleted from the bucket.', 'network-media-offload'),
                $failures
            ));

            return false;
        }

        $this->objects->clearRemoteDeleteFailure($mediaObjectId);

        return true;
    }

    /**
     * The one place a verified file leaves the live bucket — shared by
     * attachment deletion (above) and `PushAttachmentService`'s cleanup
     * of a superseded revision. With a backup bucket configured, nothing
     * is deleted here at all: each file is only marked `obsolete`, and
     * the next backup sweep archives it and then deletes it, so no file
     * ever leaves the live bucket without a backup copy (Safety Rule 3).
     * With backup off, files are deleted immediately, as before Phase 7.
     * See plan/07-OPEN-QUESTIONS.md #53.
     *
     * @param array<int, MediaObjectFile> $files
     * @return int how many files could not be removed
     */
    public function removeFromLiveBucket(NetworkSettings $networkSettings, array $files): int
    {
        if ($networkSettings->hasBackup()) {
            foreach ($files as $file) {
                $this->objectFiles->markObsolete($file->id);
            }

            return 0;
        }

        $failures = 0;

        foreach (GroupFilesByBucket::group($files) as $bucketName => $filesInBucket) {
            if ($bucketName === '') {
                $failures += count($filesInBucket);

                continue;
            }

            $client = ($this->clientFactory ?? SpacesClient::forBucket(...))($networkSettings, $bucketName);
            $bucketFound = null;

            foreach ($filesInBucket as $file) {
                // Another verified row at the same key means the object
                // is now that attachment's file (a later push of the same
                // file adopts it). Its ETag matches this row too, so the
                // check below can't tell them apart: retire this row and
                // leave the object alone, as BackupFileCopier::archive()
                // does. See plan/07-OPEN-QUESTIONS.md #56 (M1).
                if ($this->objectFiles->hasOtherLiveRowForKey($bucketName, $file->objectKey, $file->id)) {
                    $this->objectFiles->markDeleted($file->id);

                    continue;
                }

                try {
                    // Only this row's own file is deleted (Safety Rule
                    // 12). Gone already, or replaced by a different file
                    // (another row sharing the key, or something this
                    // database doesn't know about): either way there is
                    // nothing of this row's left to remove. A 404 only
                    // counts as gone once the bucket itself is confirmed.
                    $existing = $client->head($file->objectKey);

                    if ($existing === null && ! ($bucketFound ??= $client->bucketExists())) {
                        $failures++;

                        continue;
                    }

                    if ($existing !== null && BackupFileCopier::copyMatches($existing['etag'], $file)) {
                        $client->delete($file->objectKey);
                    }

                    $this->objectFiles->markDeleted($file->id);
                } catch (\Throwable) {
                    $failures++;
                }
            }
        }

        return $failures;
    }
}
