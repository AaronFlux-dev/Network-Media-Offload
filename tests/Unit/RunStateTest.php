<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\RunState;
use PHPUnit\Framework\TestCase;

final class RunStateTest extends TestCase
{
    protected function setUp(): void
    {
        global $__nmo_test_network_options;

        $__nmo_test_network_options = [];
    }

    public function test_a_saved_state_is_read_back(): void
    {
        RunState::set('network_media_offload_network_audit', ['bucket' => 'b', 'job_ids' => [1, 2]], 60);

        $this->assertSame(['bucket' => 'b', 'job_ids' => [1, 2]], RunState::get('network_media_offload_network_audit'));
    }

    public function test_it_is_kept_in_a_network_option_not_the_object_cache(): void
    {
        global $__nmo_test_network_options;

        RunState::set('network_media_offload_queue_drain', ['processed' => 3], 60);

        $this->assertArrayHasKey(RunState::OPTION_PREFIX . 'queue_drain', $__nmo_test_network_options);
    }

    public function test_a_missing_state_reads_as_false_like_a_transient(): void
    {
        $this->assertFalse(RunState::get('network_media_offload_nothing'));
    }

    public function test_an_expired_state_reads_as_false_and_is_removed(): void
    {
        global $__nmo_test_network_options;

        RunState::set('network_media_offload_backup_restore', ['total' => 1], -1);

        $this->assertFalse(RunState::get('network_media_offload_backup_restore'));
        $this->assertSame([], $__nmo_test_network_options);
    }

    public function test_delete_removes_it(): void
    {
        RunState::set('network_media_offload_bulk_push_3', ['total' => 1], 60);
        RunState::delete('network_media_offload_bulk_push_3');

        $this->assertFalse(RunState::get('network_media_offload_bulk_push_3'));
    }
}
