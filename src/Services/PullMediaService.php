<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the per-site "Pull media back to server" button — a thin
 * wrapper around `BatchJobRunner`, the same shape as
 * `LocalCleanupService`: creates `pull_attachment` jobs through the
 * real `network_media_jobs` queue, handled by
 * `JobDispatcher`/`PullAttachmentService`. See
 * plan/07-OPEN-QUESTIONS.md #47.
 */
final class PullMediaService
{
    private const JOB_TYPE = 'pull_attachment';
    private const TRANSIENT_PREFIX = 'network_media_offload_pull_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * Every offloaded attachment on this site that has at least one
     * file verified in the bucket but missing from local disk —
     * computed on demand, only when the admin clicks the button, same
     * reasoning as every other per-file disk scan in this plugin
     * (`ExistingMediaPushService::preview()`,
     * `LocalCleanupService::candidates()`): fine once, not on every
     * page load.
     *
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    public function candidates(int $blogId): array
    {
        $attachmentIds = $this->objects->findOffloadedAttachmentIdsForSite($blogId);

        switch_to_blog($blogId);

        try {
            $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
            $result = [];

            foreach ($attachmentIds as $attachmentId) {
                $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

                if ($mediaObject === null) {
                    continue;
                }

                $missingCount = 0;

                foreach ($this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision) as $file) {
                    if (! file_exists($basedir . $file->relativeLocalPath)) {
                        $missingCount++;
                    }
                }

                if ($missingCount === 0) {
                    continue;
                }

                $result[] = [
                    'id' => $attachmentId,
                    'label' => get_the_title($attachmentId) ?: ('#' . $attachmentId),
                    'type' => AttachmentFiles::typeLabel($attachmentId),
                    'detail' => sprintf(
                        /* translators: %d: number of files missing from local disk */
                        _n('%d file missing locally', '%d files missing locally', $missingCount, 'network-media-offload'),
                        $missingCount
                    ),
                ];
            }

            return $result;
        } finally {
            restore_current_blog();
        }
    }

    /**
     * @param array<int, int> $selectedAttachmentIds
     * @return array{total: int, pulled: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, array $selectedAttachmentIds): array
    {
        return $this->fromRunnerProgress(
            $this->runner->start(self::transientKey($blogId), $blogId, $selectedAttachmentIds, self::JOB_TYPE)
        );
    }

    /**
     * @return array{total: int, pulled: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        $progress = $this->runner->tick(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, pulled: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(int $blogId): ?array
    {
        $progress = $this->runner->progress(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, pulled: int, failed: int, remaining: int, done: bool}
     */
    public function stop(int $blogId): array
    {
        return $this->fromRunnerProgress($this->runner->stop(self::transientKey($blogId), $blogId));
    }

    /**
     * @param array{total: int, offloaded: int, failed: int, remaining: int, done: bool} $progress
     * @return array{total: int, pulled: int, failed: int, remaining: int, done: bool}
     */
    private function fromRunnerProgress(array $progress): array
    {
        return [
            'total' => $progress['total'],
            'pulled' => $progress['offloaded'],
            'failed' => $progress['failed'],
            'remaining' => $progress['remaining'],
            'done' => $progress['done'],
        ];
    }

    private static function transientKey(int $blogId): string
    {
        return self::TRANSIENT_PREFIX . $blogId;
    }
}
