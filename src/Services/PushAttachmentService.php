<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\AttachmentRelativePath;
use NetworkMediaOffload\Support\LocalFileRemover;
use NetworkMediaOffload\Support\ObjectKeyGenerator;
use NetworkMediaOffload\Support\OffloadLocationMeta;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place push logic lives. The manual "Push to bucket" trigger
 * calls this directly; the AJAX batch loop and cron dispatcher Phase 3
 * adds will call this exact same method — no second copy of "how to
 * push a file," per plan/01-ARCHITECTURE-AND-DATA.md §2.
 */
final class PushAttachmentService
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly DeleteRemoteFilesService $deleteRemoteFiles = new DeleteRemoteFilesService()
    ) {
    }

    public function push(int $blogId, int $attachmentId): PushResult
    {
        switch_to_blog($blogId);

        try {
            return $this->doPush($blogId, $attachmentId);
        } finally {
            restore_current_blog();
        }
    }

    private function doPush(int $blogId, int $attachmentId): PushResult
    {
        $existing = $this->objects->findByAttachment($blogId, $attachmentId);

        // An offloaded attachment only pushes the local files that have no
        // verified row at its current revision yet: WordPress's kept
        // originals after an edit (#64), or files a cleanup kept because
        // they were never pushed (#60). Its verified files, and its status,
        // are left alone. See plan/07-OPEN-QUESTIONS.md #64.
        $topUp = $existing !== null && $existing->isOffloaded();
        $untracked = $topUp ? $this->untrackedFiles($existing, AttachmentFiles::localFiles($attachmentId)) : [];

        if ($topUp && $untracked === []) {
            return PushResult::alreadyOffloaded(
                __('This attachment has already been offloaded. Nothing to push.', 'network-media-offload')
            );
        }

        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get($blogId);

        // Deliberately NOT gated on $siteSettings->enabled here — found
        // live during Phase 5 hardening: that flag is "pause AUTOMATIC
        // offloading for this site" (plan/03-MULTISITE-AND-STORAGE.md
        // §3), and the site-settings screen's own copy promises it only
        // affects new uploads going forward. But this method is the one
        // shared push path for every trigger, manual included — a
        // check here silently blocked the manual "Push to bucket"
        // button, Bulk Actions, Retry, and "push existing media" too,
        // none of which that copy warns about. The automatic path is
        // already correctly gated where it belongs: NewAttachmentSubscriber
        // and AttachmentEditedSubscriber both check this flag *before*
        // ever creating a job, so a disabled site never auto-enqueues
        // in the first place — this check here was redundant for that
        // path and wrongly overreaching for every other one.
        if (! $networkSettings->hasCredentials()) {
            return PushResult::failure(
                __('DigitalOcean Spaces credentials have not been entered yet.', 'network-media-offload'),
                'not_configured'
            );
        }

        $bucketMode = $networkSettings->bucketMode;
        $bucketName = $bucketMode === 'dedicated' ? $siteSettings->dedicatedBucketName : $networkSettings->sharedBucketName;
        // Stored on each file row below, not just used here — Phase 5
        // hardening found that recomputing this from *current* settings
        // at URL-render time (as AttachmentUrlResolver used to) breaks
        // if bucket mode/name/domain change later: a file's stored
        // object_key never changes, but the bucket it actually lives
        // in shouldn't be re-guessed from whatever the settings say
        // today. Pinning both to what was true at push time is what
        // makes the "changing bucket mode doesn't move already-pushed
        // files" promise in the README actually hold once local files
        // are gone, not just true for files that still have a local
        // fallback to mask the wrong URL.
        $deliveryDomain = $bucketMode === 'dedicated' ? $siteSettings->dedicatedDeliveryDomain : $networkSettings->sharedDeliveryDomain;

        if ($bucketName === '') {
            return PushResult::failure(
                __('No bucket has been configured for this site yet.', 'network-media-offload'),
                'not_configured'
            );
        }

        // Before anything is recorded: a copy of the database never
        // pushes, and nothing here may turn that into a failure
        // (Safety Rule 13).
        $refusal = BucketOwnership::instance()->refusal($bucketName, false);

        if ($refusal !== null) {
            return PushResult::failure($refusal, PushResult::NOT_OWNER);
        }

        $files = $topUp ? $untracked : AttachmentFiles::forAttachment($attachmentId);

        if ($files === []) {
            return PushResult::failure(
                __('This attachment has no local file to push.', 'network-media-offload'),
                'no_local_file'
            );
        }

        $mediaObject = $this->objects->findOrCreate($blogId, $attachmentId);

        $client = SpacesClient::forBucket($networkSettings, $bucketName);

        // Stamped on every file object as x-amz-meta-* headers so the
        // bucket object is self-identifying without needing our own
        // tracking tables — see plan/07-OPEN-QUESTIONS.md #34. Only
        // applies to files pushed from here on; not backfilled onto
        // anything already uploaded (that would mean re-uploading every
        // historical file just to add metadata).
        $objectMetadata = [
            'attachment-id' => (string) $attachmentId,
            'blog-id' => (string) $blogId,
        ];

        $entries = [];

        foreach ($files as $file) {
            $objectKey = ObjectKeyGenerator::generate(
                $bucketMode,
                $blogId,
                $file['relativeLocalPath']
            );

            $row = $this->objectFiles->upsertPending(
                $mediaObject->id,
                $mediaObject->currentRevision,
                $file['relativeLocalPath'],
                $objectKey,
                $bucketName,
                $deliveryDomain,
                $file['fileRole'],
                $file['mimeType'],
                $file['size']
            );

            $entries[] = ['file' => $file, 'row' => $row];
        }

        foreach ($entries as $entry) {
            if ($entry['row']->isVerified()) {
                continue;
            }

            $result = $this->pushOneFile($client, $entry['row'], $entry['file'], $objectMetadata);

            if (! $result->success) {
                // An offloaded attachment keeps serving its verified
                // files; marking it failed would stop that.
                if (! $topUp) {
                    $this->objects->markFailed($mediaObject->id, $result->errorCode ?? 'push_failed', $result->message);
                }

                return $result;
            }
        }

        if ($topUp) {
            // Clears a "files were kept" note from a cleanup.
            $this->objects->markOffloaded($mediaObject->id, AttachmentFiles::originalExists($attachmentId));

            // These files are usually all that is left on disk (the main
            // file was removed earlier), so no cleanup keyed on the main
            // file would find them. With "remove after verified" they go
            // now, the same as after a first push; with backup on, the
            // backup sweep removes them once they are mirrored. Only
            // files matching their verified copy are deleted.
            // See plan/07-OPEN-QUESTIONS.md #65.
            if ($siteSettings->retentionPolicy === 'remove_after_verified' && ! $networkSettings->hasBackup()) {
                (new LocalCopyRemover($this->objects, $this->networkSettings, $this->objectFiles))->remove($blogId, $attachmentId);
            }

            return PushResult::success(sprintf(
                /* translators: %d: number of files pushed */
                __('Pushed and verified %d file(s) that were not in the bucket yet.', 'network-media-offload'),
                count($entries)
            ));
        }

        // Local files haven't been touched yet regardless of retention
        // policy — the removal below (if any) happens after this, so
        // right now they're definitely still there. See
        // plan/07-OPEN-QUESTIONS.md #36.
        $this->objects->markOffloaded($mediaObject->id, true);
        $this->recordOffloadLocationMeta($attachmentId, $entries);
        $this->cleanupSupersededRevisions($networkSettings, $mediaObject, array_map(
            static fn (array $entry) => $entry['row']->objectKey,
            $entries
        ));

        // With backup configured, the local copy stays until the backup
        // sweep has mirrored every file, so a new file is never in only
        // one place; the sweep then queues the removal. See
        // plan/12-STAGING-AND-DISASTER-RECOVERY.md A6.
        if ($siteSettings->retentionPolicy === 'remove_after_verified' && ! $networkSettings->hasBackup()) {
            $this->removeLocalFiles($mediaObject->id, $entries);
        }

        return PushResult::success(sprintf(
            /* translators: %d: number of files pushed */
            __('Pushed and verified %d file(s).', 'network-media-offload'),
            count($entries)
        ));
    }

    /**
     * @param array<string, string> $metadata
     */
    private function pushOneFile(SpacesClient $client, MediaObjectFile $row, array $file, array $metadata): PushResult
    {
        // A row with no etag yet has never been verified by this
        // plugin at this key before — but that doesn't only mean
        // "nothing here is ours." It's also exactly what a previous
        // attempt looks like if it uploaded successfully and then
        // crashed, timed out, or was killed before recording that
        // (Phase 5 hardening found this: retrying such a job used to
        // report a permanent "collision" against its own past upload,
        // violating Safety Rule 6 — retries must never corrupt state).
        // So an existing object at this key is only a genuine
        // collision (Safety Rules #4/#5) if its content doesn't match
        // what this push would have produced.
        if ($row->etag === null) {
            try {
                $existing = $client->head($row->objectKey);
            } catch (\Throwable) {
                // Pre-existing gap found live during Phase 5 hardening
                // (predates this collision-recovery branch): head()
                // can throw — a bad/revoked credential, a network
                // failure, anything — and an uncaught exception here
                // crashed the whole request instead of failing this
                // one push gracefully. Nothing was uploaded yet, so
                // there's nothing to undo.
                return PushResult::failure(
                    __('Could not check the bucket before uploading. Nothing was uploaded.', 'network-media-offload'),
                    'connection_failed'
                );
            }

            if ($existing !== null) {
                $localChecksum = hash_file('md5', $file['absoluteLocalPath']);

                if ($existing['size'] === $file['size'] && $existing['etag'] === $localChecksum) {
                    $this->objectFiles->markVerified($row->id, $existing['size'], $existing['etag'], $localChecksum);

                    return PushResult::success('');
                }

                $this->objectFiles->markFailed($row->id);

                return PushResult::failure(
                    __('Another file already exists at this location in the bucket. Nothing was overwritten.', 'network-media-offload'),
                    'collision'
                );
            }
        }

        $this->objectFiles->markUploading($row->id);

        try {
            $client->put($row->objectKey, $file['absoluteLocalPath'], $file['mimeType'], $metadata);
        } catch (\Throwable) {
            $this->objectFiles->markFailed($row->id);

            return PushResult::failure(
                __('The upload to the bucket failed.', 'network-media-offload'),
                'upload_failed'
            );
        }

        try {
            $head = $client->head($row->objectKey);
        } catch (\Throwable) {
            // Same pre-existing gap as above, applied to the
            // post-upload verification check: the file may well have
            // uploaded fine, but if we can't confirm that, Safety Rule
            // 10 says treat it as unverified, not as success.
            $this->objectFiles->markFailed($row->id);

            return PushResult::failure(
                __('The file was uploaded but could not be verified in the bucket afterward.', 'network-media-offload'),
                'verification_connection_failed'
            );
        }

        if ($head === null) {
            $this->objectFiles->markMissing($row->id);

            return PushResult::failure(
                __('The file was uploaded but could not be found in the bucket afterward.', 'network-media-offload'),
                'missing_after_upload'
            );
        }

        $localChecksum = hash_file('md5', $file['absoluteLocalPath']);

        if ($head['size'] !== $file['size'] || $localChecksum !== $head['etag']) {
            $this->objectFiles->markFailed($row->id);

            return PushResult::failure(
                __('The uploaded file did not match what is on this server.', 'network-media-offload'),
                'verification_failed'
            );
        }

        $this->objectFiles->markVerified($row->id, $head['size'], $head['etag'], $localChecksum);

        return PushResult::success('');
    }

    /**
     * Safety Rule 3, "replace before delete": once a new revision has
     * itself just been verified (the call site only reaches here after
     * markOffloaded()), any earlier revision's files are safe to clean
     * up — found missing during a real-world usage audit. Editing an
     * attachment (AttachmentEditedSubscriber bumps the revision) used
     * to leave every prior revision's files in the bucket forever, with
     * no cleanup path even if the attachment was later deleted outright
     * (DeleteAttachmentSubscriber only ever looked at the current
     * revision too). No-ops if there's nothing to clean up — most
     * pushes are still on revision 1's first attempt.
     *
     * @param array<int, string> $currentObjectKeys object keys just
     *     pushed for the current revision — WordPress's own "Edit
     *     Image" normally generates a new filename per edit, so an
     *     old revision's key is almost always different from the
     *     current one, but a site defining IMAGE_EDIT_OVERWRITE can
     *     keep the same filename across edits. Never delete a key
     *     that's also the current revision's own file, whatever the
     *     reason it matches.
     */
    /**
     * Local files with no verified row at the attachment's current
     * revision. A file whose path has a verified row is left out even if
     * its bytes differ: pushing it would collide with its own bucket copy.
     *
     * @param array<int, array{relativeLocalPath: string, absoluteLocalPath: string, fileRole: string, mimeType: string, size: int}> $files
     * @return array<int, array{relativeLocalPath: string, absoluteLocalPath: string, fileRole: string, mimeType: string, size: int}>
     */
    private function untrackedFiles(MediaObject $mediaObject, array $files): array
    {
        $verified = [];

        foreach ($this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision) as $row) {
            $verified[$row->relativeLocalPath] = true;
        }

        return array_values(array_filter($files, static fn (array $file): bool => ! isset($verified[$file['relativeLocalPath']])));
    }

    private function cleanupSupersededRevisions(NetworkSettings $networkSettings, MediaObject $mediaObject, array $currentObjectKeys): void
    {
        // Files WordPress still keeps for "Restore original image" move
        // into the current revision instead of leaving the bucket, so a
        // restore is served from the bucket without a new push
        // (plan/07-OPEN-QUESTIONS.md #64).
        $original = AttachmentRelativePath::original($mediaObject->attachmentId);
        $kept = array_flip(AttachmentRelativePath::backupSizeFiles(
            $mediaObject->attachmentId,
            $original !== null ? dirname($original) : ''
        ));

        $staleFiles = [];

        foreach ($this->objectFiles->getVerifiedForPreviousRevisions($mediaObject->id, $mediaObject->currentRevision) as $file) {
            if (in_array($file->objectKey, $currentObjectKeys, true)) {
                continue;
            }

            if (isset($kept[$file->relativeLocalPath])) {
                $this->objectFiles->moveToRevision($file->id, $mediaObject->currentRevision);
                $currentObjectKeys[] = $file->objectKey;
                continue;
            }

            $staleFiles[] = $file;
        }

        if ($staleFiles === []) {
            return;
        }

        // Same removal step attachment deletion uses — with a backup
        // bucket configured it only marks these `obsolete` for the next
        // backup sweep to archive and then delete.
        $failures = $this->deleteRemoteFiles->removeFromLiveBucket($networkSettings, $staleFiles);

        if ($failures > 0) {
            $this->objects->recordRemoteDeleteFailure($mediaObject->id, sprintf(
                /* translators: %d: number of superseded files that could not be removed from the bucket */
                __('%d file(s) from a previous version of this attachment could not be removed from the bucket.', 'network-media-offload'),
                $failures
            ));
        }
    }

    /**
     * Updates the durable WordPress-side marker (`OffloadLocationMeta`)
     * to point at this revision's original file — done every time a
     * push succeeds, so an edit that bumps the revision naturally
     * updates the marker to the new file before the old one is cleaned
     * up just below. Only the original file gets a marker; derivatives
     * aren't tracked here (see plan/07-OPEN-QUESTIONS.md #34).
     *
     * @param array<int, array{file: array, row: MediaObjectFile}> $entries
     */
    private function recordOffloadLocationMeta(int $attachmentId, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry['file']['fileRole'] !== 'original') {
                continue;
            }

            OffloadLocationMeta::set(
                $attachmentId,
                $entry['row']->bucketName,
                $entry['row']->objectKey,
                $entry['row']->deliveryDomain
            );

            return;
        }
    }

    /**
     * `LocalFileRemover` re-checks `file_exists()` after every delete
     * attempt — a failed delete (permissions, file locked, etc.) would
     * otherwise be silently invisible, quietly breaking the "remove
     * after verified" promise the site admin turned on, with no way
     * for anyone to ever notice (Phase 5 hardening's "local file
     * deletion failing after verification" failure path), per Safety
     * Rule 10. Offload status itself stays `offloaded` either way —
     * the bucket copy really is verified good; only local cleanup is
     * in question. `has_local_copy` is set from whether the *original*
     * specifically is still there afterward — a stray derivative that
     * failed to delete while the original succeeded doesn't count as
     * "local copy intact," matching what that label actually means to
     * an admin. See plan/07-OPEN-QUESTIONS.md #36.
     *
     * @param array<int, array{file: array, row: MediaObjectFile}> $entries
     */
    private function removeLocalFiles(int $mediaObjectId, array $entries): void
    {
        $failures = 0;
        $originalStillExists = false;

        foreach ($entries as $entry) {
            if (LocalFileRemover::remove($entry['file']['absoluteLocalPath'])) {
                continue;
            }

            $failures++;

            if ($entry['file']['fileRole'] === 'original') {
                $originalStillExists = true;
            }
        }

        $this->objects->updateHasLocalCopy($mediaObjectId, $originalStillExists);

        if ($failures > 0) {
            $this->objects->recordLocalDeleteFailure($mediaObjectId, sprintf(
                /* translators: %d: number of local files that could not be removed */
                __('%d local file(s) could not be removed after verification and are still on disk.', 'network-media-offload'),
                $failures
            ));
        }
    }
}
