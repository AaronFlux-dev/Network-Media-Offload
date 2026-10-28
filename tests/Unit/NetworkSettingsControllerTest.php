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

    public function test_blank_backup_hour_means_no_schedule(): void
    {
        $_POST['backup_scheduled_hour'] = '';

        $this->assertNull($this->invokePrivate('backupScheduledHourFromPost'));
    }

    public function test_backup_hour_zero_is_midnight_not_no_schedule(): void
    {
        $_POST['backup_scheduled_hour'] = '0';

        $this->assertSame(0, $this->invokePrivate('backupScheduledHourFromPost'));
    }

    public function test_invalid_backup_hours_mean_no_schedule(): void
    {
        foreach (['24', '-1', 'noon', '3.5'] as $value) {
            $_POST['backup_scheduled_hour'] = $value;
            $this->assertNull($this->invokePrivate('backupScheduledHourFromPost'), $value);
        }

        $_POST['backup_scheduled_hour'] = ['3'];
        $this->assertNull($this->invokePrivate('backupScheduledHourFromPost'));
    }

    public function test_backup_retention_defaults_to_thirty_and_never_drops_below_one(): void
    {
        $this->assertSame(30, $this->invokePrivate('backupRetentionDaysFromPost'));

        $_POST['backup_retention_days'] = '0';
        $this->assertSame(30, $this->invokePrivate('backupRetentionDaysFromPost'));

        $_POST['backup_retention_days'] = '7';
        $this->assertSame(7, $this->invokePrivate('backupRetentionDaysFromPost'));
    }

    /**
     * @return array<int, string>|null
     */
    private function dedicatedBucketNamesFromPost(): ?array
    {
        return $this->invokePrivate('dedicatedBucketNamesFromPost');
    }

    private function invokePrivate(string $methodName): mixed
    {
        $controller = (new ReflectionClass(NetworkSettingsController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, $methodName);
        $method->setAccessible(true);

        return $method->invoke($controller);
    }
}
