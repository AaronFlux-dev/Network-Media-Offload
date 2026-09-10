<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\AttachmentRelativePath;
use PHPUnit\Framework\TestCase;

final class AttachmentRelativePathTest extends TestCase
{
    protected function tearDown(): void
    {
        global $__nmo_test_intermediate_sizes;

        $__nmo_test_intermediate_sizes = [];
    }

    public function test_array_size_uses_wordpress_selected_candidate(): void
    {
        global $__nmo_test_intermediate_sizes;

        $__nmo_test_intermediate_sizes = [
            42 => [
                'array:300x200' => [
                    'file' => 'photo-600x400.jpg',
                    'width' => 300,
                    'height' => 200,
                ],
            ],
        ];

        $candidate = AttachmentRelativePath::forRequestedSize(42, [300, 200], [
            'file' => '2026/09/photo.jpg',
        ]);

        $this->assertSame([
            'relativeLocalPath' => '2026/09/photo-600x400.jpg',
            'width' => 300,
            'height' => 200,
        ], $candidate);
    }

    public function test_named_size_uses_path_when_core_provides_it(): void
    {
        global $__nmo_test_intermediate_sizes;

        $__nmo_test_intermediate_sizes = [
            42 => [
                'medium' => [
                    'file' => 'photo-300x200.jpg',
                    'path' => '2026\\09\\photo-300x200.jpg',
                    'width' => 300,
                    'height' => 200,
                ],
            ],
        ];

        $candidate = AttachmentRelativePath::forRequestedSize(42, 'medium', [
            'file' => '2026/09/photo.jpg',
        ]);

        $this->assertSame([
            'relativeLocalPath' => '2026/09/photo-300x200.jpg',
            'width' => 300,
            'height' => 200,
        ], $candidate);
    }

    public function test_missing_candidate_returns_null(): void
    {
        $this->assertNull(AttachmentRelativePath::forRequestedSize(42, [123, 456], [
            'file' => '2026/09/photo.jpg',
        ]));
    }
}
