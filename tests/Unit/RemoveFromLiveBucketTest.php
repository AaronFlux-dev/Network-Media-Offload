<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Services\DeleteRemoteFilesService;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The one place a file leaves the live bucket. With backup configured it
 * must never touch the bucket at all — only mark files `obsolete` for
 * the sweep to archive first.
 */
final class RemoveFromLiveBucketTest extends TestCase
{
    public function test_with_backup_configured_files_are_only_marked_obsolete(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        // Empty credentials: if this path tried a real bucket call, the
        // SDK would fail and count failures instead of returning 0.
        $settings = new NetworkSettings(region: 'nyc3', backupBucketName: 'backup-bucket');

        $failures = (new DeleteRemoteFilesService())->removeFromLiveBucket($settings, [$this->file(1), $this->file(2)]);

        $this->assertSame(0, $failures);
        $this->assertSame([1, 2], array_map(static fn (array $update) => $update['where']['id'], $wpdb->updates));

        foreach ($wpdb->updates as $update) {
            $this->assertSame('obsolete', $update['data']['status']);
        }
    }

    public function test_without_backup_a_file_with_no_bucket_name_counts_as_a_failure_and_is_not_marked(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        $failures = (new DeleteRemoteFilesService())->removeFromLiveBucket(new NetworkSettings(), [$this->file(1, bucketName: '')]);

        $this->assertSame(1, $failures);
        $this->assertSame([], $wpdb->updates);
    }

    private function file(int $id, string $bucketName = 'live-bucket'): MediaObjectFile
    {
        return new MediaObjectFile(
            id: $id,
            mediaObjectId: 9,
            revision: 1,
            relativeLocalPath: '2026/09/photo-' . $id . '.jpg',
            objectKey: 'sites/7/uploads/2026/09/photo-' . $id . '.jpg',
            bucketName: $bucketName,
            deliveryDomain: null,
            fileRole: 'original',
            mimeType: 'image/jpeg',
            expectedSize: 1,
            remoteSize: 1,
            etag: 'abc',
            checksum: 'abc',
            status: 'verified'
        );
    }
}
