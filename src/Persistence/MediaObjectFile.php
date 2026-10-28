<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read model for one network_media_object_files row — one per
 * physical file (original or a derivative). See
 * plan/01-ARCHITECTURE-AND-DATA.md §3.
 */
final class MediaObjectFile
{
    public function __construct(
        public readonly int $id,
        public readonly int $mediaObjectId,
        public readonly int $revision,
        public readonly string $relativeLocalPath,
        public readonly string $objectKey,
        public readonly string $bucketName,
        public readonly ?string $deliveryDomain,
        public readonly string $fileRole,
        public readonly string $mimeType,
        public readonly ?int $expectedSize,
        public readonly ?int $remoteSize,
        public readonly ?string $etag,
        public readonly ?string $checksum,
        public readonly string $status,
        public readonly ?string $verifiedAt = null,
        public readonly ?string $backedUpAt = null,
        public readonly ?string $archivedAt = null,
        public readonly ?string $createdAt = null
    ) {
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }
}
