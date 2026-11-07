<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Support\RunState;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the network screen's **Audit all sites using this bucket**:
 * the same `audit_attachment` job "Audit this site" creates, queued for
 * every attachment with a file in one bucket, across every site. This is
 * also the "recover a whole bucket" action: after a bulk delete outside
 * the plugin, or a bucket re-created empty, it copies every recoverable
 * file back from the backup. See
 * plan/12-STAGING-AND-DISASTER-RECOVERY.md A4.
 *
 * Network-wide, so its progress is one `RunState` rather than
 * `BatchJobRunner`'s per-site one; the jobs themselves are ordinary
 * queue jobs, finished by cron even if the popup is closed.
 */
final class NetworkAuditService
{
    private const STATE_KEY = 'network_media_offload_network_audit';
    private const JOB_TYPE = 'audit_attachment';

    public function __construct(
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly JobDispatcher $dispatcher = new JobDispatcher()
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function buckets(): array
    {
        return $this->objectFiles->bucketsInUse();
    }

    /**
     * Idempotent: an audit already running is returned, not restarted.
     *
     * @return array{bucket: string, total: int, audited: int, failed: int, remaining: int, done: bool}|string
     */
    public function start(string $bucketName): array|string
    {
        $existing = $this->progress();

        if ($existing !== null && ! $existing['done']) {
            return $existing['bucket'] === $bucketName
                ? $existing
                : sprintf(
                    /* translators: %s: bucket name */
                    __('An audit of the bucket "%s" is still running. Wait for it to finish, then start this one.', 'network-media-offload'),
                    $existing['bucket']
                );
        }

        // The audit copies files back into the bucket, so it needs an
        // owner, but not a current one: it is how a database found older
        // than the bucket is reconciled (plan/12-STAGING-AND-DISASTER-RECOVERY.md B6).
        $ownership = BucketOwnership::instance();
        $refusal = $ownership->refusal($bucketName, false);

        if ($refusal !== null) {
            return $refusal;
        }

        if (! in_array($bucketName, $this->buckets(), true)) {
            return __('That bucket has no files to audit. Reload this page.', 'network-media-offload');
        }

        $ownership->recordAuditStarted($bucketName);

        $jobIds = [];

        foreach ($this->objectFiles->findAuditTargetsInBucket($bucketName) as $target) {
            $job = $this->jobs->create($target['blog_id'], $target['media_object_id'], $target['revision'], self::JOB_TYPE);

            if ($job !== null) {
                $jobIds[] = $job->id;
            }
        }

        RunState::set(self::STATE_KEY, ['bucket' => $bucketName, 'job_ids' => $jobIds], DAY_IN_SECONDS);

        return $this->tick() ?? $this->compute($bucketName, $jobIds);
    }

    /**
     * @return array{bucket: string, total: int, audited: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(): ?array
    {
        if (! is_array(RunState::get(self::STATE_KEY))) {
            return null;
        }

        $this->dispatcher->dispatch();

        $progress = $this->progress();

        if ($progress !== null && $progress['done']) {
            RunState::delete(self::STATE_KEY);
        }

        return $progress;
    }

    /**
     * @return array{bucket: string, total: int, audited: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(): ?array
    {
        $state = RunState::get(self::STATE_KEY);

        return is_array($state) ? $this->compute($state['bucket'], $state['job_ids']) : null;
    }

    /**
     * Stops watching only: the queued audits are left to finish, like
     * "Process queue now". An audit only ever repairs, so there's no
     * half-done state worth cancelling.
     *
     * @return array{bucket: string, total: int, audited: int, failed: int, remaining: int, done: bool}
     */
    public function stop(): array
    {
        $progress = $this->progress();
        RunState::delete(self::STATE_KEY);

        return $progress !== null
            ? ['done' => true] + $progress
            : ['bucket' => '', 'total' => 0, 'audited' => 0, 'failed' => 0, 'remaining' => 0, 'done' => true];
    }

    /**
     * @param array<int, int> $jobIds
     * @return array{bucket: string, total: int, audited: int, failed: int, remaining: int, done: bool}
     */
    private function compute(string $bucketName, array $jobIds): array
    {
        $counts = $this->jobs->statusCountsForIds($jobIds);
        $total = count($jobIds);

        return [
            'bucket' => $bucketName,
            'total' => $total,
            'audited' => $counts['done'],
            'failed' => $counts['failed'],
            'remaining' => $counts['remaining'],
            // Also done once nothing is waiting or running: deleting an
            // attachment mid-audit cancels its pending audit job.
            'done' => $total === 0 || $counts['done'] + $counts['failed'] >= $total || $counts['remaining'] === 0,
        ];
    }
}
