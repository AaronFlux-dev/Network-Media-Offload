<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Services\ExistingMediaProgress;
use PHPUnit\Framework\TestCase;

final class ExistingMediaProgressTest extends TestCase
{
    public function test_not_done_while_some_files_are_still_in_progress(): void
    {
        $progress = ExistingMediaProgress::compute(10, 4, 1);

        $this->assertSame(5, $progress['remaining']);
        $this->assertFalse($progress['done']);
    }

    public function test_done_once_every_file_is_offloaded_or_failed(): void
    {
        $progress = ExistingMediaProgress::compute(10, 8, 2);

        $this->assertSame(0, $progress['remaining']);
        $this->assertTrue($progress['done']);
    }

    public function test_zero_target_files_counts_as_already_done(): void
    {
        $progress = ExistingMediaProgress::compute(0, 0, 0);

        $this->assertTrue($progress['done']);
    }

    public function test_remaining_never_goes_negative(): void
    {
        // Shouldn't happen in practice, but a boundary worth locking down.
        $progress = ExistingMediaProgress::compute(5, 4, 3);

        $this->assertSame(0, $progress['remaining']);
        $this->assertTrue($progress['done']);
    }
}
