<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

final class BackupRunRepository
{
    /**
     * Starts a run, or returns null if one is already in progress. The
     * table's UNIQUE `active` key is what decides — `INSERT IGNORE`
     * makes a second concurrent start a silent no-op instead of a
     * database error printed into an AJAX response.
     */
    public function start(string $triggeredBy, string $name, ?string $note, string $backupBucketName): ?BackupRun
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . Tables::backupRuns() . " (started_at, triggered_by, name, note, status, backup_bucket_name, active)
             VALUES (%s, %s, %s, %s, 'running', %s, 1)",
            current_time('mysql'),
            $triggeredBy,
            $name,
            $note ?? '',
            $backupBucketName
        ));

        if ($result !== 1) {
            // `INSERT IGNORE` also swallows real errors (a missing
            // table, truncation). "Another run is active" is the normal
            // reason for no row; anything else is logged so a backup that
            // never starts isn't silent.
            if ($this->findActive() === null) {
                error_log(sprintf('[network-media-offload] Could not start a backup run: %s', $wpdb->last_error ?: 'no active run and no row inserted'));
            }

            return null;
        }

        return $this->find((int) $wpdb->insert_id);
    }

    public function findActive(): ?BackupRun
    {
        global $wpdb;

        $row = $wpdb->get_row('SELECT * FROM ' . Tables::backupRuns() . ' WHERE active = 1 LIMIT 1', ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    public function find(int $id): ?BackupRun
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::backupRuns() . ' WHERE id = %d', $id), ARRAY_A);

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * Incremented in SQL, not read-then-written, so a cron tick and an
     * admin's popup working the same run never overwrite each other's
     * counts.
     */
    public function addCounts(int $id, int $mirrored, int $archived, int $failed): void
    {
        if ($mirrored === 0 && $archived === 0 && $failed === 0) {
            return;
        }

        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::backupRuns() . '
             SET files_mirrored = files_mirrored + %d, files_archived = files_archived + %d, files_failed = files_failed + %d
             WHERE id = %d',
            $mirrored,
            $archived,
            $failed,
            $id
        ));

        if ($result === false) {
            error_log(sprintf('[network-media-offload] Could not update backup run %d counts: %s', $id, $wpdb->last_error));
        }
    }

    public function complete(int $id): void
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::backupRuns() . "
             SET status = IF(files_failed > 0, 'completed_with_errors', 'completed'), completed_at = %s, active = NULL
             WHERE id = %d AND active = 1",
            current_time('mysql'),
            $id
        ));

        if ($result === false) {
            error_log(sprintf('[network-media-offload] Could not complete backup run %d: %s', $id, $wpdb->last_error));
        }
    }

    public function hasScheduledRunOn(string $date): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Tables::backupRuns() . " WHERE triggered_by = 'scheduled' AND started_at >= %s AND started_at < %s + INTERVAL 1 DAY",
            $date . ' 00:00:00',
            $date . ' 00:00:00'
        )) > 0;
    }

    public function latestFinished(): ?BackupRun
    {
        global $wpdb;

        $row = $wpdb->get_row(
            'SELECT * FROM ' . Tables::backupRuns() . ' WHERE completed_at IS NOT NULL ORDER BY completed_at DESC, id DESC LIMIT 1',
            ARRAY_A
        );

        return $row === null ? null : $this->fromRow($row);
    }

    /**
     * Finished runs recent enough that every archive copy a restore to
     * them would need is still inside the retention window, and made with
     * this backup bucket (the one their archive copies are in) — newest
     * first. Other runs aren't offered at all rather than offered and
     * then only partly restorable.
     *
     * A run with no recorded bucket predates 1.9.2 and wasn't backfilled
     * because backup was off when the plugin was upgraded. It's taken to
     * belong to the current bucket, the same assumption the backfill
     * makes (`Schema::backfillBackupRunBuckets()`).
     *
     * @return array<int, BackupRun>
     */
    public function findRestorable(string $notBefore, string $backupBucketName): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Tables::backupRuns() . " WHERE active IS NULL AND completed_at IS NOT NULL AND completed_at >= %s AND backup_bucket_name IN (%s, '') ORDER BY completed_at DESC",
            $notBefore,
            $backupBucketName
        ), ARRAY_A);

        return array_map(fn (array $row) => $this->fromRow($row), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): BackupRun
    {
        return new BackupRun(
            id: (int) $row['id'],
            startedAt: (string) $row['started_at'],
            completedAt: $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
            triggeredBy: (string) $row['triggered_by'],
            name: (string) $row['name'],
            note: $row['note'] !== null && $row['note'] !== '' ? (string) $row['note'] : null,
            filesMirrored: (int) $row['files_mirrored'],
            filesArchived: (int) $row['files_archived'],
            filesFailed: (int) $row['files_failed'],
            status: (string) $row['status']
        );
    }
}
