<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Fakes;

/**
 * Just enough of `wpdb` for unit tests to see which writes a repository
 * makes, without a database. `prepare()` substitutes its arguments
 * plainly so a test can assert on the final SQL.
 */
final class FakeWpdb
{
    public string $base_prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;

    /** @var array<int, array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
    public array $updates = [];

    /** @var array<int, string> */
    public array $queries = [];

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

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where, mixed $formats = null, mixed $whereFormats = null): int
    {
        $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where];

        return 1;
    }
}
