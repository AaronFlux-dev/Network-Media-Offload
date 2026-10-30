<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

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
        $this->assertSame(A::OUTCOME_OK, A::outcome([A::FILE_OK, A::FILE_RECOVERED], false));
    }

    public function test_a_different_file_anywhere_wins_so_nothing_is_overwritten_by_a_re_push(): void
    {
        $this->assertSame(A::OUTCOME_DIFFERENT, A::outcome([A::FILE_LOCAL_ONLY, A::FILE_DIFFERENT], true));
        $this->assertSame(A::OUTCOME_DIFFERENT, A::outcome([A::FILE_LOST, A::FILE_DIFFERENT], false));
    }

    public function test_a_gap_with_the_original_on_disk_is_re_pushed(): void
    {
        $this->assertSame(A::OUTCOME_REPUSH, A::outcome([A::FILE_OK, A::FILE_LOCAL_ONLY], true));
        $this->assertSame(A::OUTCOME_REPUSH, A::outcome([A::FILE_LOST, A::FILE_OK], true));
    }

    public function test_a_gap_without_the_original_on_disk_is_lost(): void
    {
        $this->assertSame(A::OUTCOME_LOST, A::outcome([A::FILE_OK, A::FILE_LOST], false));
        // A derivative still on disk can't be pushed without its original.
        $this->assertSame(A::OUTCOME_LOST, A::outcome([A::FILE_LOCAL_ONLY], false));
    }

    public function test_restore_points_start_after_a_backup_history_reset(): void
    {
        $this->assertSame('2026-10-01', BackupRestoreService::restorableFrom('2026-10-01', null));
        $this->assertSame('2026-10-01', BackupRestoreService::restorableFrom('2026-10-01', '2026-09-20 10:00:00'));
        $this->assertSame('2026-10-12 08:30:00', BackupRestoreService::restorableFrom('2026-10-01', '2026-10-12 08:30:00'));
    }
}
