<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\RepositoryWrites;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

final class RepositoryWritesTest extends TestCase
{
    public function test_upsert_writes_null_as_sql_null_not_zero_or_empty_string(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        $this->writer()->upsert('wp_table', [
            'singleton' => 1,
            'backup_scheduled_hour' => null,
            'shared_delivery_domain' => null,
            'region' => 'nyc3',
        ], ['%d', '%d', '%s', '%s']);

        $this->assertSame(
            "INSERT INTO wp_table (singleton, backup_scheduled_hour, shared_delivery_domain, region) VALUES (1, NULL, NULL, 'nyc3') ON DUPLICATE KEY UPDATE singleton = VALUES(singleton), backup_scheduled_hour = VALUES(backup_scheduled_hour), shared_delivery_domain = VALUES(shared_delivery_domain), region = VALUES(region)",
            $wpdb->queries[0]
        );
        $this->assertSame([1, 'nyc3'], $wpdb->prepareArgs);
    }

    public function test_upsert_keeps_zero_as_a_real_value(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        $this->writer()->upsert('wp_table', ['singleton' => 1, 'backup_scheduled_hour' => 0], ['%d', '%d']);

        $this->assertStringContainsString('VALUES (1, 0)', $wpdb->queries[0]);
    }

    private function writer(): object
    {
        return new class () {
            use RepositoryWrites;

            /**
             * @param array<string, mixed> $data
             * @param array<int, string> $formats
             */
            public function upsert(string $table, array $data, array $formats): void
            {
                $this->upsertOnUniqueKey($table, $data, $formats);
            }
        };
    }
}
