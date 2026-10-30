<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Queue;

use NetworkMediaOffload\Persistence\MediaJob;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\AttachmentAuditor;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\DeleteRemoteFilesService;
use NetworkMediaOffload\Services\LocalCopyRemover;
use NetworkMediaOffload\Services\PullAttachmentService;
use NetworkMediaOffload\Services\PushAttachmentService;
use NetworkMediaOffload\Services\PushResult;
use NetworkMediaOffload\Services\RegenerateDerivativesService;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Claims and runs queued jobs — the network-wide cron dispatcher from
 * plan/04-UPLOAD-AND-QUEUE-FLOW.md §1. Delegates the actual per-item
 * work by `$job->jobType`: a `push_attachment` job calls
 * `PushAttachmentService::push()`, the exact same method the manual
 * row action and Bulk Actions entry already call (no second copy of
 * "how to push a file," per plan/01-ARCHITECTURE-AND-DATA.md §2); a
 * `remove_local_copy` job calls `LocalCopyRemover::remove()` the same
 * way — see plan/07-OPEN-QUESTIONS.md #36; a `delete_remote_files` job
 * calls `DeleteRemoteFilesService::delete()` — see
 * plan/07-OPEN-QUESTIONS.md #46.
 */
final class JobDispatcher
{
    /**
     * Job types that never write to a bucket: the only ones a copy of the
     * database runs (plan/12-STAGING-AND-DISASTER-RECOVERY.md B5).
     * Regenerating only queues a push of its own.
     */
    public const LOCAL_JOB_TYPES = ['remove_local_copy', 'pull_attachment', 'regenerate_derivatives'];

    // A job this install may not run right now waits for the next cron
    // visit instead of being claimed again at once.
    private const OWNER_WAIT_SECONDS = 5 * 60;

    public function __construct(
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly PushAttachmentService $pushAttachmentService = new PushAttachmentService(),
        private readonly LocalCopyRemover $localCopyRemover = new LocalCopyRemover(),
        private readonly DeleteRemoteFilesService $deleteRemoteFilesService = new DeleteRemoteFilesService(),
        private readonly AttachmentAuditor $attachmentAuditor = new AttachmentAuditor(),
        private readonly PullAttachmentService $pullAttachmentService = new PullAttachmentService(),
        private readonly RegenerateDerivativesService $regenerateDerivativesService = new RegenerateDerivativesService(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly ?BucketOwnership $ownership = null
    ) {
    }

    /**
     * @return int how many jobs were claimed and processed this call —
     *     used by the network settings screen's "Process queue now"
     *     button to report something meaningful back to the admin who
     *     clicked it, per plan/07-OPEN-QUESTIONS.md #30.
     */
    public function dispatch(): int
    {
        $this->jobs->reclaimStaleLocks();

        $batchSize = (int) apply_filters('network_media_offload_batch_size', 5);
        $maxAttempts = (int) apply_filters('network_media_offload_max_attempts', 3);

        $batch = $this->jobs->claimBatch(
            $batchSize,
            $this->ownership()->installState() === BucketOwnership::OWNER ? null : self::LOCAL_JOB_TYPES
        );

        foreach ($batch as $job) {
            $this->processJob($job, $maxAttempts);
        }

        return count($batch);
    }

    private function processJob(MediaJob $job, int $maxAttempts): void
    {
        $mediaObject = $this->objects->findById($job->mediaObjectId);

        if ($mediaObject === null || self::isStale($job, $mediaObject)) {
            $this->jobs->markStale($job->id);

            return;
        }

        $blockedBucket = $this->blockedBucket($job, $mediaObject);

        if ($blockedBucket !== null) {
            $this->jobs->release($job->id, (string) $job->lockToken, self::OWNER_WAIT_SECONDS, sprintf(
                /* translators: %s: bucket name */
                __('Waiting: this install may not change the bucket "%s" right now. See the Network Media Offload network screen.', 'network-media-offload'),
                $blockedBucket
            ));

            return;
        }

        if ($job->jobType === 'remove_local_copy') {
            $this->processRemoveLocalCopyJob($job, $mediaObject, $maxAttempts);

            return;
        }

        if ($job->jobType === 'delete_remote_files') {
            $this->processDeleteRemoteFilesJob($job, $maxAttempts);

            return;
        }

        if ($job->jobType === 'audit_attachment') {
            $this->processAuditJob($job, $mediaObject, $maxAttempts);

            return;
        }

        if ($job->jobType === 'pull_attachment') {
            $this->processPullJob($job, $mediaObject, $maxAttempts);

            return;
        }

        if ($job->jobType === 'regenerate_derivatives') {
            $this->processRegenerateDerivativesJob($job, $mediaObject, $maxAttempts);

            return;
        }

        $this->processPushJob($job, $mediaObject, $maxAttempts);
    }

    private function processAuditJob(MediaJob $job, MediaObject $mediaObject, int $maxAttempts): void
    {
        if ($this->attachmentAuditor->audit($job->blogId, $mediaObject->attachmentId)) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            'connection_failed',
            __('Could not check the bucket for this attachment.', 'network-media-offload')
        );
    }

