<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read model for the single network_media_network_settings row.
 * accessKey/secretKey are already decrypted — callers never see the
 * encrypted-at-rest form.
 */
final class NetworkSettings
{
    public function __construct(
        public readonly string $region = '',
        public readonly string $accessKey = '',
        public readonly string $secretKey = '',
        public readonly string $bucketMode = 'shared',
        public readonly string $sharedBucketName = '',
        public readonly string $sharedPrefixPattern = 'sites/{blog_id}/uploads/{year}/{month}/{filename}',
        public readonly string $dedicatedPrefixPattern = 'uploads/{year}/{month}/{filename}',
        public readonly ?string $sharedDeliveryDomain = null,
        public readonly bool $deleteRemoteOnAttachmentDelete = false,
        public readonly bool $removeDataOnUninstall = false,
        public readonly ?string $updatedAt = null
    ) {
    }

    public function hasCredentials(): bool
    {
        return $this->accessKey !== '' && $this->secretKey !== '';
    }
}
