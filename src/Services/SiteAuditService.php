<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\OffloadStatusPresenter;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the per-site "Audit this site" button — a thin wrapper around
 * `BatchJobRunner`, the same shape as `LocalCleanupService`: creates
 * `audit_attachment` jobs through the real `network_media_jobs` queue,
 * handled by `JobDispatcher`/`AttachmentAuditor`. On-demand only, no
 * scheduled cron run, and every click checks every offloaded
 * attachment on the site — not just ones touched since a previous run,
 * since there is no previous-run state to compare against. See
 * plan/07-OPEN-QUESTIONS.md #47.
 */
final class SiteAuditService
{
    private const JOB_TYPE = 'audit_attachment';
    private const TRANSIENT_PREFIX = 'network_media_offload_audit_';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BatchJobRunner $runner = new BatchJobRunner()
    ) {
    }

    /**
     * Every offloaded attachment on this site, plus any an earlier audit
     * marked missing — cheap to list (no disk/bucket scanning here;
     * that's the job's own work), unlike `PullMediaService`/
     * `DerivativeRegenerationService`'s candidate lists.
     *
     * @return array<int, array{id: int, label: string, type: string, detail: string}>
     */
    public function candidates(int $blogId): array
    {
        $attachmentIds = $this->objects->findAuditableAttachmentIdsForSite($blogId);

        switch_to_blog($blogId);

        try {
            $result = [];

            foreach ($attachmentIds as $attachmentId) {
                $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

                $result[] = [
                    'id' => $attachmentId,
                    'label' => get_the_title($attachmentId) ?: ('#' . $attachmentId),
                    'type' => AttachmentFiles::typeLabel($attachmentId),
                    'detail' => OffloadStatusPresenter::label($mediaObject),
                ];
            }

            return $result;
        } finally {
            restore_current_blog();
        }
    }

    /**
     * @param array<int, int> $selectedAttachmentIds
     * @return array{total: int, audited: int, failed: int, remaining: int, done: bool}
     */
    public function start(int $blogId, array $selectedAttachmentIds): array
    {
        return $this->fromRunnerProgress(
            $this->runner->start(self::transientKey($blogId), $blogId, $selectedAttachmentIds, self::JOB_TYPE)
        );
    }

    /**
     * @return array{total: int, audited: int, failed: int, remaining: int, done: bool}|null
     */
    public function tick(int $blogId): ?array
    {
        $progress = $this->runner->tick(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, audited: int, failed: int, remaining: int, done: bool}|null
     */
    public function progress(int $blogId): ?array
    {
        $progress = $this->runner->progress(self::transientKey($blogId), $blogId);

        return $progress === null ? null : $this->fromRunnerProgress($progress);
    }

    /**
     * @return array{total: int, audited: int, failed: int, remaining: int, done: bool}
     */
    public function stop(int $blogId): array
    {
        return $this->fromRunnerProgress($this->runner->stop(self::transientKey($blogId), $blogId));
    }

    /**
     * @param array{total: int, offloaded: int, failed: int, remaining: int, done: bool} $progress
     * @return array{total: int, audited: int, failed: int, remaining: int, done: bool}
     */
    private function fromRunnerProgress(array $progress): array
    {
        return [
            'total' => $progress['total'],
            'audited' => $progress['offloaded'],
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
