<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Fakes;

/**
 * Just enough of `wpdb` for unit tests to see which writes and queries a
 * repository makes, without a database. `prepare()` substitutes its
 * arguments plainly so a test can assert on the final SQL.
 */
final class FakeWpdb
{
    public string $base_prefix = 'wp_';
    public string $sitemeta = 'wp_sitemeta';
    public string $options = 'wp_options';
    public string $last_error = '';

    /** @var array<string, mixed>|null what `get_row()` returns once `$rowQueue` is empty */
    public ?array $row = null;

    /** @var array<int, array<string, mixed>|null> queued answers for get_row(), oldest first */
    public array $rowQueue = [];

    /** @var array<int, array{table: string, data: array<string, mixed>}> */
    public array $inserts = [];

    /** What `insert()` reports: rows inserted, or false for a failed write. */
    public int|false $insertReturn = 1;
    public int $insert_id = 0;

    /** @var array<int, array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
    public array $updates = [];

    /** What `update()` reports: rows changed, or false for a failed write. */
    public int|false $updateReturn = 1;

    /** @var array<int, string> */
    public array $queries = [];

    /** What `query()` reports: rows affected, or false for a failed query. */
    public int|false $queryReturn = 1;

    /** @var array<int, string> every SELECT passed to get_var()/get_results() */
    public array $selects = [];

    /** @var array<int, mixed> queued answers for get_var(), oldest first; 0 once empty */
    public array $varResults = [];

    /** @var array<int, array<int, array<string, mixed>>> queued answers for get_results(), oldest first; [] once empty */
    public array $resultsQueue = [];

    /** @var array<int, array<int, mixed>> queued answers for get_col(), oldest first; [] once empty */
    public array $colQueue = [];

    /** @var array<int, mixed> */
    public array $prepareArgs = [];

    public function prepare(string $query, mixed ...$args): string
    {
        $this->prepareArgs = $args;

        return (string) preg_replace_callback('/%[dsf]/', static function (array $match) use (&$args) {
            $value = array_shift($args);

            return $match[0] === '%s' ? "'" . $value . "'" : (string) $value;
        }, $query);
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get_row(string $query, mixed $output = null): ?array
    {
        $this->selects[] = $query;

        return $this->rowQueue === [] ? $this->row : array_shift($this->rowQueue);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data, mixed $formats = null): int|false
    {
        $this->inserts[] = ['table' => $table, 'data' => $data];
        $this->insert_id = $this->insertReturn === false ? 0 : $this->insert_id + 1;

        return $this->insertReturn;
    }

    public function query(string $query): int|false
    {
        $this->queries[] = $query;

        return $this->queryReturn;
    }

    public function get_var(string $query): mixed
    {
        $this->selects[] = $query;

        return $this->varResults === [] ? 0 : array_shift($this->varResults);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get_results(string $query, mixed $output = null): array
    {
        $this->selects[] = $query;

        return $this->resultsQueue === [] ? [] : array_shift($this->resultsQueue);
    }

    /**
     * @return array<int, mixed>
     */
    public function get_col(string $query): array
    {
        $this->selects[] = $query;

        return $this->colQueue === [] ? [] : array_shift($this->colQueue);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where, mixed $formats = null, mixed $whereFormats = null): int|false
    {
        $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where];

        return $this->updateReturn;
    }
}
