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
        public readonly ?string $sharedDeliveryDomain = null,
        public readonly bool $deleteRemoteOnAttachmentDelete = false,
        public readonly bool $removeDataOnUninstall = false,
        public readonly string $backupBucketName = '',
        public readonly int $backupRetentionDays = self::DEFAULT_BACKUP_RETENTION_DAYS,
        public readonly ?int $backupScheduledHour = null,
        public readonly ?string $updatedAt = null,
        // The install allowed to change this network's buckets (Phase 8):
        // a copy of this database elsewhere carries it but computes a
        // different fingerprint of its own. Empty until claimed.
        public readonly string $ownerFingerprint = ''
    ) {
    }

    public const DEFAULT_BACKUP_RETENTION_DAYS = 30;

    public function hasCredentials(): bool
    {
        return $this->accessKey !== '' && $this->secretKey !== '';
    }

    /**
     * Backup is on when a backup bucket is named — no separate toggle,
     * same as every other "is this set up" check here. See
     * plan/07-OPEN-QUESTIONS.md #53.
     */
    public function hasBackup(): bool
    {
        return $this->backupBucketName !== '';
    }

    public function bucketNameForSite(SiteSettings $siteSettings): string
    {
        return $this->bucketMode === 'dedicated'
            ? $siteSettings->dedicatedBucketName
            : $this->sharedBucketName;
    }

    public function hasBucketForSite(SiteSettings $siteSettings): bool
    {
        return $this->bucketNameForSite($siteSettings) !== '';
    }
}
