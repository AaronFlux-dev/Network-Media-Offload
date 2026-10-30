<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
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
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    /**
     * The one rule every local-removal path shares: with no backup
     * configured, a verified bucket copy is enough; with one, the file
     * must also be mirrored into the backup first.
     */
    public static function isBackedUpEnoughToRemove(NetworkSettings $networkSettings, MediaObjectFileRepository $objectFiles, int $mediaObjectId, int $revision): bool
    {
        return ! $networkSettings->hasBackup() || $objectFiles->allBackedUp($mediaObjectId, $revision);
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

        // Not yet in the backup: the local copy is the second copy, so it
        // stays. The backup sweep queues this removal again once every
        // file is mirrored. See plan/12-STAGING-AND-DISASTER-RECOVERY.md A6.
        if (! self::isBackedUpEnoughToRemove($this->networkSettings->get(), $this->objectFiles, $mediaObject->id, $mediaObject->currentRevision)) {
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
