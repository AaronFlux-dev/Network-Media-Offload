<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Queue;

use NetworkMediaOffload\Persistence\MediaJob;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Services\LocalCopyRemover;
use NetworkMediaOffload\Services\PushAttachmentService;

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
 * way — see plan/07-OPEN-QUESTIONS.md #36.
 */
final class JobDispatcher
{
    public function __construct(
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly PushAttachmentService $pushAttachmentService = new PushAttachmentService(),
        private readonly LocalCopyRemover $localCopyRemover = new LocalCopyRemover()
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

        $batch = $this->jobs->claimBatch($batchSize);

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

        if ($job->jobType === 'remove_local_copy') {
            $this->processRemoveLocalCopyJob($job, $mediaObject, $maxAttempts);

            return;
        }

        $this->processPushJob($job, $mediaObject, $maxAttempts);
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
