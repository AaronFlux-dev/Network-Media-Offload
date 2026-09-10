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
 * Drives the per-site "Retry all" button — re-enqueues currently-failed
 * attachments through the real queue, not a synchronous loop, per
 * plan/07-OPEN-QUESTIONS.md #23. Now goes through the same review
 * table + progress popup as "push existing media," via the shared
 * `BatchJobRunner`, instead of a blind "retry every failed item, then
 * redirect with a count" — plan/10-BUCKET-SYNC-COMPARISON.md §2.
 */
final class RetryFailedService
{
    private const TRANSIENT_PREFIX = 'network_media_offload_retry_failed_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * Cheap enough (just a status-filtered row read, no disk scanning)
     * to compute on every page load, unlike the existing-media
     * candidate list — callers may pass this straight through from
     * whatever `findFailedForSite()` list they already loaded for the
     * "Needs attention" table instead of calling this again.
     *
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    public function candidates(int $blogId): array
    {
        return array_map(
            static fn (MediaObject $mediaObject): array => [
                'id' => $mediaObject->attachmentId,
                'label' => get_the_title($mediaObject->attachmentId) ?: ('#' . $mediaObject->attachmentId),
                'type' => AttachmentFiles::typeLabel($mediaObject->attachmentId),
                'detail' => (string) $mediaObject->lastErrorMessage,
            ],
            $this->objects->findFailedForSite($blogId)
        );
    }

    /**
     * @param array<int, int>|null $selectedAttachmentIds narrows the
     *     retry to this subset of currently-failed attachments; null
     *     means every currently-failed one (triggering without a
     *     review step).
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, ?array $selectedAttachmentIds = null): array
    {
        $failedIds = array_map(
            static fn (MediaObject $mediaObject): int => $mediaObject->attachmentId,
            $this->objects->findFailedForSite($blogId)
        );

        $attachmentIds = $selectedAttachmentIds === null
            ? $failedIds
            : array_values(array_intersect($failedIds, $selectedAttachmentIds));

        return $this->runner->start(self::transientKey($blogId), $blogId, $attachmentIds);
    }

    /**
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        return $this->runner->tick(self::transientKey($blogId), $blogId);
    }

    /**
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(int $blogId): ?array
    {
        return $this->runner->progress(self::transientKey($blogId), $blogId);
    }

    /**
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function stop(int $blogId): array
    {
        return $this->runner->stop(self::transientKey($blogId), $blogId);
    }

    private static function transientKey(int $blogId): string
    {
        return self::TRANSIENT_PREFIX . $blogId;
    }
}
