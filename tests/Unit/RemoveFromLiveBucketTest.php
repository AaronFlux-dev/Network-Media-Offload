<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Services\DeleteRemoteFilesService;
use NetworkMediaOffload\Storage\SpacesClient;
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

    public function test_without_backup_only_this_rows_own_file_is_deleted(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $calls = [];
        $handler = new MockHandler();

        // File 1: the object is this row's file, so it's deleted.
        $handler->append(function (CommandInterface $command) use (&$calls) {
            $calls[] = $command->getName() . ' ' . $command['Key'];

            return new Result(['ETag' => '"abc"', 'ContentLength' => 1]);
        });
        $handler->append(function (CommandInterface $command) use (&$calls) {
            $calls[] = $command->getName() . ' ' . $command['Key'];

            return new Result([]);
        });
        // File 2: a different file is at the key now, so it's left alone.
        $handler->append(function (CommandInterface $command) use (&$calls) {
            $calls[] = $command->getName() . ' ' . $command['Key'];

            return new Result(['ETag' => '"someone-else"', 'ContentLength' => 1]);
        });

        $service = new DeleteRemoteFilesService(
            clientFactory: static fn (NetworkSettings $settings, string $bucket) => new SpacesClient(
                'https://nyc3.digitaloceanspaces.com',
                'nyc3',
                'key',
                'secret',
                $bucket,
                ['handler' => $handler]
            )
        );

        $failures = $service->removeFromLiveBucket(new NetworkSettings(region: 'nyc3'), [$this->file(1), $this->file(2)]);

        $this->assertSame(0, $failures);
        $this->assertSame([
            'HeadObject sites/7/uploads/2026/09/photo-1.jpg',
            'DeleteObject sites/7/uploads/2026/09/photo-1.jpg',
            'HeadObject sites/7/uploads/2026/09/photo-2.jpg',
        ], $calls);
        // Both rows are retired: neither file of theirs is left to remove.
        $this->assertSame(['deleted', 'deleted'], array_map(static fn (array $update) => $update['data']['status'], $wpdb->updates));
    }

    public function test_without_backup_a_key_another_verified_row_uses_is_never_deleted(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        // hasOtherLiveRowForKey(): a newer attachment owns this key now.
        $wpdb->varResults = [1];
        $handler = new MockHandler();

        $failures = $this->serviceWith($handler)->removeFromLiveBucket(new NetworkSettings(region: 'nyc3'), [$this->file(1)]);

        $this->assertSame(0, $failures);
        // No HEAD and no DELETE: the queue of mocked responses is untouched.
        $this->assertSame(0, $handler->count());
        $this->assertSame(['deleted'], array_map(static fn (array $update) => $update['data']['status'], $wpdb->updates));
    }

    public function test_without_backup_a_404_only_counts_as_gone_once_the_bucket_is_confirmed(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $calls = [];
        $handler = new MockHandler();
        $notFound = static function (CommandInterface $command) use (&$calls) {
            $calls[] = $command->getName();

            return new \Aws\S3\Exception\S3Exception('Not Found', $command, ['response' => new \GuzzleHttp\Psr7\Response(404)]);
        };

        // Bucket missing: a HEAD 404 then HeadBucket 404. Nothing retired.
        $handler->append($notFound, $notFound);
        $service = $this->serviceWith($handler);

        $this->assertSame(1, $service->removeFromLiveBucket(new NetworkSettings(region: 'nyc3'), [$this->file(1)]));
        $this->assertSame(['HeadObject', 'HeadBucket'], $calls);
        $this->assertSame([], $wpdb->updates);

        // Bucket there, file gone: retired without a delete.
        $calls = [];
        $handler->append($notFound, static function (CommandInterface $command) use (&$calls) {
            $calls[] = $command->getName();

            return new Result([]);
        });

        $this->assertSame(0, $this->serviceWith($handler)->removeFromLiveBucket(new NetworkSettings(region: 'nyc3'), [$this->file(1)]));
        $this->assertSame(['HeadObject', 'HeadBucket'], $calls);
        $this->assertSame(['deleted'], array_map(static fn (array $update) => $update['data']['status'], $wpdb->updates));
    }

    private function serviceWith(MockHandler $handler): DeleteRemoteFilesService
    {
        return new DeleteRemoteFilesService(
            clientFactory: static fn (NetworkSettings $settings, string $bucket) => new SpacesClient(
                'https://nyc3.digitaloceanspaces.com',
                'nyc3',
                'key',
                'secret',
                $bucket,
                ['handler' => $handler]
            )
        );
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
