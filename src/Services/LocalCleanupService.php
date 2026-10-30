<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the per-site "Free local disk space" button and the Media
 * Library "Remove local copy from server" bulk action — both remove
 * the local files of attachments that are already offloaded *and*
 * still have a local copy (retention was "keep," or a switch to
 * "remove" only applies going forward — this is the retroactive
 * cleanup neither of those cover). See plan/07-OPEN-QUESTIONS.md #36.
 *
 * A thin wrapper around `BatchJobRunner`, the same shape as
 * `ExistingMediaPushService`/`RetryFailedService`/`BulkPushService` —
 * removal jobs (`job_type = 'remove_local_copy'`) go through the real
 * `network_media_jobs` queue, handled by `JobDispatcher`/
 * `LocalCopyRemover`, so a cleanup run keeps advancing via the
 * network-wide cron dispatcher even if the browser tab that started it
 * is closed, exactly like every other bulk action here — it no longer
 * runs its own separate transient-tracked chunk loop.
 */
final class LocalCleanupService
{
    private const JOB_TYPE = 'remove_local_copy';
    private const TRANSIENT_PREFIX = 'network_media_offload_local_cleanup_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    /**
     * Every offloaded attachment on this site that still has a local
     * copy — computed on demand (only when the admin clicks the
     * button), same reasoning as the other on-demand candidate lists
     * in this plugin: scanning every file on every page load is
     * exactly what made `ExistingMediaPushService`'s preview need
     * caching in the first place.
     *
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    public function candidates(int $blogId): array
    {
        return $this->candidatesFromIds($blogId, $this->eligibleAttachmentIds($blogId));
    }

    /**
     * Offloaded attachments that still have a local copy, minus any not
     * yet in the backup while backup is configured: their local copy is
     * the second copy and stays until the next backup
     * (`LocalCopyRemover::isBackedUpEnoughToRemove()`).
     *
     * @return array<int, int>
     */
    public function eligibleAttachmentIds(int $blogId): array
    {
        $attachmentIds = $this->objects->findAttachmentIdsForStatusFilter($blogId, 'offloaded_local_intact');
        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasBackup()) {
            return $attachmentIds;
        }

        return array_values(array_filter($attachmentIds, function (int $attachmentId) use ($blogId, $networkSettings) {
            $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

            return $mediaObject !== null
                && LocalCopyRemover::isBackedUpEnoughToRemove($networkSettings, $this->objectFiles, $mediaObject->id, $mediaObject->currentRevision);
        }));
    }

    /**
     * The Media Library bulk action's candidate source — the admin's
     * raw selection, narrowed to whichever ones are actually eligible.
     * Attachments in the selection that aren't offloaded, or don't
     * have a local copy, are excluded rather than shown as checkable
     * rows with nothing to do — `$skipped` reports how many so the
     * admin knows they were seen, not silently dropped (same pattern
     * as `BulkPushService::candidates()`'s "already offloaded" count).
     *
     * @param array<int, int> $attachmentIds
     * @return array{candidates: array<int, array{id: int, label: string, type: string, detail: string}>, skipped: int}
     */
    public function candidatesFromSelection(int $blogId, array $attachmentIds): array
    {
        $eligible = array_values(array_intersect($attachmentIds, $this->eligibleAttachmentIds($blogId)));

        return [
            'candidates' => $this->candidatesFromIds($blogId, $eligible),
            'skipped' => count($attachmentIds) - count($eligible),
        ];
    }

    /**
     * Idempotent: if a cleanup batch is already running for this site,
     * returns its current progress instead of starting a second,
     * overlapping one.
     *
     * @param array<int, int> $selectedAttachmentIds
     * @return array{total: int, removed: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, array $selectedAttachmentIds): array
    {
        return $this->fromRunnerProgress(
            $this->runner->start(self::transientKey($blogId), $blogId, $selectedAttachmentIds, self::JOB_TYPE)
        );
    }

    /**
     * @return array{total: int, removed: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        $progress = $this->runner->tick(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, removed: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(int $blogId): ?array
    {
        $progress = $this->runner->progress(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, removed: int, failed: int, remaining: int, done: bool}
     */
    public function stop(int $blogId): array
    {
        return $this->fromRunnerProgress($this->runner->stop(self::transientKey($blogId), $blogId));
    }

    /**
     * `BatchJobRunner` reports its generic count under `offloaded` —
     * this service's own public contract (predating the refactor onto
     * `BatchJobRunner`, and what the shared bulk-action popup JS
     * already reads via `doneField: 'removed'`) names it `removed`
     * instead.
     *
     * @param array{total: int, offloaded: int, failed: int, remaining: int, done: bool} $progress
     * @return array{total: int, removed: int, failed: int, remaining: int, done: bool}
     */
    private function fromRunnerProgress(array $progress): array
    {
        return [
            'total' => $progress['total'],
            'removed' => $progress['offloaded'],
            'failed' => $progress['failed'],
            'remaining' => $progress['remaining'],
            'done' => $progress['done'],
        ];
    }

    /**
     * @param array<int, int> $attachmentIds
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    private function candidatesFromIds(int $blogId, array $attachmentIds): array
    {
        switch_to_blog($blogId);

        try {
            $result = [];

            foreach ($attachmentIds as $attachmentId) {
                $bytes = array_sum(array_column(AttachmentFiles::forAttachment($attachmentId), 'size'));

                $result[] = [
                    'id' => $attachmentId,
                    'label' => get_the_title($attachmentId) ?: ('#' . $attachmentId),
                    'type' => AttachmentFiles::typeLabel($attachmentId),
                    'detail' => size_format($bytes),
                ];
            }

            return $result;
        } finally {
            restore_current_blog();
        }
    }

    private static function transientKey(int $blogId): string
    {
        return self::TRANSIENT_PREFIX . $blogId;
    }
}
