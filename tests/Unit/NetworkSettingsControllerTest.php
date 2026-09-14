<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Admin\NetworkSettingsController;
use ReflectionClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class NetworkSettingsControllerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousPost = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousPost = $_POST;
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = $this->previousPost;

        parent::tearDown();
    }

    public function test_missing_dedicated_bucket_post_key_falls_back_to_saved_buckets(): void
    {
        $this->assertNull($this->dedicatedBucketNamesFromPost());
    }

    public function test_malformed_dedicated_bucket_post_key_is_treated_as_empty_submission(): void
    {
        $_POST['dedicated_bucket'] = 'not-an-array';

        $this->assertSame([], $this->dedicatedBucketNamesFromPost());
    }

    public function test_dedicated_bucket_post_array_is_sanitized_and_keyed_by_blog_id(): void
    {
        $_POST['dedicated_bucket'] = [
            '2' => ' site-two ',
            '4' => '<b>site-four</b>',
            '0' => 'ignored',
            '5' => ['not-valid'],
        ];

        $this->assertSame([
            2 => 'site-two',
            4 => 'site-four',
        ], $this->dedicatedBucketNamesFromPost());
    }

    /**
     * @return array<int, string>|null
     */
    private function dedicatedBucketNamesFromPost(): ?array
    {
        $controller = (new ReflectionClass(NetworkSettingsController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'dedicatedBucketNamesFromPost');
        $method->setAccessible(true);

        return $method->invoke($controller);
    }
}
