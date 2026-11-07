<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * plan/07-OPEN-QUESTIONS.md #56, M2: a failed insert is never reported
 * as job 0.
 */
final class JobCreateTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    public function test_a_failed_insert_returns_no_job(): void
    {
        $this->wpdb->insertReturn = false;

        $this->assertNull((new MediaJobRepository())->create(3, 40, 1));
        $this->assertCount(1, $this->wpdb->inserts);
    }

    public function test_the_created_job_is_read_back_not_taken_from_insert_id(): void
    {
        // No existing job, then the row the insert just wrote.
        $this->wpdb->rowQueue = [null, $this->jobRow(77)];

        $job = (new MediaJobRepository())->create(3, 40, 1);

        $this->assertSame(77, $job?->id);
    }

    public function test_a_job_a_concurrent_request_created_is_returned_even_if_this_insert_failed(): void
    {
        $this->wpdb->insertReturn = false;
        $this->wpdb->rowQueue = [null, $this->jobRow(78)];

        $this->assertSame(78, (new MediaJobRepository())->create(3, 40, 1)?->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function jobRow(int $id): array
    {
        return [
            'id' => $id,
            'job_type' => 'push_attachment',
            'blog_id' => 3,
            'media_object_id' => 40,
            'revision' => 1,
            'status' => 'pending',
            'attempts' => 0,
            'last_error_code' => null,
            'last_error_message' => null,
            'lock_token' => null,
        ];
    }
}
