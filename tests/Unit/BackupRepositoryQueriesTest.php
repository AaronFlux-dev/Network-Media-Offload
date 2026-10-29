<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Services\TestConnectionService;
use NetworkMediaOffload\Support\NamedLock;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The SQL behind backup and restore. The boundary conditions here decide
 * which files a restore removes and which it brings back, so they're
 * asserted on the actual query text, not just on helper arithmetic.
 */
final class BackupRepositoryQueriesTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    public function test_remove_half_is_live_files_created_strictly_after_the_restore_point(): void
    {
        (new MediaObjectFileRepository())->findAddedSince('site-bucket', '2026-09-05 08:30:00', 0, 25);

        $sql = $this->wpdb->selects[0];
        $this->assertStringContainsString("bucket_name = 'site-bucket'", $sql);
        $this->assertStringContainsString("status IN ('verified', 'obsolete')", $sql);
        $this->assertStringContainsString("created_at > '2026-09-05 08:30:00'", $sql);
    }

    public function test_bring_back_half_is_files_live_at_the_restore_point_and_archived_after_it(): void
    {
        (new MediaObjectFileRepository())->findRemovedSince('site-bucket', '2026-09-05 08:30:00', 0, 25);

        $sql = $this->wpdb->selects[0];
        $this->assertStringContainsString("status = 'deleted'", $sql);
        $this->assertStringContainsString('archived_at IS NOT NULL', $sql);
        $this->assertStringContainsString("created_at <= '2026-09-05 08:30:00'", $sql);
        $this->assertStringContainsString("archived_at > '2026-09-05 08:30:00'", $sql);
    }

    public function test_the_counts_a_restore_previews_use_the_same_conditions_as_the_batches(): void
    {
        $repo = new MediaObjectFileRepository();
        $repo->findAddedSince('b', '2026-09-05 08:30:00', 0, 25);
        $repo->countAddedSince('b', '2026-09-05 08:30:00');
        $repo->findRemovedSince('b', '2026-09-05 08:30:00', 0, 25);
        $repo->countRemovedSince('b', '2026-09-05 08:30:00');

        foreach ([[0, 1], [2, 3]] as [$batch, $count]) {
            preg_match('/WHERE (.*?) AND bucket_name <>/s', $this->wpdb->selects[$batch], $batchCondition);
            preg_match('/WHERE (.*)$/s', $this->wpdb->selects[$count], $countCondition);

            $this->assertSame($batchCondition[1], $countCondition[1]);
        }
    }

    public function test_batches_page_by_id_and_never_use_the_backup_bucket_as_a_source(): void
    {
        (new MediaObjectFileRepository())->findObsoleteForBackup('backup-bucket', 120, 25);

        $sql = $this->wpdb->selects[0];
        $this->assertStringContainsString("bucket_name <> 'backup-bucket'", $sql);
        $this->assertStringContainsString('id > 120', $sql);
        $this->assertStringContainsString('ORDER BY id LIMIT 25', $sql);
    }

    public function test_a_row_going_back_to_verified_forgets_its_old_backup_records(): void
    {
        (new MediaObjectFileRepository())->markVerified(42, 10, 'etag', 'sum');

        $data = $this->wpdb->updates[0]['data'];
        $this->assertSame('verified', $data['status']);
        $this->assertArrayHasKey('archived_at', $data);
        $this->assertNull($data['archived_at']);
        $this->assertArrayHasKey('backed_up_at', $data);
        $this->assertNull($data['backed_up_at']);
    }

    public function test_mark_archived_reports_a_failed_write(): void
    {
        $repo = new MediaObjectFileRepository();

        $this->assertTrue($repo->markArchived(1, '2026-09-10 00:00:00'));

        $this->wpdb->updateReturn = false;
        $this->assertFalse($repo->markArchived(1, '2026-09-10 00:00:00'));

        $this->wpdb->updateReturn = 0;
        $this->assertFalse($repo->markArchived(1, '2026-09-10 00:00:00'));
    }

    public function test_shared_key_lookup_only_counts_other_verified_rows(): void
    {
        $this->wpdb->varResults = [1];

        $this->assertTrue((new MediaObjectFileRepository())->hasOtherLiveRowForKey('b', 'uploads/a.jpg', 42));

        $sql = $this->wpdb->selects[0];
        $this->assertStringContainsString("bucket_name = 'b' AND object_key = 'uploads/a.jpg' AND status = 'verified' AND id <> 42", $sql);
        $this->assertFalse((new MediaObjectFileRepository())->hasOtherLiveRowForKey('b', 'uploads/a.jpg', 42));
    }

    public function test_changing_the_backup_bucket_clears_only_mirrored_markers(): void
    {
        (new MediaObjectFileRepository())->clearBackedUp();

        $this->assertStringContainsString('SET backed_up_at = NULL', $this->wpdb->queries[0]);
        $this->assertStringNotContainsString('archived_at', $this->wpdb->queries[0]);
    }

    public function test_lock_is_taken_only_when_mysql_grants_it(): void
    {
        $this->wpdb->varResults = [1, 0];

        $this->assertTrue(NamedLock::acquire('backup_sweep'));
        $this->assertFalse(NamedLock::acquire('backup_sweep'));
    }

    public function test_lock_names_are_scoped_to_the_install_and_fit_mysqls_limit(): void
    {
        NamedLock::acquire('backup_sweep');
        $this->wpdb->base_prefix = 'other_';
        NamedLock::acquire('backup_sweep');

        preg_match("/GET_LOCK\\('([^']+)'/", $this->wpdb->selects[0], $first);
        preg_match("/GET_LOCK\\('([^']+)'/", $this->wpdb->selects[1], $second);

        $this->assertNotSame($first[1], $second[1]);
        $this->assertLessThanOrEqual(64, strlen($first[1]));
    }

    public function test_a_backup_bucket_that_is_also_live_is_refused_with_a_reason(): void
    {
        $message = TestConnectionService::liveBucketConflictMessage('site-bucket', ['shared', 'site-bucket']);

        $this->assertStringContainsString('"site-bucket" is also used for live files', (string) $message);
        $this->assertNull(TestConnectionService::liveBucketConflictMessage('backup-bucket', ['shared', 'site-bucket']));
        $this->assertNull(TestConnectionService::liveBucketConflictMessage('', ['shared', '']));
    }
}
