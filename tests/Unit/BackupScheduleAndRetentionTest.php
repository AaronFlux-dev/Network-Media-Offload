<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Admin\QueueHealthNotice;
use NetworkMediaOffload\Services\BackupSweepService;
use PHPUnit\Framework\TestCase;

final class BackupScheduleAndRetentionTest extends TestCase
{
    public function test_no_schedule_is_never_due(): void
    {
        $this->assertFalse(BackupSweepService::isScheduleDue(null, 23, false));
    }

    public function test_schedule_is_due_from_its_hour_onward_once_a_day(): void
    {
        $this->assertFalse(BackupSweepService::isScheduleDue(3, 2, false));
        $this->assertTrue(BackupSweepService::isScheduleDue(3, 3, false));
        $this->assertTrue(BackupSweepService::isScheduleDue(3, 17, false));
        $this->assertFalse(BackupSweepService::isScheduleDue(3, 17, true));
    }

    public function test_midnight_is_a_real_schedule_not_no_schedule(): void
    {
        $this->assertTrue(BackupSweepService::isScheduleDue(0, 0, false));
    }

    public function test_retention_start_counts_back_whole_days(): void
    {
        $this->assertSame('2026-09-28', BackupSweepService::retentionStart('2026-10-28', 30));
        $this->assertSame('2026-02-28', BackupSweepService::retentionStart('2026-03-01', 1));
    }

    public function test_retention_of_zero_is_treated_as_one_day(): void
    {
        $this->assertSame('2026-10-27', BackupSweepService::retentionStart('2026-10-28', 0));
    }

    public function test_only_dated_folders_older_than_retention_start_expire(): void
    {
        $this->assertTrue(BackupSweepService::isExpiredArchiveFolder('2026-09-27', '2026-09-28'));
        $this->assertFalse(BackupSweepService::isExpiredArchiveFolder('2026-09-28', '2026-09-28'));
        $this->assertFalse(BackupSweepService::isExpiredArchiveFolder('2026-10-01', '2026-09-28'));
    }

    public function test_folders_that_are_not_dates_are_never_expired(): void
    {
        $this->assertFalse(BackupSweepService::isExpiredArchiveFolder('', '2026-09-28'));
        $this->assertFalse(BackupSweepService::isExpiredArchiveFolder('important', '2026-09-28'));
        $this->assertFalse(BackupSweepService::isExpiredArchiveFolder('2026-9-1', '2026-09-28'));
    }

    public function test_backup_is_overdue_a_day_and_a_bit_after_the_last_finished_run(): void
    {
        $this->assertFalse(QueueHealthNotice::isBackupOverdue('2026-10-27 03:10:00', null, '2026-10-28 05:00:00', 26));
        $this->assertTrue(QueueHealthNotice::isBackupOverdue('2026-10-27 03:10:00', null, '2026-10-28 05:11:00', 26));
    }

    public function test_never_run_backup_is_measured_from_when_settings_were_saved(): void
    {
        $this->assertFalse(QueueHealthNotice::isBackupOverdue(null, '2026-10-28 01:00:00', '2026-10-28 05:00:00', 26));
        $this->assertTrue(QueueHealthNotice::isBackupOverdue(null, '2026-10-26 01:00:00', '2026-10-28 05:00:00', 26));
        $this->assertFalse(QueueHealthNotice::isBackupOverdue(null, null, '2026-10-28 05:00:00', 26));
    }
}
