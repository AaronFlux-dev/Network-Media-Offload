<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the per-site "push existing media" button —
 * plan/04-UPLOAD-AND-QUEUE-FLOW.md §3. No Operation/OperationTarget
 * table (plan/01-ARCHITECTURE-AND-DATA.md §4 rules that out as
 * overkill for one bulk action) — the confirmed attachment-ID list
 * for an in-progress run lives in a transient, just long enough for
 * Stop and a reopened screen to know which jobs belong to *this* push
 * rather than the whole network queue. See
 * plan/07-OPEN-QUESTIONS.md #23. The actual job-creation/polling
 * mechanics live in `BatchJobRunner`, shared with every other
 * queue-driven bulk action's popup.
 */
final class ExistingMediaPushService
{
    private const TRANSIENT_PREFIX = 'network_media_offload_existing_push_';
    private const PREVIEW_CACHE_PREFIX = 'network_media_offload_preview_';
    private const PREVIEW_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * Scans every un-offloaded attachment's files on disk
     * (file_exists()/filesize() per file) to build this estimate —
     * found during a real-world usage audit running unbatched on
     * every load of the site settings page, slow on a large library
     * before any actual pushing even starts. Cached for a few
     * minutes; $forceRefresh bypasses that (the "Recalculate" link on
     * the settings screen). Never used by start() itself, which always
     * computes the real, current attachment list fresh — only this
     * display estimate is cached.
     *
     * @return array{count: int, totalBytes: int}
     */
    public function preview(int $blogId, bool $forceRefresh = false): array
    {
        $cacheKey = self::PREVIEW_CACHE_PREFIX . $blogId;

        if (! $forceRefresh) {
            $cached = get_transient($cacheKey);

            if ($cached !== false) {
                return $cached;
            }
        }

        $attachmentIds = $this->objects->findUnoffloadedAttachmentIdsForSite($blogId);

        switch_to_blog($blogId);

        try {
            $totalBytes = 0;

            foreach ($attachmentIds as $attachmentId) {
                foreach (AttachmentFiles::forAttachment($attachmentId) as $file) {
                    $totalBytes += $file['size'];
                }
            }
        } finally {
            restore_current_blog();
        }

        $result = ['count' => count($attachmentIds), 'totalBytes' => $totalBytes];

        set_transient($cacheKey, $result, self::PREVIEW_CACHE_TTL);

        return $result;
    }

    /**
     * The review-table candidates for this site's un-offloaded
     * attachments — computed on demand (only when the admin actually
     * clicks the button), never on every page load, since per-file
     * disk scanning is exactly what made `preview()` need caching in
     * the first place.
     *
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    public function candidates(int $blogId): array
    {
        $attachmentIds = $this->objects->findUnoffloadedAttachmentIdsForSite($blogId);

        switch_to_blog($blogId);

        try {
            $result = [];

            foreach ($attachmentIds as $attachmentId) {
                $bytes = 0;

                foreach (AttachmentFiles::forAttachment($attachmentId) as $file) {
                    $bytes += $file['size'];
                }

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

    /**
     * Idempotent: if a batch is already running for this site, returns
     * its current progress instead of starting a second, overlapping
     * one — plan/05-ADMIN-UI.md §3.
     *
     * @param array<int, int>|null $selectedAttachmentIds narrows the
     *     run to this subset of the review table's checked rows; null
     *     means every un-offloaded attachment (triggering without a
     *     review step).
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, ?array $selectedAttachmentIds = null): array
    {
        $attachmentIds = $this->objects->findUnoffloadedAttachmentIdsForSite($blogId);

        if ($selectedAttachmentIds !== null) {
            $attachmentIds = array_values(array_intersect($attachmentIds, $selectedAttachmentIds));
        }

        // The cached preview estimate is about to go stale the moment
        // this batch starts moving attachments off "un-offloaded" —
        // clear it now rather than let the settings screen show old
        // numbers for up to PREVIEW_CACHE_TTL after a push already
        // started.
        delete_transient(self::PREVIEW_CACHE_PREFIX . $blogId);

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
