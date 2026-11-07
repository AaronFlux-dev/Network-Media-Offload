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
        $this->touchedUpdateIfMatches($table, ['id' => $id], ['%d'], $data, $formats);
    }

    /**
     * Same shape as `touchedUpdate()`, but matches on whatever `$where`
     * the caller needs — e.g. an owned lock token, not just the row's
     * `id` — and reports whether a row actually changed. Needed
     * wherever "only apply this if the caller still owns the row"
     * (`MediaJobRepository::markDone()`/`markFailed()` against
     * `lock_token`) has to be the same atomic `UPDATE`'s `WHERE`, not a
     * separate `SELECT`-then-`UPDATE` that would just reintroduce the
     * kind of race `upsertOnUniqueKey()`'s docblock already warns
     * about. See `plan/07-OPEN-QUESTIONS.md` #24.
     *
     * @param array<string, mixed> $where
     * @param array<int, string> $whereFormats
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function touchedUpdateIfMatches(string $table, array $where, array $whereFormats, array $data, array $formats): bool
    {
        global $wpdb;

        $data['updated_at'] = current_time('mysql');
        $formats[] = '%s';

        $result = $wpdb->update($table, $data, $where, $formats, $whereFormats);

        return $result !== false && $result > 0;
    }

    /**
     * Atomic "insert this row, or update it if a row with the same
     * unique key already exists" — `$data` must include whichever
     * column(s) the table's real `UNIQUE KEY` covers, so this is only
     * ever as safe as that constraint actually being there. Replaces
     * the previous pattern of `SELECT`-then-conditional-`INSERT`/
     * `UPDATE`, which is a real race between the read and the write no
     * matter how unlikely two simultaneous callers seem. A failed write
     * goes to PHP's error log and returns false, so a settings save can
     * tell the admin nothing was saved (plan/07-OPEN-QUESTIONS.md #56,
     * M3).
     *
     * @param array<string, mixed> $data
     * @param array<int, string> $formats
     */
    private function upsertOnUniqueKey(string $table, array $data, array $formats): bool
    {
        global $wpdb;

        $columns = array_keys($data);

        // Column names go into the SQL unescaped. Every caller passes
        // fixed names today; this keeps it that way
        // (plan/07-OPEN-QUESTIONS.md #56, I1).
        foreach ($columns as $column) {
            if (! is_string($column) || ! preg_match('/^[a-z_]+$/', $column)) {
                throw new \InvalidArgumentException('Invalid column name for an upsert.');
            }
        }

        $columnList = implode(', ', $columns);
        $placeholders = [];
        $values = [];

        // `$wpdb->prepare()` has no NULL placeholder — a null bound to
        // `%d` becomes 0 and to `%s` becomes '' — so a null value is
        // written as a literal NULL instead. Found adding Phase 7's
        // nullable `backup_scheduled_hour`, where 0 means midnight, not
        // "no schedule."
        foreach (array_values($data) as $index => $value) {
            if ($value === null) {
                $placeholders[] = 'NULL';

                continue;
            }

            $placeholders[] = $formats[$index];
            $values[] = $value;
        }

        $updateClause = implode(', ', array_map(
            static fn (string $column) => "{$column} = VALUES({$column})",
            $columns
        ));

        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} ({$columnList}) VALUES (" . implode(', ', $placeholders) . ") ON DUPLICATE KEY UPDATE {$updateClause}",
            ...$values
        ));

        if ($result === false) {
            error_log(sprintf('[network-media-offload] Upsert into %s failed: %s', $table, $wpdb->last_error));

            return false;
        }

        return true;
    }
}
