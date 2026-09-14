<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support {
    function file_exists(string $path): bool
    {
        global $__nmo_test_existing_files;

        return in_array(str_replace('\\', '/', $path), $__nmo_test_existing_files ?? [], true);
    }

    function filesize(string $path): int
    {
        global $__nmo_test_file_sizes;

        return $__nmo_test_file_sizes[str_replace('\\', '/', $path)] ?? 0;
    }
}

namespace NetworkMediaOffload\Tests\Unit {
    use NetworkMediaOffload\Support\AttachmentFiles;
    use PHPUnit\Framework\TestCase;

    final class AttachmentFilesTest extends TestCase
    {
        protected function tearDown(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;
            global $__nmo_test_upload_dir;

            $__nmo_test_attachment_metadata = [];
            $__nmo_test_attachment_mime_types = [];
            $__nmo_test_existing_files = [];
            $__nmo_test_file_sizes = [];
            $__nmo_test_upload_dir = null;
        }

        public function test_scaled_images_include_wordpress_original_image_file(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;

            $__nmo_test_attachment_metadata = [
                42 => [
                    'file' => '2026/03/photo-scaled.png',
                    'original_image' => 'photo.png',
                    'sizes' => [
                        'medium' => [
                            'file' => 'photo-300x225.png',
                            'mime-type' => 'image/png',
                        ],
                    ],
                ],
            ];
            $__nmo_test_attachment_mime_types = [
                42 => 'image/png',
            ];
            $__nmo_test_existing_files = [
                'C:/site/app/public/wp-content/uploads/2026/03/photo-scaled.png',
                'C:/site/app/public/wp-content/uploads/2026/03/photo.png',
                'C:/site/app/public/wp-content/uploads/2026/03/photo-300x225.png',
            ];
            $__nmo_test_file_sizes = [
                'C:/site/app/public/wp-content/uploads/2026/03/photo-scaled.png' => 1000,
                'C:/site/app/public/wp-content/uploads/2026/03/photo.png' => 2000,
                'C:/site/app/public/wp-content/uploads/2026/03/photo-300x225.png' => 300,
            ];

            $files = AttachmentFiles::forAttachment(42);

            $this->assertSame([
                [
                    'relativeLocalPath' => '2026/03/photo-scaled.png',
                    'absoluteLocalPath' => 'C:/site/app/public/wp-content/uploads/2026/03/photo-scaled.png',
                    'fileRole' => 'original',
                    'mimeType' => 'image/png',
                    'size' => 1000,
                ],
                [
                    'relativeLocalPath' => '2026/03/photo.png',
                    'absoluteLocalPath' => 'C:/site/app/public/wp-content/uploads/2026/03/photo.png',
                    'fileRole' => 'derivative',
                    'mimeType' => 'image/png',
                    'size' => 2000,
                ],
                [
                    'relativeLocalPath' => '2026/03/photo-300x225.png',
                    'absoluteLocalPath' => 'C:/site/app/public/wp-content/uploads/2026/03/photo-300x225.png',
                    'fileRole' => 'derivative',
                    'mimeType' => 'image/png',
                    'size' => 300,
                ],
            ], $files);
        }
    }
}
