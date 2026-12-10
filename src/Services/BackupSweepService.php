<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\BackupRun;
use NetworkMediaOffload\Persistence\BackupRunRepository;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\NamedLock;
use NetworkMediaOffload\Support\ObjectKeyGenerator;
use NetworkMediaOffload\Support\RunState;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Phase 7's backup sweep: one trigger (the scheduled hour, or "Back up
 * now") for everything. Each tick archives-then-deletes `obsolete` files
 * first, then mirrors verified files that have no backup yet, and once
 * neither is left, prunes expired archive folders and closes the run.
 * Same start/tick/stop shape as `QueueDrainService`: no job rows, no
 * admin-selected list, just the same queries run until nothing matches.
 * See plan/04-UPLOAD-AND-QUEUE-FLOW.md §8 and plan/07-OPEN-QUESTIONS.md
 * #53.
 *
 * The run lives in `network_media_backup_runs`, not in the popup, so
 * "Stop" only stops watching — the cron hook keeps working any run that
 * is still active until it finishes, whoever started it.
 */
final class BackupSweepService
{
    private const BATCH_SIZE = 25;
    private const CRON_TIME_BUDGET_SECONDS = 20;
    private const CURSOR_STATE_PREFIX = 'network_media_offload_backup_cursor_';
    private const LOCK_NAME = 'backup_sweep';
    private const HISTORY_RESET_OPTION = 'network_media_offload_backup_history_reset_at';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BackupRunRepository $runs = new BackupRunRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly BackupFileCopier $copier = new BackupFileCopier(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    /**
     * Starts a manual run, or re-attaches to one already in progress
     * rather than starting a second.
     *
     * @return array{run_id: int, mirrored: int, archived: int, failed: int, done: bool, busy: bool}|string
     *     progress, or a plain-language reason nothing could start
     */
    public function start(string $name, ?string $note): array|string
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup() || ! $settings->hasCredentials()) {
            return __('Enter a backup bucket name and save your settings first.', 'network-media-offload');
        }

        if (BackupRestoreService::isInProgress()) {
            return __('A restore is running right now. Wait for it to finish, then run a backup.', 'network-media-offload');
        }

        $refusal = $this->ownershipRefusal($settings);

        if ($refusal !== null) {
            return $refusal;
        }

        $this->runs->start('manual', $name !== '' ? $name : __('Manual backup', 'network-media-offload'), $note, $settings->backupBucketName);

