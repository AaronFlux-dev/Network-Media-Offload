<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the Media Library's "Push to bucket" Bulk Actions entry.
 * Previously ran `PushAttachmentService::push()` synchronously in a
 * loop within one request — a real timeout risk on a large selection,
 * accepted as a Phase 2 limit (plan/07-OPEN-QUESTIONS.md #18). Now
 * enqueues the admin's selection through the same real queue and
 * review-table popup as "push existing media" and "retry all," via the
 * shared `BatchJobRunner`, removing that risk instead of just warning
 * about it.
 */
final class BulkPushService
{
    private const TRANSIENT_PREFIX = 'network_media_offload_bulk_push_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * The admin's raw Bulk Actions selection may include attachments
     * already offloaded — those are excluded from the review table
     * rather than shown as checkable rows, since there is nothing left
     * to push for them (plan/09-CODING-STANDARDS.md's "a no-op needs
     * its own designed case" rule) — their count is reported instead
     * so the admin knows they were seen, not silently dropped.
     *
     * @param array<int, int> $attachmentIds
     * @return array{candidates: array<int, array{id: int, label: string, type: string, detail: string}>, skipped: int}
     */
    public function candidates(int $blogId, array $attachmentIds): array
    {
        $result = [];
        $skipped = 0;

        foreach ($attachmentIds as $attachmentId) {
            $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

            if ($mediaObject !== null && $mediaObject->isOffloaded()) {
                $skipped++;

                continue;
            }

            $result[] = [
                'id' => $attachmentId,
                'label' => get_the_title($attachmentId) ?: ('#' . $attachmentId),
                'type' => AttachmentFiles::typeLabel($attachmentId),
                'detail' => '',
            ];
        }

        return ['candidates' => $result, 'skipped' => $skipped];
    }

    /**
     * @param array<int, int> $selectedAttachmentIds
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, array $selectedAttachmentIds): array
    {
        return $this->runner->start(self::transientKey($blogId), $blogId, $selectedAttachmentIds);
    }

    /**
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        return $this->runner->tick(self::transientKey($blogId), $blogId);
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
