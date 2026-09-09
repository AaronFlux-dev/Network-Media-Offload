<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\LocalFileRemover;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind a `remove_local_copy` job — pulled
 * out of what was `LocalCleanupService`'s own bespoke loop so
 * `JobDispatcher` can run it the same way it runs
 * `PushAttachmentService::push()` for a `push_attachment` job, through
 * the real queue instead of a separate mechanism. See
 * plan/07-OPEN-QUESTIONS.md #36.
 */
final class LocalCopyRemover
{
    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository()
    ) {
    }

    /**
     * @return bool true if this attachment ended with no local copy
     *     left (or there was nothing to do) — false if any file failed
     *     to delete.
     */
    public function remove(int $blogId, int $attachmentId): bool
    {
        switch_to_blog($blogId);

        try {
            return $this->doRemove($blogId, $attachmentId);
        } finally {
            restore_current_blog();
        }
    }

    private function doRemove(int $blogId, int $attachmentId): bool
    {
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        // Status may have moved on since the job was created (a fresh
        // edit re-queued it, a concurrent cleanup already handled it)
        // — only ever act on what's still actually offloaded right now.
        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            return true;
        }

        $failures = 0;
        $originalStillExists = false;

        foreach (AttachmentFiles::forAttachment($attachmentId) as $file) {
            if (LocalFileRemover::remove($file['absoluteLocalPath'])) {
                continue;
            }

            $failures++;

            if ($file['fileRole'] === 'original') {
                $originalStillExists = true;
            }
        }

        $this->objects->updateHasLocalCopy($mediaObject->id, $originalStillExists);

        if ($failures === 0) {
            return true;
        }

        $this->objects->recordLocalDeleteFailure($mediaObject->id, sprintf(
            /* translators: %d: number of local files that could not be removed */
            __('%d local file(s) could not be removed.', 'network-media-offload'),
            $failures
        ));

        return false;
    }
}
