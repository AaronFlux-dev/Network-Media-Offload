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
    public string $last_error = '';
    public int $insert_id = 0;

    /** @var array<int, array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
    public array $updates = [];

    /** What `update()` reports: rows changed, or false for a failed write. */
    public int|false $updateReturn = 1;

    /** @var array<int, string> */
    public array $queries = [];

    /** @var array<int, string> every SELECT passed to get_var()/get_results() */
    public array $selects = [];

    /** @var array<int, mixed> queued answers for get_var(), oldest first; 0 once empty */
    public array $varResults = [];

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

    public function query(string $query): int
    {
        $this->queries[] = $query;

        return 1;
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

        return [];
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
