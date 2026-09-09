<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Queue\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function test_retries_while_attempts_remain_below_the_limit(): void
    {
        $this->assertSame('pending', RetryPolicy::nextStatus(1, 3));
        $this->assertSame('pending', RetryPolicy::nextStatus(2, 3));
    }

    public function test_gives_up_once_attempts_reach_the_limit(): void
    {
        $this->assertSame('failed', RetryPolicy::nextStatus(3, 3));
    }

    public function test_gives_up_if_attempts_somehow_exceed_the_limit(): void
    {
        $this->assertSame('failed', RetryPolicy::nextStatus(4, 3));
    }

    public function test_a_permanent_error_gives_up_on_the_first_attempt(): void
    {
        $this->assertSame('failed', RetryPolicy::nextStatus(1, 3, 'not_configured'));
        $this->assertSame('failed', RetryPolicy::nextStatus(1, 3, 'collision'));
    }

    public function test_a_transient_error_still_retries_normally(): void
    {
        $this->assertSame('pending', RetryPolicy::nextStatus(1, 3, 'connection_failed'));
    }

    public function test_no_error_code_still_retries_normally(): void
    {
        $this->assertSame('pending', RetryPolicy::nextStatus(1, 3, null));
    }
}
