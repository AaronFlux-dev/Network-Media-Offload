<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place `has_local_copy` gets a real, live `file_exists()`
 * check instead of trusting the stored value — deliberately only
 * called when an admin is viewing one specific attachment (the single
 * edit screen or the Grid view popup, both through
 * `AttachmentStatusController::addStatusField()`), never for list-view
 * rendering or the status filter, which stay on the cheap stored
 * value by design. See plan/07-OPEN-QUESTIONS.md #36.
 */
final class LocalCopyReconciler
{
    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository()
    ) {
    }

    /**
     * Returns the same object, corrected in place if it was wrong —
     * callers should use the return value, not the one they passed in.
     */
    public function reconcile(MediaObject $mediaObject): MediaObject
    {
        if (! $mediaObject->isOffloaded()) {
            return $mediaObject;
        }

        $actual = AttachmentFiles::originalExists($mediaObject->attachmentId);

        if ($actual === $mediaObject->hasLocalCopy) {
            return $mediaObject;
        }

        $this->objects->updateHasLocalCopy($mediaObject->id, $actual);

        return $this->objects->findById($mediaObject->id) ?? $mediaObject;
    }
}
