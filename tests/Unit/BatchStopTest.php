<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Services\BatchJobRunner;
use NetworkMediaOffload\Support\RunState;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * plan/07-OPEN-QUESTIONS.md #56, M6: Stop cancels only the batch's own
 * jobs, and a batch whose shared job was cancelled elsewhere still
 * finishes.
 */
final class BatchStopTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        global $__nmo_test_network_options;

        $__nmo_test_network_options = [];
        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    public function test_stop_deletes_by_the_batchs_own_job_ids_never_by_media_object(): void
    {
        (new MediaJobRepository())->deletePendingByIds([11, 12]);

        $delete = end($this->wpdb->queries);
        $this->assertStringContainsString("status = 'pending' AND id IN (11,12)", $delete);
        $this->assertStringNotContainsString('media_object_id IN', $delete);
    }

    public function test_stopping_an_audit_batch_uses_its_saved_job_ids(): void
    {
        RunState::set('network_media_offload_audit_3', [
            'attachment_ids' => [5, 6],
            'job_ids' => [21, 22],
            'job_type' => 'audit_attachment',
            'total' => 2,
        ], 60);

        (new BatchJobRunner())->stop('network_media_offload_audit_3', 3);

        $deletes = array_values(array_filter($this->wpdb->queries, static fn (string $q) => str_starts_with($q, 'DELETE')));
        $this->assertCount(1, $deletes);
        $this->assertStringContainsString('id IN (21,22)', $deletes[0]);
        $this->assertFalse(RunState::get('network_media_offload_audit_3'));
    }

    public function test_a_batch_with_nothing_left_waiting_is_done_even_if_a_job_was_cancelled_elsewhere(): void
    {
        RunState::set('network_media_offload_audit_3', [
            'attachment_ids' => [5, 6],
            'job_ids' => [21, 22],
            'job_type' => 'audit_attachment',
            'total' => 2,
        ], 60);
        // Job 21 finished; job 22 was deleted by another batch's Stop.
        $this->wpdb->resultsQueue = [[['status' => 'done', 'count' => 1]]];

        $progress = (new BatchJobRunner())->progress('network_media_offload_audit_3', 3);

        $this->assertTrue($progress['done']);
        $this->assertSame(1, $progress['offloaded']);
    }

    public function test_a_batch_with_a_job_still_pending_is_not_done(): void
    {
        RunState::set('network_media_offload_audit_3', [
            'attachment_ids' => [5, 6],
            'job_ids' => [21, 22],
            'job_type' => 'audit_attachment',
            'total' => 2,
        ], 60);
        $this->wpdb->resultsQueue = [[['status' => 'done', 'count' => 1], ['status' => 'pending', 'count' => 1]]];

        $progress = (new BatchJobRunner())->progress('network_media_offload_audit_3', 3);

        $this->assertFalse($progress['done']);
        $this->assertSame(1, $progress['remaining']);
    }
}
