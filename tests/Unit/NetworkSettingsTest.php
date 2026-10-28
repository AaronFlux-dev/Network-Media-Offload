<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\SiteSettings;
use PHPUnit\Framework\TestCase;

final class NetworkSettingsTest extends TestCase
{
    public function test_shared_mode_uses_shared_bucket_for_every_site(): void
    {
        $settings = new NetworkSettings(bucketMode: 'shared', sharedBucketName: 'shared-bucket');
        $site = new SiteSettings(blogId: 7);

        $this->assertSame('shared-bucket', $settings->bucketNameForSite($site));
        $this->assertTrue($settings->hasBucketForSite($site));
    }

    public function test_backup_is_on_only_when_a_backup_bucket_is_named(): void
    {
        $this->assertFalse((new NetworkSettings())->hasBackup());
        $this->assertTrue((new NetworkSettings(backupBucketName: 'backup-bucket'))->hasBackup());
        $this->assertSame(30, (new NetworkSettings())->backupRetentionDays);
        $this->assertNull((new NetworkSettings())->backupScheduledHour);
    }

    public function test_dedicated_mode_requires_current_site_bucket(): void
    {
        $settings = new NetworkSettings(bucketMode: 'dedicated', sharedBucketName: 'shared-bucket');

        $this->assertSame('', $settings->bucketNameForSite(new SiteSettings(blogId: 7)));
        $this->assertFalse($settings->hasBucketForSite(new SiteSettings(blogId: 7)));
        $this->assertSame(
            'site-bucket',
            $settings->bucketNameForSite(new SiteSettings(blogId: 7, dedicatedBucketName: 'site-bucket'))
        );
        $this->assertTrue($settings->hasBucketForSite(new SiteSettings(blogId: 7, dedicatedBucketName: 'site-bucket')));
    }
}
