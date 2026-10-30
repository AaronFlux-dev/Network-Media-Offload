<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * This database's view of one bucket's ownership marker. A bucket with
 * no row yet reads as sequence 0 with nothing recorded. See
 * `Schema::bucketStateSql()`.
 */
final class BucketState
{
    public function __construct(
        public readonly string $bucketName,
        public readonly int $sequence = 0,
        public readonly ?string $behindSince = null,
        public readonly ?string $auditStartedAt = null,
        public readonly ?string $conflictLabel = null,
        public readonly ?string $markerWrittenAt = null,
        public readonly ?string $markerLostAt = null,
        public readonly ?string $checkedAt = null
    ) {
    }
}
