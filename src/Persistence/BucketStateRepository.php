<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads and writes `network_media_bucket_state`, one row per bucket.
 * Every write is an upsert on the bucket name, so a bucket needs no row
 * before its first write. See plan/12-STAGING-AND-DISASTER-RECOVERY.md B2.
 */
final class BucketStateRepository
{
    use RepositoryWrites;

    public function get(string $bucketName): BucketState
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::bucketState() . ' WHERE bucket_name = %s', $bucketName), ARRAY_A);

        return is_array($row) ? $this->fromRow($row) : new BucketState($bucketName);
    }

    /**
     * @return array<string, BucketState> by bucket name
     */
    public function all(): array
    {
        global $wpdb;

        $states = [];

        foreach ($wpdb->get_results('SELECT * FROM ' . Tables::bucketState() . ' ORDER BY bucket_name', ARRAY_A) ?: [] as $row) {
            $states[(string) $row['bucket_name']] = $this->fromRow($row);
        }

        return $states;
    }

    public function saveSequence(string $bucketName, int $sequence): void
    {
        $this->set($bucketName, ['sequence' => $sequence], ['%d']);
    }

    /**
     * Only the first detection sets `behind_since`; later checks leave it.
     */
    public function markBehind(string $bucketName): void
    {
        global $wpdb;

        $this->set($bucketName, [], []);
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::bucketState() . ' SET behind_since = %s WHERE bucket_name = %s AND behind_since IS NULL',
            current_time('mysql'),
            $bucketName
        ));
    }

    /**
     * "Mark this database as current": caught up with the marker.
     */
    public function markCurrent(string $bucketName, int $sequence): void
    {
        $this->set($bucketName, ['sequence' => $sequence, 'behind_since' => null, 'audit_started_at' => null, 'marker_lost_at' => null], ['%d', '%s', '%s', '%s']);
    }

    /**
     * Also answers the "bucket emptied" notice, which asks for exactly
     * this audit.
     */
    public function markAuditStarted(string $bucketName): void
    {
        $this->set($bucketName, ['audit_started_at' => current_time('mysql'), 'marker_lost_at' => null], ['%s', '%s']);
    }

    public function markMarkerLost(string $bucketName): void
    {
        $this->set($bucketName, ['marker_lost_at' => current_time('mysql')], ['%s']);
    }

    /**
     * What the marker said when last read, for the screen and notices.
     */
    public function recordCheck(string $bucketName, ?string $conflictLabel, ?string $markerWrittenAt): void
    {
        $this->set(
            $bucketName,
            ['conflict_label' => $conflictLabel, 'marker_written_at' => $markerWrittenAt, 'checked_at' => current_time('mysql')],
            ['%s', '%s', '%s']
        );
    }

    /**
     * After "Make this the live install": the markers name this install
     * now, so any conflict recorded before is gone.
     */
    public function clearConflicts(): void
    {
        global $wpdb;

        $wpdb->query('UPDATE ' . Tables::bucketState() . ' SET conflict_label = NULL');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function set(string $bucketName, array $data, array $formats): void
    {
        $this->upsertOnUniqueKey(
            Tables::bucketState(),
            ['bucket_name' => $bucketName] + $data + ['updated_at' => current_time('mysql')],
            ['%s', ...$formats, '%s']
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): BucketState
    {
        return new BucketState(
            bucketName: (string) $row['bucket_name'],
            sequence: (int) $row['sequence'],
            behindSince: $row['behind_since'] ?? null,
            auditStartedAt: $row['audit_started_at'] ?? null,
            conflictLabel: $row['conflict_label'] ?? null,
            markerWrittenAt: $row['marker_written_at'] ?? null,
            markerLostAt: $row['marker_lost_at'] ?? null,
            checkedAt: $row['checked_at'] ?? null
        );
    }
}
