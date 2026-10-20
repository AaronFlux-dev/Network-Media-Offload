<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\AttachmentRelativePath;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind an `audit_attachment` job — checks one
 * offloaded attachment's main file against both local disk and the
 * bucket. This is the one place in the whole plugin that ever
 * re-verifies a file after its original push-time verification; every
 * other code path trusts the stored `verified` flag forever. See
 * plan/07-OPEN-QUESTIONS.md #47 for the four outcomes below and why
 * each is handled the way it is — only two of them produce a visible
 * finding, the other two are silent corrections.
 */
final class AttachmentAuditor
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    /**
     * @return bool true if the audit actually ran — whatever it found,
     *     including a real drift it corrected — false only if the
     *     bucket couldn't be reached at all, so nothing could be
     *     determined (Safety Rule 10: do nothing destructive when
     *     uncertain, let the job retry instead of guessing).
     */
    public function audit(int $blogId, int $attachmentId): bool
    {
        switch_to_blog($blogId);

        try {
            return $this->doAudit($blogId, $attachmentId);
        } finally {
            restore_current_blog();
        }
    }

    private function doAudit(int $blogId, int $attachmentId): bool
    {
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        // Status may have moved on since the job was created (a fresh
        // push, a concurrent audit run) — only ever act on what's still
        // actually offloaded right now, the same guard every other
        // per-attachment job in this plugin already uses.
        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            return true;
        }

        $relativeOriginal = AttachmentRelativePath::original($attachmentId);

        if ($relativeOriginal === null) {
            return true;
        }

        $fileRow = $this->objectFiles->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $relativeOriginal);

        if ($fileRow === null) {
            // Nothing tracked for the current revision's main file —
            // nothing this audit can compare against.
            return true;
        }

        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials()) {
            return false;
        }

        $localExists = AttachmentFiles::originalExists($attachmentId);

        try {
            $client = new SpacesClient(
                SpacesEndpoint::forRegion($networkSettings->region),
                $networkSettings->region,
                $networkSettings->accessKey,
                $networkSettings->secretKey,
                $fileRow->bucketName
            );
            $bucketExists = $client->head($fileRow->objectKey) !== null;
        } catch (\Throwable) {
            // Could not determine the bucket side at all — leave
            // everything exactly as it was and let the job retry
            // later, per Safety Rule 10.
            return false;
        }

        if ($localExists && $bucketExists) {
            if ($mediaObject->hasLocalCopy !== true) {
                $this->objects->updateHasLocalCopy($mediaObject->id, true);
            }

            return true;
        }

        if (! $localExists && $bucketExists) {
            // AttachmentUrlResolver already serves the bucket copy the
            // moment file_exists() is false — nothing is actually
            // broken here, only the stored flag may be stale.
            if ($mediaObject->hasLocalCopy !== false) {
                $this->objects->updateHasLocalCopy($mediaObject->id, false);
            }

            return true;
        }

        if ($localExists) {
            $this->resetForRepush($mediaObject->id, $mediaObject->currentRevision);

            return true;
        }

        // Neither side has it — an orphan this plugin cannot repair
        // from either direction. The current revision's file rows are
        // marked `missing` too (an existing per-file status, already
        // used for "uploaded but not found in the bucket afterward"),
        // not left at a now-false `verified` — there's genuinely
        // nothing left to verify, re-download, or delete for them.
        foreach ($this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision) as $file) {
            $this->objectFiles->markMissing($file->id);
        }

        $this->objects->markMissing($mediaObject->id);

        return true;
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

        foreach ($this->objectFiles->getVerifiedForRevision($mediaObjectId, $revision) as $file) {
            $this->objectFiles->markFailed($file->id);
        }
    }
}
