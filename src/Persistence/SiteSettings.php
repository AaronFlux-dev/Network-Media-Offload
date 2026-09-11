<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

final class SiteSettings
{
    public function __construct(
        public readonly int $blogId,
        public readonly string $dedicatedBucketName = '',
        public readonly ?string $dedicatedDeliveryDomain = null,
        public readonly string $retentionPolicy = 'keep_permanently',
        public readonly bool $enabled = true,
        public readonly bool $rewriteEmbeddedUploadUrls = true
    ) {
    }
}
