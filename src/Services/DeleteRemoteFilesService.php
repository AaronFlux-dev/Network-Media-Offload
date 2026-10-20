<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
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
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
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
     * @return bool true if every verified file was removed (or there
     *     was nothing left to remove) — false if any file failed to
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

        $failures = 0;

        foreach (GroupFilesByBucket::group($files) as $bucketName => $filesInBucket) {
            if ($bucketName === '') {
                $failures += count($filesInBucket);

                continue;
            }

            $client = new SpacesClient(
                SpacesEndpoint::forRegion($networkSettings->region),
                $networkSettings->region,
                $networkSettings->accessKey,
                $networkSettings->secretKey,
                $bucketName
            );

            foreach ($filesInBucket as $file) {
                try {
                    $client->delete($file->objectKey);
                    $this->objectFiles->markDeleted($file->id);
                } catch (\Throwable) {
                    $failures++;
                }
            }
        }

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
}
