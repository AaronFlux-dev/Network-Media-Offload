<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read model for one network_media_jobs row. See
 * plan/01-ARCHITECTURE-AND-DATA.md §3.
 */
final class MediaJob
{
    public function __construct(
        public readonly int $id,
        public readonly string $jobType,
        public readonly int $blogId,
        public readonly int $mediaObjectId,
        public readonly int $revision,
        public readonly string $status,
        public readonly int $attempts,
        public readonly ?string $lastErrorCode = null,
        public readonly ?string $lastErrorMessage = null
    ) {
    }
}
