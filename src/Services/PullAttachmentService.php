<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\BucketFileDownloader;
use NetworkMediaOffload\Support\GroupFilesByBucket;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind a `pull_attachment` job — the reverse
 * of `PushAttachmentService`: downloads any file verified in the
 * bucket but missing from local disk, back to its original relative
 * path. The bucket copy is never touched, matching "Free local disk
 * space"'s own promise in reverse. A pulled file's bytes are identical
 * to what its existing, still-verified `network_media_object_files`
 * row already describes, so unlike a push, nothing about that row
 * needs to change. See plan/07-OPEN-QUESTIONS.md #47.
 */
final class PullAttachmentService
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    public function pull(int $blogId, int $attachmentId): bool
    {
        switch_to_blog($blogId);

        try {
            return $this->doPull($blogId, $attachmentId);
        } finally {
            restore_current_blog();
        }
    }

    private function doPull(int $blogId, int $attachmentId): bool
    {
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            return true;
        }

        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials()) {
            return false;
        }

        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $missing = array_filter(
            $this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision),
            static fn ($file) => ! file_exists($basedir . $file->relativeLocalPath)
        );

        if ($missing === []) {
            return true;
        }

        $failures = 0;

        foreach (GroupFilesByBucket::group($missing) as $bucketName => $filesInBucket) {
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
                if (! BucketFileDownloader::download($client, $file, $basedir)) {
                    $failures++;
                }
            }
        }

        // Re-checked directly rather than assumed from which files were
        // in $missing — the main file might not have needed pulling at
        // all (it was never missing), in which case has_local_copy was
        // already correct and this is a no-op write.
        $this->objects->updateHasLocalCopy($mediaObject->id, AttachmentFiles::originalExists($attachmentId));

        return $failures === 0;
    }
}
