<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFile;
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
     * @return bool false if a file that should have gone failed to
     *     delete; true otherwise, including when files were kept because
     *     they have no matching verified bucket copy (noted on the
     *     record, since retrying can't change that).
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

        $verified = [];

        foreach ($this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision) as $row) {
            $verified[$row->relativeLocalPath] = $row;
        }

        $failures = 0;
        $kept = 0;
        $originalStillExists = false;

        // Every local file the attachment references, including WordPress's
        // kept originals when the edited main file is already gone (#64).
        // Safe because of the check below.
        foreach (AttachmentFiles::localFiles($attachmentId) as $file) {
            // Only a file whose bytes are verified in the bucket may go.
            // The metadata can list files that were never pushed (an edit
            // that was never recorded, #58) or whose bytes changed under a
            // verified path (a reused file name, #57); deleting those lost
            // their only copy (plan/07-OPEN-QUESTIONS.md #60).
            if (! self::matchesVerifiedCopy($file, $verified[$file['relativeLocalPath']] ?? null)) {
                $kept++;

                if ($file['fileRole'] === 'original') {
                    $originalStillExists = true;
                }

                continue;
            }

            if (LocalFileRemover::remove($file['absoluteLocalPath'])) {
                continue;
            }

            $failures++;

            if ($file['fileRole'] === 'original') {
                $originalStillExists = true;
            }
        }

        $this->objects->updateHasLocalCopy($mediaObject->id, $originalStillExists);

        if ($kept > 0) {
            // Retrying can't change this, so the job still succeeds; the
            // note tells an admin to push the attachment again.
            $this->objects->recordLocalDeleteFailure($mediaObject->id, sprintf(
                /* translators: %d: number of local files kept */
                __('%d local file(s) were kept because they have no matching verified copy in the bucket. Push this attachment again, then free its disk space.', 'network-media-offload'),
                $kept
            ));
        }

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

    /**
     * Whether a local file is exactly the copy verified in the bucket:
     * the current revision has a verified row for its path, and the file
     * on disk matches that row's size and MD5. A row without a checksum
     * never counts.
     *
     * @param array{relativeLocalPath: string, absoluteLocalPath: string, size: int} $file
     */
    public static function matchesVerifiedCopy(array $file, ?MediaObjectFile $row): bool
    {
        if ($row === null || ! $row->isVerified() || $row->checksum === null || $row->checksum === '') {
            return false;
        }

        if ($row->expectedSize !== null && $row->expectedSize !== $file['size']) {
            return false;
        }

        $md5 = @md5_file($file['absoluteLocalPath']);

        return is_string($md5) && hash_equals($row->checksum, $md5);
    }
}
