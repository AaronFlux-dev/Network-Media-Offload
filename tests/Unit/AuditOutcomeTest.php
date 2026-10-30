<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Services\AttachmentAuditor as A;
use NetworkMediaOffload\Services\BackupRestoreService;
use PHPUnit\Framework\TestCase;

/**
 * How one attachment ends up from what the audit found for each of its
 * files (plan/12-STAGING-AND-DISASTER-RECOVERY.md A2), and the restore
 * point floor after the backup bucket loses its history (A5).
 */
final class AuditOutcomeTest extends TestCase
{
    public function test_every_file_fine_or_recovered_is_ok(): void
    {
        $this->assertSame(A::OUTCOME_OK, A::outcome([A::FILE_OK, A::FILE_RECOVERED]));
    }

    public function test_a_different_file_anywhere_wins_so_nothing_is_overwritten(): void
    {
        $this->assertSame(A::OUTCOME_DIFFERENT, A::outcome([A::FILE_RECOVERED, A::FILE_DIFFERENT]));
        $this->assertSame(A::OUTCOME_DIFFERENT, A::outcome([A::FILE_LOST, A::FILE_DIFFERENT]));
    }

    public function test_a_file_no_copy_could_supply_is_lost(): void
    {
        $this->assertSame(A::OUTCOME_LOST, A::outcome([A::FILE_OK, A::FILE_LOST]));
    }

    public function test_only_a_lost_original_offers_removing_the_attachment(): void
    {
        $files = [$this->file(1, 'original'), $this->file(2, 'thumbnail')];

        $this->assertSame(A::REASON_SIZES_LOST, A::lostReason($files, [1 => A::FILE_OK, 2 => A::FILE_LOST]));
        $this->assertSame(A::REASON_NOT_FOUND, A::lostReason($files, [1 => A::FILE_LOST, 2 => A::FILE_OK]));
    }

    public function test_restore_points_start_after_a_backup_history_reset(): void
    {
        $this->assertSame('2026-10-01', BackupRestoreService::restorableFrom('2026-10-01', null));
        $this->assertSame('2026-10-01', BackupRestoreService::restorableFrom('2026-10-01', '2026-09-20 10:00:00'));
        $this->assertSame('2026-10-12 08:30:00', BackupRestoreService::restorableFrom('2026-10-01', '2026-10-12 08:30:00'));
    }

    private function file(int $id, string $role): MediaObjectFile
    {
        return new MediaObjectFile(
            id: $id,
            mediaObjectId: 9,
            revision: 1,
            relativeLocalPath: '2026/09/photo-' . $id . '.jpg',
            objectKey: 'sites/7/uploads/2026/09/photo-' . $id . '.jpg',
            bucketName: 'live-bucket',
            deliveryDomain: null,
            fileRole: $role,
            mimeType: 'image/jpeg',
            expectedSize: 1,
            remoteSize: 1,
            etag: 'abc',
            checksum: 'abc',
            status: 'verified'
        );
    }
}
