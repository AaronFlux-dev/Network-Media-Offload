<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read model for one network_media_objects row — one per attachment,
 * across the whole network. See plan/01-ARCHITECTURE-AND-DATA.md §3.
 */
final class MediaObject
{
    public function __construct(
        public readonly int $id,
        public readonly int $blogId,
        public readonly int $attachmentId,
        public readonly int $currentRevision,
        public readonly string $status,
        public readonly ?string $offloadedAt = null,
        public readonly ?string $verifiedAt = null,
        public readonly ?string $lastErrorCode = null,
        public readonly ?string $lastErrorMessage = null,
        // Null means "not tracked" — never set (row predates 1.6.0 and
        // hasn't been backfilled or touched yet) or not meaningful for
        // this status. Only ever trustworthy once `status` is
        // `offloaded`; kept as a stored value instead of a live
        // file_exists() check so list-view rendering and the status
        // filter stay cheap — see plan/07-OPEN-QUESTIONS.md #36.
        public readonly ?bool $hasLocalCopy = null
    ) {
    }

    public function isOffloaded(): bool
    {
        return $this->status === 'offloaded';
    }

    /**
     * Whether its verified files are served from the bucket. A `missing`
     * attachment still is: the audit only takes the files it couldn't
     * find (or found replaced) out of `verified`, so one lost size never
     * breaks the original and every other size.
     */
    public function isServedFromBucket(): bool
    {
        return in_array($this->status, ['offloaded', 'missing'], true);
    }

    /**
     * Whether a manual "Push to bucket" trigger (row action, Grid
     * popup/edit screen button) makes sense for this attachment right
     * now. False once it's `offloaded` (nothing left to push) or
     * `missing` (Phase 6's audit found nothing on either side — there's
     * no local file to push either, so the button would only ever fail
     * with "no local file to push"; see plan/07-OPEN-QUESTIONS.md #47).
     * True for every other status, including `failed`, where pushing
     * again is exactly the recovery path.
     */
    /**
     * Offloaded attachments are offered a push only when a cleanup kept
     * local files because they had no verified bucket copy: pushing then
     * adds just those files (plan/07-OPEN-QUESTIONS.md #60, #64).
     */
    public function canBePushed(): bool
    {
        if ($this->status === 'offloaded') {
            return $this->lastErrorCode === 'local_delete_failed';
        }

        return $this->status !== 'missing';
    }
}