        return $this->tick() ?? __('The backup could not be started. Try again.', 'network-media-offload');
    }

    /**
     * One batch of the active run. Only one request at a time works a
     * run (a database lock, released automatically if the request dies):
     * several subsites' cron visits and an open popup can all call this,
     * and two of them archiving the same file would turn one real copy
     * into a spurious failure. A caller that finds it busy gets the
     * run's current progress back with `busy` set, and does no work.
     *
     * @return array{run_id: int, mirrored: int, archived: int, failed: int, done: bool, busy: bool}|null
     *     null when no run is in progress
     */
    public function tick(): ?array
    {
        $run = $this->runs->findActive();

        if ($run === null) {
            return null;
        }

        if (! NamedLock::acquire(self::LOCK_NAME)) {
            return $this->progress($run->id, false, true);
        }

        try {
            // Re-read under the lock: whoever held it may have just
            // finished this run.
            $fresh = $this->runs->find($run->id);

            return $fresh !== null && $fresh->isRunning()
                ? $this->tickLocked($fresh)
                : $this->progress($run->id, true);
        } finally {
            NamedLock::release(self::LOCK_NAME);
        }
    }

    /**
     * @return array{run_id: int, mirrored: int, archived: int, failed: int, done: bool, busy: bool}
     */
    private function tickLocked(BackupRun $run): array
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup() || ! $settings->hasCredentials()) {
            // Backup was turned off mid-run — nothing left this run can
            // do, so close it rather than leave it active forever.
            $this->finish($run);

            return $this->progress($run->id, true);
        }

        // The sweep archives and deletes, so it pauses (the run stays
        // open) while this install may not delete from the backup bucket
        // or any live bucket: a copy, or a database older than a bucket.
        // `SpacesClient` refuses those deletes anyway. Safety Rule 13.
        if ($this->ownershipRefusal($settings) !== null) {
            return $this->progress($run->id, false, true);
        }

        $cursorKey = self::CURSOR_STATE_PREFIX . $run->id;
        $cursor = RunState::get($cursorKey);

        if (! is_array($cursor)) {
            $cursor = ['archive' => 0, 'mirror' => 0];
            $this->detectBackupBucketReset($settings);
        }

        $mirrored = $archived = $failed = 0;

        $files = $this->objectFiles->findObsoleteForBackup($settings->backupBucketName, $cursor['archive'], self::BATCH_SIZE);

        if ($files !== []) {
            foreach ($files as $file) {
                $this->copier->archive($settings, $file) ? $archived++ : $failed++;
                $cursor['archive'] = $file->id;
            }
        } else {
            $files = $this->objectFiles->findUnmirroredForBackup($settings->backupBucketName, $cursor['mirror'], self::BATCH_SIZE);
            $mirroredObjects = [];

            foreach ($files as $file) {
                if ($this->copier->mirror($settings, $file)) {
                    $mirrored++;
                    $mirroredObjects[$file->mediaObjectId] = true;
                } else {
                    $failed++;
                }

                $cursor['mirror'] = $file->id;
            }

            $this->queueHeldLocalRemovals(array_keys($mirroredObjects));
        }

        $this->runs->addCounts($run->id, $mirrored, $archived, $failed);

        if ($files === []) {
            $this->pruneExpiredArchives($settings);
            $this->finish($run);

            return $this->progress($run->id, true);
        }

        RunState::set($cursorKey, $cursor, DAY_IN_SECONDS);

        return $this->progress($run->id, false);
    }

    /**
     * Stops watching only. The run stays active and the cron hook
     * finishes it — same promise as "Process queue now"'s Stop.
     *
     * @return array{run_id: int, mirrored: int, archived: int, failed: int, done: bool, busy: bool}
     */
    public function stop(): array
    {
        $run = $this->runs->findActive();

        return $run === null
            ? ['run_id' => 0, 'mirrored' => 0, 'archived' => 0, 'failed' => 0, 'done' => true, 'busy' => false]
            : $this->progress($run->id, true);
    }

    /**
     * Runs on the plugin's existing 5-minute cron schedule: continues
     * whatever run is active (manual or scheduled), or starts today's
     * scheduled run once its hour has passed. Bounded by a time budget
     * so a first sweep over a large library spreads across cron visits
     * instead of one request running until PHP kills it.
     */
    public function runFromCron(): void
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup() || ! $settings->hasCredentials()) {
            // Backup was turned off while a run was open: close it so it
            // doesn't sit active (and block a restore) indefinitely.
            $stale = $this->runs->findActive();

            if ($stale !== null) {
                $this->finish($stale);
            }

            return;
        }

        if (BackupRestoreService::isInProgress() || $this->ownershipRefusal($settings) !== null) {
            return;
        }

        if ($this->runs->findActive() === null) {
            $due = self::isScheduleDue(
                $settings->backupScheduledHour,
                (int) current_time('G'),
                $this->runs->hasScheduledRunOn(current_time('Y-m-d'))
            );

            if (! $due) {
                return;
            }

            $this->runs->start('scheduled', __('Scheduled backup', 'network-media-offload'), null, $settings->backupBucketName);
        }

        $deadline = microtime(true) + self::CRON_TIME_BUDGET_SECONDS;

        do {
            $progress = $this->tick();
        } while ($progress !== null && ! $progress['done'] && ! $progress['busy'] && microtime(true) < $deadline);
    }

    /**
     * Why this install may not run a backup now: it deletes from the
     * backup bucket and from every live bucket holding tracked files.
     */
    private function ownershipRefusal(NetworkSettings $settings): ?string
    {
        return BucketOwnership::instance()->firstRefusal([$settings->backupBucketName, ...$this->objectFiles->bucketsInUse()], true);
    }

    public static function isScheduleDue(?int $scheduledHour, int $currentHour, bool $alreadyRanToday): bool
    {
        return $scheduledHour !== null && $currentHour >= $scheduledHour && ! $alreadyRanToday;
    }

    /**
     * The oldest point still fully covered by archive copies: archive
     * folders dated before this are pruned, and runs finished before it
     * aren't offered for restore. One definition for both, so the
     * restore screen can never offer a point whose files were pruned.
     */
    public static function retentionStart(string $today, int $retentionDays): string
    {
        return date('Y-m-d', strtotime($today . ' -' . max(1, $retentionDays) . ' days'));
    }

    /**
     * Only real `Y-m-d` folder names are ever considered — anything else
     * someone put under `archive/` is never deleted by this plugin.
     */
    public static function isExpiredArchiveFolder(string $folder, string $retentionStart): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $folder) === 1 && $folder < $retentionStart;
    }

    /**
     * Listing-based on purpose, not driven from this plugin's own rows:
     * after a site database restore, those rows no longer know about
     * archives made after the restored date, but the dated folders are
     * still there and still need to expire.
     */
    private function pruneExpiredArchives(NetworkSettings $settings): void
    {
        $retentionStart = self::retentionStart(current_time('Y-m-d'), $settings->backupRetentionDays);
        $backup = SpacesClient::forBucket($settings, $settings->backupBucketName);

        try {
            foreach ($backup->listFolders('') as $sourceBucket) {
                $prefix = ObjectKeyGenerator::backupArchivePrefix($sourceBucket);

                foreach ($backup->listFolders($prefix) as $folder) {
                    if (self::isExpiredArchiveFolder($folder, $retentionStart)) {
                        $backup->deletePrefix($prefix . $folder . '/');
                    }
                }
            }
        } catch (\Throwable $exception) {
            // Retried by the next run; nothing is lost by pruning late.
            error_log('[network-media-offload] Backup archive pruning failed: ' . $exception->getMessage());
        }
    }

    /**
     * With backup configured, a site set to "remove local copy after
     * verified" keeps each local copy until the file is also in the
     * backup (plan/12-STAGING-AND-DISASTER-RECOVERY.md A6). Once this
     * batch has mirrored an attachment's last file, its removal is queued
     * as the same `remove_local_copy` job "Free local disk space" uses.
     *
     * @param array<int, int> $mediaObjectIds
     */
    private function queueHeldLocalRemovals(array $mediaObjectIds): void
    {
        foreach ($mediaObjectIds as $mediaObjectId) {
            $mediaObject = $this->objects->findById($mediaObjectId);

            if ($mediaObject === null
                || ! $mediaObject->isOffloaded()
                || $this->siteSettings->get($mediaObject->blogId)->retentionPolicy !== 'remove_after_verified'
                || ! $this->objectFiles->allBackedUp($mediaObject->id, $mediaObject->currentRevision)
                || ! self::hasLocalFiles($mediaObject)
            ) {
                continue;
            }

            $this->jobs->create($mediaObject->blogId, $mediaObject->id, $mediaObject->currentRevision, 'remove_local_copy');
        }
    }

    /**
     * `has_local_copy` only says whether the main file is on disk. An
     * edited image whose edited file is already gone can still have
     * WordPress's kept originals there, pushed later by "push again", so
     * the disk is checked before such an attachment is skipped.
     * See plan/07-OPEN-QUESTIONS.md #65.
     */
    private static function hasLocalFiles(MediaObject $mediaObject): bool
    {
        if ($mediaObject->hasLocalCopy !== false) {
            return true;
        }

        switch_to_blog($mediaObject->blogId);

        try {
            return AttachmentFiles::localFiles($mediaObject->attachmentId) !== [];
        } finally {
            restore_current_blog();
        }
    }

    /**
     * The most recently mirrored file's `current/` copy must still exist.
     * If the backup bucket is reachable and it doesn't, the bucket was
     * emptied or replaced: everything is mirrored again, and restore
     * points from before now are hidden, since their archive copies are
     * gone too. See plan/12-STAGING-AND-DISASTER-RECOVERY.md A5.
     */
    private function detectBackupBucketReset(NetworkSettings $settings): void
    {
        $latest = $this->objectFiles->findLatestMirrored($settings->backupBucketName);

        if ($latest === null) {
            return;
        }

        try {
            $backup = SpacesClient::forBucket($settings, $settings->backupBucketName);

            // Unreachable is a different problem: every copy fails and
            // the health notice says so. Nothing to conclude here.
            if (! $backup->bucketExists() || $backup->head(ObjectKeyGenerator::backupCurrent($latest->bucketName, $latest->objectKey)) !== null) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        error_log(sprintf(
            '[network-media-offload] The backup bucket "%s" no longer holds files it held before. Mirroring everything again; earlier restore points are no longer offered.',
            $settings->backupBucketName
        ));

        self::recordBackupHistoryReset($settings->backupBucketName);
        $this->objectFiles->clearBackedUp();
    }

    /**
     * Restore points made with this backup bucket before this moment need
     * archive copies that no longer exist (the bucket was emptied), so
     * they aren't offered. Kept per bucket: another backup bucket's
     * archives are unaffected.
     */
    public static function recordBackupHistoryReset(string $backupBucket): void
    {
        update_site_option(self::HISTORY_RESET_OPTION, [$backupBucket => current_time('mysql')] + self::historyResets());
    }

    public static function backupHistoryResetAt(string $backupBucket): ?string
    {
        return self::historyResets()[$backupBucket] ?? null;
    }

    /**
     * @return array<string, string> reset time per backup bucket
     */
    private static function historyResets(): array
    {
        $value = get_site_option(self::HISTORY_RESET_OPTION, []);

        return is_array($value) ? $value : [];
    }

    private function finish(BackupRun $run): void
    {
        $this->runs->complete($run->id);
        RunState::delete(self::CURSOR_STATE_PREFIX . $run->id);
    }

    /**
     * @return array{run_id: int, mirrored: int, archived: int, failed: int, done: bool, busy: bool}
     */
    private function progress(int $runId, bool $done, bool $busy = false): array
    {
        $run = $this->runs->find($runId);

        return [
            'run_id' => $runId,
            'mirrored' => $run?->filesMirrored ?? 0,
            'archived' => $run?->filesArchived ?? 0,
            'failed' => $run?->filesFailed ?? 0,
            'done' => $done,
            'busy' => $busy,
        ];
    }
}
