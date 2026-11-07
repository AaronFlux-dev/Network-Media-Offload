<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Storage\DeliveryUrl;
use NetworkMediaOffload\Support\AttachmentRelativePath;
use NetworkMediaOffload\Support\ObjectKeyGenerator;
use NetworkMediaOffload\Support\RequestIds;
use PHPUnit\Framework\TestCase;

/**
 * plan/07-OPEN-QUESTIONS.md #56: L4, L5-L8 and I3.
 */
final class PathAndInputSafetyTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
    }

    public function test_normal_upload_paths_are_safe(): void
    {
        foreach (['2026/09/photo.jpg', 'photo.jpg', '2026/09/photo-150x150.jpg', 'sites/7/2026/09/a..b.jpg'] as $path) {
            $this->assertTrue(AttachmentRelativePath::isSafe($path), $path);
        }
    }

    public function test_paths_that_could_leave_the_uploads_folder_are_not(): void
    {
        foreach (['../wp-config.php', '2026/../../wp-config.php', '/etc/passwd', '\\\\server\\share', 'C:/Windows/x', "2026/09/a\0.jpg", '', '2026\\..\\x'] as $path) {
            $this->assertFalse(AttachmentRelativePath::isSafe($path), $path);
        }
    }

    public function test_object_keys_refuse_unsafe_paths(): void
    {
        $this->assertSame('sites/7/uploads/2026/09/a.jpg', ObjectKeyGenerator::generate('shared', 7, '2026/09/a.jpg'));
        $this->assertSame('uploads/2026/09/a.jpg', ObjectKeyGenerator::generate('dedicated', 7, '2026/09/a.jpg'));

        $this->expectException(\InvalidArgumentException::class);
        ObjectKeyGenerator::generate('shared', 7, '2026/../../../other-site/a.jpg');
    }

    public function test_object_keys_refuse_an_unknown_bucket_mode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ObjectKeyGenerator::generate('', 7, '2026/09/a.jpg');
    }

    public function test_delivery_urls_encode_each_key_segment(): void
    {
        $this->assertSame(
            'https://media.example.com/sites/7/uploads/2026/09/my%20photo%23%3F.jpg',
            DeliveryUrl::build('bucket', 'nyc3', 'media.example.com', 'sites/7/uploads/2026/09/my photo#?.jpg')
        );
        $this->assertSame(
            'https://bucket.nyc3.digitaloceanspaces.com/uploads/2026/09/a.jpg',
            DeliveryUrl::build('bucket', 'nyc3', null, 'uploads/2026/09/a.jpg')
        );
    }

    public function test_request_ids_ignore_nested_arrays_and_zero(): void
    {
        $_POST['ids'] = ['5', ['x'], '0', 'abc', '12'];

        $this->assertSame([5, 12], RequestIds::fromPost('ids'));
    }
}
