<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\AttachmentRelativePath;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the per-site "Regenerate missing derivatives" button — a thin
 * wrapper around `BatchJobRunner`, the same shape as
 * `LocalCleanupService`: creates `regenerate_derivatives` jobs through
 * the real `network_media_jobs` queue, handled by
 * `JobDispatcher`/`RegenerateDerivativesService` (the per-attachment
 * worker — a different class despite the similar name; see that
 * class's own docblock). See plan/07-OPEN-QUESTIONS.md #48.
 */
final class DerivativeRegenerationService
{
    private const JOB_TYPE = 'regenerate_derivatives';
    private const TRANSIENT_PREFIX = 'network_media_offload_regenerate_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * Every offloaded attachment on this site with a local original but
     * at least one currently-registered derivative size missing from
     * disk — computed on demand, same reasoning as
     * `PullMediaService::candidates()`.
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
                if (! AttachmentFiles::originalExists($attachmentId)) {
                    continue;
                }

                $missingCount = $this->countMissingSizes($attachmentId, $basedir);

                if ($missingCount === 0) {
                    continue;
                }

                $result[] = [
                    'id' => $attachmentId,
                    'label' => get_the_title($attachmentId) ?: ('#' . $attachmentId),
                    'type' => AttachmentFiles::typeLabel($attachmentId),
                    'detail' => sprintf(
                        /* translators: %d: number of derivative sizes missing from local disk */
                        _n('%d size missing locally', '%d sizes missing locally', $missingCount, 'network-media-offload'),
                        $missingCount
                    ),
                ];
            }

            return $result;
        } finally {
            restore_current_blog();
        }
    }

    private function countMissingSizes(int $attachmentId, string $basedir): int
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata) || empty($metadata['sizes']) || ! is_array($metadata['sizes'])) {
            return 0;
        }

        $relativeOriginal = AttachmentRelativePath::original($attachmentId);

        if ($relativeOriginal === null) {
            return 0;
        }

        $dir = dirname($relativeOriginal);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);

        $missing = 0;

        foreach ($metadata['sizes'] as $sizeInfo) {
            if (! is_array($sizeInfo) || ! isset($sizeInfo['file']) || ! is_string($sizeInfo['file'])) {
                continue;
            }

            if (! file_exists($basedir . $dir . $sizeInfo['file'])) {
                $missing++;
            }
        }

        return $missing;
    }

    /**
     * @param array<int, int> $selectedAttachmentIds
     * @return array{total: int, regenerated: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, array $selectedAttachmentIds): array
    {
        return $this->fromRunnerProgress(
            $this->runner->start(self::transientKey($blogId), $blogId, $selectedAttachmentIds, self::JOB_TYPE)
        );
    }

    /**
     * @return array{total: int, regenerated: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        $progress = $this->runner->tick(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, regenerated: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(int $blogId): ?array
    {
        $progress = $this->runner->progress(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, regenerated: int, failed: int, remaining: int, done: bool}
     */
    public function stop(int $blogId): array
    {
        return $this->fromRunnerProgress($this->runner->stop(self::transientKey($blogId), $blogId));
    }

    /**
     * @param array{total: int, offloaded: int, failed: int, remaining: int, done: bool} $progress
     * @return array{total: int, regenerated: int, failed: int, remaining: int, done: bool}
     */
    private function fromRunnerProgress(array $progress): array
    {
        return [
            'total' => $progress['total'],
            'regenerated' => $progress['offloaded'],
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
