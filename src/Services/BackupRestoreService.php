<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\BackupRun;
use NetworkMediaOffload\Persistence\BackupRunRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Support\NamedLock;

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
    private const LOCK_NAME = 'backup_restore';
    // Renewed on every batch, so a restore whose tab was closed expires
    // on its own instead of holding the scheduled backup off for a day.
    private const STATE_TTL = 30 * 60;

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BackupRunRepository $runs = new BackupRunRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly BackupFileCopier $copier = new BackupFileCopier()
    ) {
    }

    /**
     * Runs a restore can go back to: finished, made with the current
     * backup bucket (where their archive copies are), recent enough that
     * every archive copy they need is still inside the retention window,
     * and after that bucket was last found emptied, since the archives
     * older runs need are gone.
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
            self::restorableFrom(
                BackupSweepService::retentionStart(current_time('Y-m-d'), $settings->backupRetentionDays),
                BackupSweepService::backupHistoryResetAt($settings->backupBucketName)
            ),
            $settings->backupBucketName
        );
    }

    /**
     * The later of the retention start (`Y-m-d`) and the last history
     * reset (`Y-m-d H:i:s`). Both sort correctly as strings.
     */
    public static function restorableFrom(string $retentionStart, ?string $historyResetAt): string
    {
        return $historyResetAt !== null && strcmp($historyResetAt, $retentionStart) > 0 ? $historyResetAt : $retentionStart;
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
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool, busy: bool}|string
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

        // A second start would reset a half-finished restore's progress
        // (and could change its bucket or restore point under it).
        if (self::isInProgress()) {
            return __('A restore is already running. Wait for it to finish or stop it first.', 'network-media-offload');
        }

        // A restore removes files from the live bucket and archives them,
        // so it needs this install to be the current owner of both.
        // Safety Rule 13.
        $refusal = BucketOwnership::instance()->firstRefusal([$bucketName, $settings->backupBucketName], true);

        if ($refusal !== null) {
            return $refusal;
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
        ], self::STATE_TTL);

        return $this->tick() ?? __('The restore could not be started. Try again.', 'network-media-offload');
    }

    /**
     * One batch. Serialised by a database lock, with the progress read
     * under it: two popups (a double click, a second admin) ticking at
     * once would otherwise each read the same batch and overwrite the
     * other's counts. A caller that finds it busy does no work and gets
     * the last saved progress with `busy` set.
     *
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool, busy: bool}|null
     */
    public function tick(): ?array
    {
        if (! is_array(get_site_transient(self::TRANSIENT_KEY))) {
            return null;
        }

        if (! NamedLock::acquire(self::LOCK_NAME)) {
            $state = get_site_transient(self::TRANSIENT_KEY);

            return is_array($state) ? self::progress($state, false, true) : null;
        }

        try {
            return $this->tickLocked();
        } finally {
            NamedLock::release(self::LOCK_NAME);
        }
    }

    /**
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool, busy: bool}|null
     */
    private function tickLocked(): ?array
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
            set_site_transient(self::TRANSIENT_KEY, $state, self::STATE_TTL);
        }

        return self::progress($state, $done);
    }

    /**
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool, busy: bool}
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
     * @return array{removed: int, restored: int, failed: int, total: int, remaining: int, done: bool, busy: bool}
     */
    private static function progress(array $state, bool $done, bool $busy = false): array
    {
        return [
            'removed' => $state['removed'],
            'restored' => $state['restored'],
            'failed' => $state['failed'],
            'total' => $state['total'],
            'remaining' => max(0, $state['total'] - $state['removed'] - $state['restored'] - $state['failed']),
            'done' => $done,
            'busy' => $busy,
        ];
    }
}
