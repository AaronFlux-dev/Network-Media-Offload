<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\BackupRun;
use NetworkMediaOffload\Persistence\BackupRunRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Puts one live bucket back to how it was when a past backup run
 * finished. Two queries against each file's own history, not a replay of
 * every archive since (plan/07-OPEN-QUESTIONS.md #53):
 *
 * - remove: files live now that didn't exist yet at that point. These
 *   go through the same archive-then-delete step as the sweep, so a
 *   restore never permanently loses anything either.
 * - bring back: files that existed then and were archived since.
 *
 * Both halves shrink as they're worked (a removed file becomes
 * `deleted`, a returned one `verified`), so a stopped restore is resumed
 * by simply running it again. Unlike the backup sweep, Stop here really
 * stops — a restore only ever runs while an admin is watching it.
 *
 * Bucket only. The plugin's own records live in the WordPress database,
 * so this has to run before the site's database is restored to the same
 * point — afterwards, those records no longer know what changed since.
 */
final class BackupRestoreService
{
    private const BATCH_SIZE = 25;
    private const TRANSIENT_KEY = 'network_media_offload_backup_restore';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BackupRunRepository $runs = new BackupRunRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly BackupFileCopier $copier = new BackupFileCopier()
    ) {
    }

    /**
     * Runs a restore can go back to: finished, and recent enough that
     * every archive copy it needs is still inside the retention window.
     *
     * @return array<int, BackupRun>
     */
    public function restorableRuns(): array
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup()) {
            return [];
        }

        return $this->runs->findRestorable(
            BackupSweepService::retentionStart(current_time('Y-m-d'), $settings->backupRetentionDays)
        );
    }

    /**
     * @return array<int, string>
     */
    public function restorableBuckets(): array
    {
        return $this->objectFiles->bucketsWithBackups();
    }

    /**
     * @return array{remove: int, restore: int, restore_point: string}|string
     *     what a restore would change, or why it can't run
     */
    public function preview(string $bucketName, int $runId): array|string
    {
        $run = $this->restorableRun($runId);

        if ($run === null || ! in_array($bucketName, $this->restorableBuckets(), true)) {
            return __('That backup or bucket is no longer available to restore from. Reload this page.', 'network-media-offload');
        }

        return [
            'remove' => $this->objectFiles->countAddedSince($bucketName, (string) $run->completedAt),
            'restore' => $this->objectFiles->countRemovedSince($bucketName, (string) $run->completedAt),
            'restore_point' => (string) $run->completedAt,
        ];
    }

    /**
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool}|string
     */
    public function start(string $bucketName, int $runId): array|string
    {
        $settings = $this->networkSettings->get();

        if (! $settings->hasBackup() || ! $settings->hasCredentials()) {
            return __('Backup is not configured.', 'network-media-offload');
        }

        if ($this->runs->findActive() !== null) {
            return __('A backup is running right now. Wait for it to finish, then restore.', 'network-media-offload');
        }

        $preview = $this->preview($bucketName, $runId);

        if (is_string($preview)) {
            return $preview;
        }

        set_site_transient(self::TRANSIENT_KEY, [
            'bucket' => $bucketName,
            'restore_point' => $preview['restore_point'],
            'total' => $preview['remove'] + $preview['restore'],
            'removed' => 0,
            'restored' => 0,
            'failed' => 0,
            'remove_cursor' => 0,
            'restore_cursor' => 0,
        ], DAY_IN_SECONDS);

        return $this->tick() ?? __('The restore could not be started. Try again.', 'network-media-offload');
    }

    /**
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool}|null
     */
    public function tick(): ?array
    {
        $state = get_site_transient(self::TRANSIENT_KEY);

        if (! is_array($state)) {
            return null;
        }

        $settings = $this->networkSettings->get();

        // Removing first, then bringing back, so a file whose key is
        // reused across versions is never deleted right after returning.
        $files = $this->objectFiles->findAddedSince($state['bucket'], $state['restore_point'], $state['remove_cursor'], self::BATCH_SIZE);

        if ($files !== []) {
            foreach ($files as $file) {
                $this->copier->archive($settings, $file) ? $state['removed']++ : $state['failed']++;
                $state['remove_cursor'] = $file->id;
            }
        } else {
            $files = $this->objectFiles->findRemovedSince($state['bucket'], $state['restore_point'], $state['restore_cursor'], self::BATCH_SIZE);

            foreach ($files as $file) {
                $this->copier->bringBack($settings, $file) ? $state['restored']++ : $state['failed']++;
                $state['restore_cursor'] = $file->id;
            }
        }

        $done = $files === [];

        if ($done) {
            delete_site_transient(self::TRANSIENT_KEY);
        } else {
            set_site_transient(self::TRANSIENT_KEY, $state, DAY_IN_SECONDS);
        }

        return self::progress($state, $done);
    }

    /**
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool}
     */
    public function stop(): array
    {
        $state = get_site_transient(self::TRANSIENT_KEY);
        delete_site_transient(self::TRANSIENT_KEY);

        return self::progress(is_array($state) ? $state : ['total' => 0, 'removed' => 0, 'restored' => 0, 'failed' => 0], true);
    }

    /**
     * Lets the scheduled sweep hold off while a restore is mid-way, the
     * same way a restore refuses to start while a sweep is running.
     */
    public static function isInProgress(): bool
    {
        return is_array(get_site_transient(self::TRANSIENT_KEY));
    }

    private function restorableRun(int $runId): ?BackupRun
    {
        foreach ($this->restorableRuns() as $run) {
            if ($run->id === $runId) {
                return $run;
            }
        }

        return null;
    }

    /**
     * @param array{total: int, removed: int, restored: int, failed: int} $state
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool}
     */
    private static function progress(array $state, bool $done): array
    {
        return [
            'removed' => $state['removed'],
            'restored' => $state['restored'],
            'failed' => $state['failed'],
            'total' => $state['total'],
            'remaining' => max(0, $state['total'] - $state['removed'] - $state['restored'] - $state['failed']),
            'done' => $done,
        ];
    }
}