    private function processPullJob(MediaJob $job, MediaObject $mediaObject, int $maxAttempts): void
    {
        if ($this->pullAttachmentService->pull($job->blogId, $mediaObject->attachmentId)) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            'pull_failed',
            __('One or more files for this attachment could not be restored from the bucket.', 'network-media-offload')
        );
    }

    private function processRegenerateDerivativesJob(MediaJob $job, MediaObject $mediaObject, int $maxAttempts): void
    {
        if ($this->regenerateDerivativesService->regenerate($job->blogId, $mediaObject->attachmentId)) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            'regenerate_failed',
            __('One or more missing derivatives for this attachment could not be restored or regenerated.', 'network-media-offload')
        );
    }

    /**
     * Unlike every other job type, this one doesn't care whether the
     * media object is still `isOffloaded()` — the attachment is already
     * gone (`DeleteAttachmentSubscriber` only ever creates this job
     * after marking the object `deleted_locally`), so there's no status
     * to protect from being overwritten, only bucket files to clean up.
     */
    private function processDeleteRemoteFilesJob(MediaJob $job, int $maxAttempts): void
    {
        if ($this->deleteRemoteFilesService->delete($job->mediaObjectId)) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            'remote_delete_failed',
            __('One or more files for this attachment could not be removed from the bucket.', 'network-media-offload')
        );
    }

    private function processRemoveLocalCopyJob(MediaJob $job, MediaObject $mediaObject, int $maxAttempts): void
    {
        // Nothing left to do if the attachment isn't (or is no longer)
        // offloaded — a concurrent cleanup already handled it, or it
        // was reverted since this job was queued.
        if (! $mediaObject->isOffloaded()) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        if ($this->localCopyRemover->remove($job->blogId, $mediaObject->attachmentId)) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        // Not re-checked against a fresh MediaObject the way the push
        // path's failure branch is below: removal is naturally
        // idempotent (LocalCopyRemover re-checks isOffloaded() and the
        // file's own existence every time it runs), so a stale-lock
        // double-run here just repeats a harmless no-op rather than
        // overwriting a verified success the way a push failure could.
        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            'local_delete_failed',
            __('The local file(s) for this attachment could not be removed.', 'network-media-offload')
        );
    }

    private function processPushJob(MediaJob $job, MediaObject $mediaObject, int $maxAttempts): void
    {
        // Re-fetched fresh rather than trusting the copy handed in —
        // it was read moments earlier, in processJob(), and even that
        // small a gap is enough for a concurrent manual push, or
        // another worker that reclaimed this exact job's stale lock,
        // to have already finished it (H3, plan/07-OPEN-QUESTIONS.md
        // #24 — a narrower version of the same race the check below
        // guards against, just before any work starts instead of
        // after). Found live during Phase 5 hardening: an attachment
        // pushed manually while its own auto-enqueued job was still
        // sitting `pending` ends up here once that job is finally
        // claimed. Without this check, markPushing() below would
        // overwrite the already-correct `offloaded` status, and
        // PushAttachmentService would re-run against a local file that
        // retention may have already removed — turning a real success
        // into a false "no local file" failure. This must run before
        // markPushing(), not after — by the time push() itself
        // re-checks, markPushing() has already destroyed the
        // information it needed.
        if (($this->objects->findById($mediaObject->id) ?? $mediaObject)->isOffloaded()) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        $this->objects->markPushing($mediaObject->id);

        $result = $this->pushAttachmentService->push($job->blogId, $mediaObject->attachmentId);

        if ($result->success) {
            // If this worker's lock was reclaimed as stale mid-push and
            // reassigned, this no-ops instead of overwriting whatever
            // the worker that now actually owns the row already
            // recorded (H3, plan/07-OPEN-QUESTIONS.md #24) — harmless
            // either way, since the object itself is already correctly
            // `offloaded` regardless of which worker's job-row update
            // wins.
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        // H3 (plan/07-OPEN-QUESTIONS.md #24): re-check the object
        // fresh, not the copy fetched before push() ran (which could
        // have taken long enough for a stale-lock reclaim and a second
        // worker to finish first). Without this, a slow worker's late
        // failure could unconditionally overwrite an object another
        // worker already correctly verified and marked `offloaded` —
        // the exact same "leftover job racing a real success" shape as
        // the isOffloaded() check at the top of this method, just
        // checked again after doing the work instead of only before it.
        $freshMediaObject = $this->objects->findById($mediaObject->id);

        if ($freshMediaObject !== null && $freshMediaObject->isOffloaded()) {
            $this->jobs->markDone($job->id, $job->lockToken);

            return;
        }

        // Ownership changed between the check before this job and the
        // push itself: wait, never fail (Safety Rule 13).
        if ($result->errorCode === PushResult::NOT_OWNER) {
            $this->objects->markQueued($mediaObject->id);
            $this->jobs->release($job->id, (string) $job->lockToken, self::OWNER_WAIT_SECONDS, $result->message);

            return;
        }

        // PushAttachmentService only marks the object failed itself
        // on a file-level failure — several of its earlier validation
        // checks (site disabled, not configured, no local file) return
        // a failure without touching object status at all. Since this
        // dispatcher is what moved the object to 'pushing' in the
        // first place, it's responsible for resolving that on every
        // failure path, not just some of them — otherwise the status
        // display gets stuck showing "Pushing…" forever.
        $this->objects->markFailed($mediaObject->id, $result->errorCode ?? 'push_failed', $result->message);

        // If the lock was lost, some other worker already finalized
        // this exact job row — its own outcome already stands, and
        // this no-ops rather than overwriting it.
        $this->jobs->markFailed(
            $job->id,
            $job->lockToken,
            $job->attempts,
            $maxAttempts,
            $result->errorCode ?? 'push_failed',
            $result->message
        );
    }

    /**
     * The bucket this job would change that this install may not change
     * right now (Safety Rule 13), or null. Checked before the job starts,
     * so it waits instead of failing; `SpacesClient` refuses the write
     * itself anyway.
     */
    private function blockedBucket(MediaJob $job, MediaObject $mediaObject): ?string
    {
        if (in_array($job->jobType, self::LOCAL_JOB_TYPES, true)) {
            return null;
        }

        $settings = $this->networkSettings->get();

        if ($job->jobType === 'audit_attachment') {
            $buckets = array_map(
                static fn (MediaObjectFile $file) => $file->bucketName,
                $this->objectFiles->getTrackedForRevision($mediaObject->id, $mediaObject->currentRevision)
            );
            $deletes = false;
        } elseif ($job->jobType === 'delete_remote_files') {
            $buckets = array_map(static fn (MediaObjectFile $file) => $file->bucketName, $this->objectFiles->getAllVerifiedForObject($mediaObject->id));
            // With backup on, files are only marked for the sweep.
            $deletes = ! $settings->hasBackup();
        } else {
            $buckets = [$settings->bucketNameForSite($this->siteSettings->get($job->blogId))];
            $deletes = false;
        }

        foreach (array_unique(array_filter($buckets, static fn (string $name) => $name !== '')) as $bucket) {
            if ($this->ownership()->isBlocked($bucket, $deletes)) {
                return $bucket;
            }
        }

        return null;
    }

    private function ownership(): BucketOwnership
    {
        return $this->ownership ?? BucketOwnership::instance();
    }

    /**
     * Safety Rule 7, "stale jobs never win": if the attachment moved
     * on to a new revision since this job was created, the job is
     * discarded rather than run against data that's no longer
     * current.
     */
    public static function isStale(MediaJob $job, MediaObject $mediaObject): bool
    {
        return $job->revision !== $mediaObject->currentRevision;
    }
}
