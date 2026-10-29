<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Services\BackupFileCopier;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The copier's bucket calls are checked against the AWS SDK's own
 * MockHandler: which calls happen, in what order, and what gets recorded
 * on the row — above all, that a live file is never deleted unless its
 * archive copy was confirmed first (Safety Rule 3).
 */
final class BackupFileCopierTest extends TestCase
{
    private const MD5 = '0cc175b9c0f1b6a831c399e269772661';

    private FakeWpdb $wpdb;

    /** @var array<int, array<string, mixed>> every SDK command sent, in order */
    private array $calls = [];

    private MockHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->calls = [];
        $this->handler = new MockHandler();
    }

    public function test_archive_copies_then_deletes_live_then_marks_deleted(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);

        $this->assertTrue($this->copier()->archive($this->settings(), $this->file()));

        $this->assertSame([
            'CopyObject backup-bucket live-bucket/archive/2026-09-10/42/sites/7/uploads/2026/09/photo.jpg from live-bucket',
            'DeleteObject live-bucket sites/7/uploads/2026/09/photo.jpg',
        ], $this->normalizedCalls());
        $this->assertSame(['archived_at' => '2026-09-10 00:00:00'], $this->dataOfUpdate(0, ['archived_at']));
        $this->assertSame(['status' => 'deleted'], $this->dataOfUpdate(1, ['status']));
    }

    public function test_archive_key_is_namespaced_by_source_bucket_date_and_row(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);

        $this->copier()->archive($this->settings(), $this->file());

        $this->assertSame('live-bucket/archive/2026-09-10/42/sites/7/uploads/2026/09/photo.jpg', $this->calls[0]['Key']);
        $this->assertSame('private', $this->calls[0]['ACL']);
    }

    public function test_two_rows_sharing_a_key_archive_to_different_keys_on_the_same_day(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);

        $copier = $this->copier();
        $copier->archive($this->settings(), $this->file());
        $copier->archive($this->settings(), $this->file(id: 77));

        $this->assertNotSame($this->calls[0]['Key'], $this->calls[2]['Key']);
        $this->assertStringContainsString('/42/', $this->calls[0]['Key']);
        $this->assertStringContainsString('/77/', $this->calls[2]['Key']);
    }

    public function test_archive_does_not_delete_when_the_archive_record_cannot_be_written(): void
    {
        $this->wpdb->updateReturn = false;
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);

        $this->assertFalse($this->copier()->archive($this->settings(), $this->file()));

        // Copy only: no DeleteObject, because a restore could never find
        // an archive copy that isn't recorded.
        $this->assertSame(['CopyObject'], array_column($this->calls, '@name'));
    }

    public function test_stale_archived_at_with_a_missing_archive_object_archives_again_before_deleting(): void
    {
        // The row remembers an archive copy, but it's gone (pruned, or
        // the backup bucket was changed).
        $this->handler->append(fn (CommandInterface $command) => $this->notFound($command));
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);

        $this->assertTrue($this->copier()->archive($this->settings(), $this->file(archivedAt: '2026-08-01 12:00:00')));

        $this->assertSame(['HeadObject', 'CopyObject', 'DeleteObject'], array_column($this->calls, '@name'));
        $this->assertSame('live-bucket/archive/2026-09-10/42/sites/7/uploads/2026/09/photo.jpg', $this->calls[1]['Key']);
    }

    public function test_stale_archived_at_with_different_bytes_archives_again(): void
    {
        $this->respond(['ETag' => '"other-bytes"', 'ContentLength' => 3]);
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);

        $this->assertTrue($this->copier()->archive($this->settings(), $this->file(archivedAt: '2026-08-01 12:00:00')));

        $this->assertSame(['HeadObject', 'CopyObject', 'DeleteObject'], array_column($this->calls, '@name'));
    }

    public function test_archive_leaves_the_live_object_alone_when_another_live_row_owns_the_key(): void
    {
        $this->wpdb->varResults = [1];

        $this->assertTrue($this->copier()->archive($this->settings(), $this->file()));

        $this->assertSame([], $this->calls);
        $this->assertSame('deleted', $this->wpdb->updates[0]['data']['status']);
    }

    public function test_bring_back_leaves_a_key_alone_that_another_live_row_now_owns(): void
    {
        $this->wpdb->varResults = [1];

        $this->assertFalse($this->copier()->bringBack($this->settings(), $this->file(archivedAt: '2026-09-05 08:30:00')));

        $this->assertSame([], $this->calls);
        $this->assertSame([], $this->wpdb->updates);
    }

    public function test_archive_never_deletes_live_copy_when_copy_fails(): void
    {
        $this->handler->append(fn (CommandInterface $command) => $this->failWith($command));

        $this->assertFalse($this->copier()->archive($this->settings(), $this->file()));

        $this->assertCount(1, $this->calls);
        $this->assertSame([], $this->wpdb->updates);
    }

    public function test_archive_never_deletes_live_copy_when_copied_etag_does_not_match(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"different"']]);

        $this->assertFalse($this->copier()->archive($this->settings(), $this->file()));

        $this->assertCount(1, $this->calls);
        $this->assertSame([], $this->wpdb->updates);
    }

    public function test_archive_reuses_a_confirmed_copy_when_an_earlier_delete_failed(): void
    {
        // The recorded archive copy is checked, found intact, and reused
        // instead of copying a second time.
        $this->respond(['ETag' => '"' . self::MD5 . '"', 'ContentLength' => 1]);
        $this->respond([]);

        $this->assertTrue($this->copier()->archive($this->settings(), $this->file(archivedAt: '2026-09-09 12:00:00')));

        $this->assertSame([
            'HeadObject backup-bucket live-bucket/archive/2026-09-09/42/sites/7/uploads/2026/09/photo.jpg',
            'DeleteObject live-bucket sites/7/uploads/2026/09/photo.jpg',
        ], $this->normalizedCalls());
        $this->assertSame(['status' => 'deleted'], $this->dataOfUpdate(0, ['status']));
    }

    public function test_archive_leaves_row_obsolete_when_live_delete_fails(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->handler->append(fn (CommandInterface $command) => $this->failWith($command));

        $this->assertFalse($this->copier()->archive($this->settings(), $this->file()));

        // archived_at is recorded (the copy is real), status is not.
        $this->assertCount(1, $this->wpdb->updates);
        $this->assertArrayHasKey('archived_at', $this->wpdb->updates[0]['data']);
    }

    public function test_archive_removes_the_current_mirror_copy_once_archived(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);
        $this->respond([]);
        $this->respond([]);

        $this->copier()->archive($this->settings(), $this->file(backedUpAt: '2026-09-01 00:00:00'));

        $this->assertSame('DeleteObject backup-bucket live-bucket/current/sites/7/uploads/2026/09/photo.jpg', $this->normalizedCalls()[2]);
    }

    public function test_mirror_copies_into_current_and_records_backed_up_at(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);

        $this->assertTrue($this->copier()->mirror($this->settings(), $this->file()));

        $this->assertSame('live-bucket/current/sites/7/uploads/2026/09/photo.jpg', $this->calls[0]['Key']);
        $this->assertSame(['backed_up_at' => '2026-09-10 00:00:00'], $this->dataOfUpdate(0, ['backed_up_at']));
    }

    public function test_mirror_records_nothing_when_etag_does_not_match(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"different"']]);

        $this->assertFalse($this->copier()->mirror($this->settings(), $this->file()));
        $this->assertSame([], $this->wpdb->updates);
    }

    public function test_bring_back_copies_from_its_archive_folder_as_public_and_marks_restored(): void
    {
        $this->respond(['CopyObjectResult' => ['ETag' => '"' . self::MD5 . '"']]);

        $this->assertTrue($this->copier()->bringBack($this->settings(), $this->file(archivedAt: '2026-09-05 08:30:00')));

        $this->assertSame('CopyObject live-bucket sites/7/uploads/2026/09/photo.jpg from backup-bucket', $this->normalizedCalls()[0]);
        $this->assertSame('backup-bucket/' . rawurlencode('live-bucket/archive/2026-09-05/42/sites/7/uploads/2026/09/photo.jpg'), $this->calls[0]['CopySource']);
        $this->assertSame('public-read', $this->calls[0]['ACL']);
        $this->assertSame(
            ['status' => 'verified', 'archived_at' => null, 'backed_up_at' => null],
            $this->dataOfUpdate(0, ['status', 'archived_at', 'backed_up_at'])
        );
    }

    public function test_bring_back_refuses_a_row_with_no_archive_copy(): void
    {
        $this->assertFalse($this->copier()->bringBack($this->settings(), $this->file()));
        $this->assertSame([], $this->calls);
    }

    public function test_copy_matches_requires_both_etags_present_and_equal(): void
    {
        $this->assertTrue(BackupFileCopier::copyMatches(self::MD5, $this->file()));
        $this->assertFalse(BackupFileCopier::copyMatches('', $this->file()));
        $this->assertFalse(BackupFileCopier::copyMatches(self::MD5, $this->file(etag: null)));
        $this->assertFalse(BackupFileCopier::copyMatches('', $this->file(etag: '')));
    }

    private function copier(): BackupFileCopier
    {
        $handler = $this->handler;

        return new BackupFileCopier(
            new MediaObjectFileRepository(),
            static fn (NetworkSettings $settings, string $bucket) => new SpacesClient(
                'https://nyc3.digitaloceanspaces.com',
                'nyc3',
                'key',
                'secret',
                $bucket,
                ['handler' => $handler]
            )
        );
    }

    /**
     * @param array<string, mixed> $result
     */
    private function respond(array $result): void
    {
        $this->handler->append(function (CommandInterface $command) use ($result) {
            $this->calls[] = $command->toArray() + ['@name' => $command->getName()];

            return new Result($result);
        });
    }

    private function failWith(CommandInterface $command): S3Exception
    {
        $this->calls[] = $command->toArray() + ['@name' => $command->getName()];

        return new S3Exception('Simulated failure', $command);
    }

    private function notFound(CommandInterface $command): S3Exception
    {
        $this->calls[] = $command->toArray() + ['@name' => $command->getName()];

        return new S3Exception('Not found', $command, ['response' => new Response(404)]);
    }

    /**
     * @return array<int, string>
     */
    private function normalizedCalls(): array
    {
        return array_map(static function (array $call) {
            $line = $call['@name'] . ' ' . $call['Bucket'] . ' ' . $call['Key'];

            if (isset($call['CopySource'])) {
                $line .= ' from ' . strtok($call['CopySource'], '/');
            }

            return $line;
        }, $this->calls);
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    private function dataOfUpdate(int $index, array $keys): array
    {
        return array_intersect_key($this->wpdb->updates[$index]['data'], array_flip($keys));
    }

    private function settings(): NetworkSettings
    {
        return new NetworkSettings(region: 'nyc3', accessKey: 'key', secretKey: 'secret', backupBucketName: 'backup-bucket');
    }

    private function file(?string $archivedAt = null, ?string $backedUpAt = null, ?string $etag = self::MD5, int $id = 42): MediaObjectFile
    {
        return new MediaObjectFile(
            id: $id,
            mediaObjectId: 9,
            revision: 1,
            relativeLocalPath: '2026/09/photo.jpg',
            objectKey: 'sites/7/uploads/2026/09/photo.jpg',
            bucketName: 'live-bucket',
            deliveryDomain: null,
            fileRole: 'original',
            mimeType: 'image/jpeg',
            expectedSize: 1,
            remoteSize: 1,
            etag: $etag,
            checksum: $etag,
            status: 'obsolete',
            backedUpAt: $backedUpAt,
            archivedAt: $archivedAt
        );
    }
}
