<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectFile;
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
 * Wires WordPress's own `delete_attachment` action to
 * `delete_remote_on_attachment_delete` (off by default), per
 * plan/04-UPLOAD-AND-QUEUE-FLOW.md §6. WordPress's own deletion is
 * never blocked on the bucket call either way.
 */
final class DeleteAttachmentSubscriber
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    public function register(): void
    {
        add_action('delete_attachment', [$this, 'handle']);
    }

    public function handle(int $attachmentId): void
    {
        $blogId = get_current_blog_id();
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null) {
            return;
        }

        if ($this->networkSettings->get()->deleteRemoteOnAttachmentDelete) {
            $this->deleteRemoteFiles($mediaObject);
        }

        // Marked regardless of the setting — the WordPress attachment
        // is gone either way; this just means the rows still know
        // those bucket files exist and belong to something (off), or
        // that they've also just been removed (on, handled above).
        $this->objects->markDeletedLocally($mediaObject->id);
    }

    private function deleteRemoteFiles(MediaObject $mediaObject): void
    {
        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials()) {
            $this->objects->recordRemoteDeleteFailure(
                $mediaObject->id,
                __('Could not delete remote files: DigitalOcean Spaces credentials are not configured.', 'network-media-offload')
            );

            return;
        }

        // Every revision, not just the current one — an attachment
        // that was edited (and so moved to a later revision) before
        // being deleted still has its earlier revisions' files
        // sitting in the bucket, and there's no "new" revision left
        // to wait for once the whole attachment is gone. Grouped by
        // each file's own stored bucket_name (pinned at push time),
        // not recomputed from current settings, since an old revision
        // may have been pushed to a bucket that's since changed.
        $files = $this->objectFiles->getAllVerifiedForObject($mediaObject->id);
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
            $this->objects->recordRemoteDeleteFailure(
                $mediaObject->id,
                sprintf(
                    /* translators: %d: number of files that failed to delete */
                    __('%d file(s) could not be deleted from the bucket.', 'network-media-offload'),
                    $failures
                )
            );
        }
    }
}
