<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read model for one network_media_backup_runs row — one backup sweep,
 * scheduled or manual. See plan/01-ARCHITECTURE-AND-DATA.md §6.
 */
final class BackupRun
{
    public function __construct(
        public readonly int $id,
        public readonly string $startedAt,
        public readonly ?string $completedAt,
        public readonly string $triggeredBy,
        public readonly string $name,
        public readonly ?string $note,
        public readonly int $filesMirrored,
        public readonly int $filesArchived,
        public readonly int $filesFailed,
        public readonly string $status
    ) {
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }
}
