<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\BackupRunRepository;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\BucketOwnership;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WordPress's own cron only runs on a real site visit, so a
 * genuinely low-traffic network could leave queued jobs sitting
 * untouched with nothing visibly wrong. This doesn't fix that — it
 * makes sure the condition is never silently invisible. See
 * plan/07-OPEN-QUESTIONS.md #22 and plan/05-ADMIN-UI.md §6.
 *
 * Phase 7's scheduled backup depends on the same cron, so the same
 * notice also covers a schedule that hasn't produced a finished backup
 * in over a day (plan/07-OPEN-QUESTIONS.md #53).
 */
final class QueueHealthNotice
{
    private const DEFAULT_STALE_MINUTES = 30;
    // A day plus a couple of hours' slack for cron arriving late.
    private const BACKUP_OVERDUE_HOURS = 26;
    private const HISTORY_RESET_NOTICE_DAYS = 7;

    public function __construct(
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BackupRunRepository $backupRuns = new BackupRunRepository()
    ) {
    }

    public function register(): void
    {
        add_action('network_admin_notices', [$this, 'render']);
        add_action('admin_notices', [$this, 'render']);
    }

    public function render(): void
    {
        if (! current_user_can('manage_network_options')) {
            return;
        }

        // A copy (or a network not claimed yet) isn't meant to run the
        // queue or backups; its own ownership notice says so instead
        // (plan/12-STAGING-AND-DISASTER-RECOVERY.md E17).
        if (BucketOwnership::instance()->installState() !== BucketOwnership::OWNER) {
            return;
        }

        $this->renderBackupOverdue();

        $staleMinutes = (int) apply_filters('network_media_offload_stale_queue_minutes', self::DEFAULT_STALE_MINUTES);
        $staleCount = $this->jobs->countStalePending($staleMinutes);

        if ($staleCount === 0) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: number of files stuck waiting, 2: minutes threshold */
                __(
                    'Network Media Offload: %1$d file(s) have been waiting more than %2$d minutes to be pushed to the bucket. This usually means the network isn\'t getting enough site visits to reliably trigger WordPress\'s background tasks. For reliable automatic pushing regardless of traffic, point a real server-level cron job at wp-cron.php on a fixed schedule (and set DISABLE_WP_CRON to true in wp-config.php) instead of relying on visits.',
                    'network-media-offload'
                ),
                $staleCount,
                $staleMinutes
            ))
        );
    }

    private function renderBackupOverdue(): void
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup()) {
            return;
        }

        $resetAt = BackupSweepService::backupHistoryResetAt($settings->backupBucketName);

        if ($resetAt !== null && strtotime(current_time('mysql')) - strtotime($resetAt) < self::HISTORY_RESET_NOTICE_DAYS * DAY_IN_SECONDS) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %s: date and time */
                    __(
                        'Network Media Offload: the backup bucket\'s history was reset on %s (it was changed, or it no longer held files it held before). Every file is being copied into it again, and restore points from before then are no longer offered because the archive copies they need are gone.',
                        'network-media-offload'
                    ),
                    $resetAt
                ))
            );
        }

        $latest = $this->backupRuns->latestFinished();

        // A backup that finishes but copies nothing (wrong bucket name, a
        // bucket in another region, a missing permission) would
        // otherwise look exactly like a working one.
        if ($latest !== null && $latest->filesFailed > 0) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: 1: date and time, 2: number of files */
                    __(
                        'Network Media Offload: the last backup (finished %1$s) could not copy %2$d file(s). They are still safe in the live bucket and will be retried on the next backup. If this keeps happening, use Test Connection on the network settings screen to check the backup bucket.',
                        'network-media-offload'
                    ),
                    (string) $latest->completedAt,
                    $latest->filesFailed
                ))
            );
        }

        if ($settings->backupScheduledHour === null) {
            return;
        }

        $overdue = self::isBackupOverdue(
            $latest?->completedAt,
            $settings->updatedAt,
            current_time('mysql'),
            self::BACKUP_OVERDUE_HOURS
        );

        if (! $overdue) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: %d: hours */
                __(
                    'Network Media Offload: no scheduled backup has finished in the last %d hours. Scheduled backups run on WordPress\'s background tasks, which only fire on site visits. For a reliable schedule, point a real server-level cron job at wp-cron.php.',
                    'network-media-offload'
                ),
                self::BACKUP_OVERDUE_HOURS
            ))
        );
    }

    /**
     * Measured from the last finished backup, or — if there has never
     * been one — from when the settings were last saved, so turning
     * backup on doesn't raise a warning before the first run was even
     * due.
     */
    public static function isBackupOverdue(?string $lastCompletedAt, ?string $settingsSavedAt, string $now, int $overdueHours): bool
    {
        $since = $lastCompletedAt ?? $settingsSavedAt;

        if ($since === null) {
            return false;
        }

        return strtotime($now) - strtotime($since) > $overdueHours * HOUR_IN_SECONDS;
    }
}
