<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Support\RunState;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The engine behind every queue-driven bulk-action popup: "push
 * existing media," "retry all failed," and the Media Library bulk
 * push all enqueue a caller-supplied list of attachment IDs and track
 * the same total/offloaded/failed/remaining/done shape against a
 * `RunState` keyed by the caller, differing only in which attachment
 * IDs they hand it and which key they use for it. Pulled out
 * of what was `ExistingMediaPushService` alone so those three features
 * share one polling/locking implementation instead of three near-copies
 * of it — see plan/09-CODING-STANDARDS.md's "no duplicated logic
 * between the admin UI, AJAX handler, and cron dispatcher" rule, and
 * plan/07-OPEN-QUESTIONS.md #32 for the sibling plugin this pattern
 * was compared against.
 */
final class BatchJobRunner
{
    private const STATE_TTL = DAY_IN_SECONDS;

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly JobDispatcher $dispatcher = new JobDispatcher()
    ) {
    }

    /**
     * Idempotent: if a batch is already running under this state
     * key, returns its current progress instead of starting a second,
     * overlapping one.
     *
     * $jobType lets this be reused for job types other than a push —
     * e.g. `remove_local_copy` (`LocalCleanupService`) — whose
     * per-item work doesn't move a `MediaObject` through
     * queued/pushing/offloaded the way a push does, so `markQueued()`
     * is skipped for anything but a real push, and progress for those
     * is read from the created jobs' own status instead — see
     * computeProgress() below.
     *
     * @param array<int, int> $attachmentIds
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function start(string $stateKey, int $blogId, array $attachmentIds, string $jobType = 'push_attachment'): array
    {
        $existing = $this->progress($stateKey, $blogId);

        if ($existing !== null && ! $existing['done']) {
            return $existing;
        }

        $jobIds = [];

        foreach ($attachmentIds as $attachmentId) {
            $mediaObject = $this->objects->findOrCreate($blogId, $attachmentId);
            $job = $this->jobs->create($blogId, $mediaObject->id, $mediaObject->currentRevision, $jobType);

            // No job, nothing to wait for: the batch still finishes once
            // its other jobs are done (see noJobLeft()).
            if ($job === null) {
                continue;
            }

            $jobIds[] = $job->id;

            if ($jobType === 'push_attachment') {
                $this->objects->markQueued($mediaObject->id);
            }
        }

        RunState::set($stateKey, [
            'attachment_ids' => $attachmentIds,
            'job_ids' => $jobIds,
            'job_type' => $jobType,
            'total' => count($attachmentIds),
        ], self::STATE_TTL);

        return $this->computeProgress($blogId, $attachmentIds, $jobType, $jobIds);
    }

    /**
     * One AJAX-loop tick: drives the same dispatcher the network cron
     * schedule uses (plan/04-UPLOAD-AND-QUEUE-FLOW.md §1 — "faster
     * cron," not a separate mechanism), then reports progress for this
     * batch specifically. Safe to call from more than one open popup
     * at once, or alongside a real cron tick — claimBatch()'s atomic
     * UPDATE is what makes that safe; see
     * plan/07-OPEN-QUESTIONS.md #32.
     *
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(string $stateKey, int $blogId): ?array
    {
        $batch = RunState::get($stateKey);

        if ($batch === false) {
            return null;
        }

        $this->dispatcher->dispatch();

        $progress = $this->computeProgress($blogId, $batch['attachment_ids'], $batch['job_type'] ?? 'push_attachment', $batch['job_ids'] ?? []);

        if ($progress['done']) {
            RunState::delete($stateKey);
        }

        return $progress;
    }

    /**
     * Reads current progress without doing any work — used to detect
     * and resume an in-progress batch when a screen is (re)opened.
     *
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(string $stateKey, int $blogId): ?array
    {
        $batch = RunState::get($stateKey);

        if ($batch === false) {
            return null;
        }

        return $this->computeProgress($blogId, $batch['attachment_ids'], $batch['job_type'] ?? 'push_attachment', $batch['job_ids'] ?? []);
    }

    /**
     * Cancels every still-`pending` job from this batch, by the job ids
     * it saved at start, so other work on the same files is never
     * cancelled with it (plan/07-OPEN-QUESTIONS.md #56, M6). For a push
     * batch, also reverts those objects to `local_only` — nothing
     * already offloaded, or mid-flight in a job already `processing`,
     * is touched. A non-push batch (e.g. `remove_local_copy`) has no
     * such object-status concept to revert — the object stays exactly
     * as it was, since a cancelled removal simply never happened.
     *
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function stop(string $stateKey, int $blogId): array
    {
        $batch = RunState::get($stateKey);

        if ($batch === false) {
            return ['total' => 0, 'offloaded' => 0, 'failed' => 0, 'remaining' => 0, 'done' => true];
        }

        $jobType = $batch['job_type'] ?? 'push_attachment';
        $cancelledMediaObjectIds = $this->jobs->deletePendingByIds($batch['job_ids'] ?? []);

        if ($jobType === 'push_attachment') {
            foreach ($cancelledMediaObjectIds as $cancelledMediaObjectId) {
                $this->objects->markLocalOnly($cancelledMediaObjectId);
            }
        }

        $progress = $this->computeProgress($blogId, $batch['attachment_ids'], $jobType, $batch['job_ids'] ?? []);
        RunState::delete($stateKey);

        return $progress;
    }

    /**
     * @param array<int, int> $attachmentIds
     * @param array<int, int> $jobIds
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    private function computeProgress(int $blogId, array $attachmentIds, string $jobType, array $jobIds): array
    {
        if ($jobType !== 'push_attachment') {
            return $this->computeJobStatusProgress(count($attachmentIds), $jobIds);
        }

        $offloaded = 0;
        $failed = 0;

        foreach ($attachmentIds as $attachmentId) {
            $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

            if ($mediaObject === null) {
                continue;
            }

            if ($mediaObject->status === 'offloaded') {
                $offloaded++;
            } elseif ($mediaObject->status === 'failed') {
                $failed++;
            }
        }

        $progress = ExistingMediaProgress::compute(count($attachmentIds), $offloaded, $failed);

        // A job this batch shared with another one can be cancelled by
        // the other batch's Stop; that file is then neither offloaded nor
        // failed. Once none of this batch's jobs are waiting or running,
        // it's finished either way.
        if (! $progress['done'] && $this->noJobLeft($jobIds)) {
            $progress['remaining'] = 0;
            $progress['done'] = true;
        }

        return $progress;
    }

    /**
     * @param array<int, int> $jobIds
     */
    private function noJobLeft(array $jobIds): bool
    {
        return $jobIds !== [] && $this->jobs->statusCountsForIds($jobIds)['remaining'] === 0;
    }

    /**
     * Progress for a non-push batch, read directly from this batch's
     * own job rows' terminal status rather than any `MediaObject`
     * concept — `LocalCleanupService`'s public contract names this
     * `removed` rather than `offloaded`, so the field is renamed at
     * that thin-wrapper layer, not here.
     *
     * @param array<int, int> $jobIds
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    private function computeJobStatusProgress(int $total, array $jobIds): array
    {
        $counts = $this->jobs->statusCountsForIds($jobIds);

        return [
            'total' => $total,
            'offloaded' => $counts['done'],
            'failed' => $counts['failed'],
            'remaining' => $counts['remaining'],
            // Also done once nothing is waiting or running: a job shared
            // with another batch may have been cancelled by its Stop.
            'done' => $total === 0 || ($counts['done'] + $counts['failed']) >= $total || ($jobIds !== [] && $counts['remaining'] === 0),
        ];
    }
}
