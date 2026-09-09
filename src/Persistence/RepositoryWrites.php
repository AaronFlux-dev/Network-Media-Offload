<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The two small `$wpdb` write shapes every repository in this plugin
 * needs, shared instead of retyped per class — found duplicated
 * verbatim three times (`touchedUpdate()`) and reinvented twice more
 * as an unsafe, non-atomic look-then-insert-or-update
 * (`upsertOnUniqueKey()`) during a full-codebase audit. See
 * plan/07-OPEN-QUESTIONS.md #38 and plan/09-CODING-STANDARDS.md.
 */
trait RepositoryWrites
{
    /**
     * Updates one row by `id`, stamping `updated_at` — the shape every
     * `markX()`-style repository method in this plugin uses.
     *
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function touchedUpdate(string $table, int $id, array $data, array $formats): void
    {
        global $wpdb;

        $data['updated_at'] = current_time('mysql');
        $formats[] = '%s';

        $wpdb->update($table, $data, ['id' => $id], $formats, ['%d']);
    }

    /**
     * Atomic "insert this row, or update it if a row with the same
     * unique key already exists" — `$data` must include whichever
     * column(s) the table's real `UNIQUE KEY` covers, so this is only
     * ever as safe as that constraint actually being there. Replaces
     * the previous pattern of `SELECT`-then-conditional-`INSERT`/
     * `UPDATE`, which is a real race between the read and the write no
     * matter how unlikely two simultaneous callers seem. Also, unlike
     * a bare `$wpdb->insert()`, a failed write here is not silent — it
     * goes to PHP's own error log, since none of this trait's callers
     * have a return type built to carry a granular failure back to an
     * admin screen.
     *
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function upsertOnUniqueKey(string $table, array $data, array $formats): void
    {
        global $wpdb;

        $columns = array_keys($data);
        $columnList = implode(', ', $columns);
        $placeholders = implode(', ', $formats);
        $updateClause = implode(', ', array_map(
            static fn (string $column) => "{$column} = VALUES({$column})",
            $columns
        ));

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} ({$columnList}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE {$updateClause}",
            ...array_values($data)
        ));

        if ($result === false) {
            error_log(sprintf('[network-media-offload] Upsert into %s failed: %s', $table, $wpdb->last_error));
        }
    }
}
