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

        /**
         * plan/07-OPEN-QUESTIONS.md #58: WordPress's image editor saves the
         * edited file under a new name before the metadata filter runs, so
         * the stored metadata still names the pre-edit original, which
         * retention had already removed.
         */
        public function test_metadata_being_saved_is_used_instead_of_the_stored_copy(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;

            $base = 'C:/site/app/public/wp-content/uploads/2026/10/';
            $__nmo_test_attachment_metadata = [
                77 => [
                    'file' => '2026/10/head.jpg',
                    'sizes' => ['thumbnail' => ['file' => 'head-150x150.jpg']],
                ],
            ];
            $__nmo_test_attachment_mime_types = [77 => 'image/jpeg'];
            $__nmo_test_existing_files = [$base . 'head-e1793308892421.jpg', $base . 'head-e1793308892421-150x150.jpg'];
            $__nmo_test_file_sizes = [$base . 'head-e1793308892421.jpg' => 500, $base . 'head-e1793308892421-150x150.jpg' => 50];

            $this->assertSame([], AttachmentFiles::forAttachment(77), 'the stored metadata names files that are gone');

            $incoming = [
                'file' => '2026/10/head-e1793308892421.jpg',
                'sizes' => ['thumbnail' => ['file' => 'head-e1793308892421-150x150.jpg']],
            ];

            $this->assertSame(
                ['2026/10/head-e1793308892421.jpg', '2026/10/head-e1793308892421-150x150.jpg'],
                array_column(AttachmentFiles::forAttachment(77, $incoming), 'relativeLocalPath')
            );
        }

        /**
         * plan/07-OPEN-QUESTIONS.md #64: WordPress keeps the pre-edit files
         * for "Restore original image". On disk they belong to the
         * attachment's files, so they are pushed and cleaned up like the rest.
         */
        public function test_wordpress_kept_originals_after_an_edit_are_listed(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;
            global $__nmo_test_post_meta;

            $base = 'C:/site/app/public/wp-content/uploads/2026/10/';
            $__nmo_test_attachment_metadata = [79 => ['file' => '2026/10/head-e1793308892421.jpg', 'sizes' => []]];
            $__nmo_test_attachment_mime_types = [79 => 'image/jpeg'];
            $__nmo_test_post_meta = [79 => ['_wp_attachment_backup_sizes' => [
                'full-orig' => ['file' => 'head.jpg'],
                'thumbnail-orig' => ['file' => 'head-150x150.jpg'],
                'medium-orig' => ['file' => 'head-300x300.jpg'],
                'bad' => ['file' => '../../wp-config.php'],
            ]]];
            $__nmo_test_existing_files = [$base . 'head-e1793308892421.jpg', $base . 'head.jpg', $base . 'head-150x150.jpg'];
            $__nmo_test_file_sizes = [$base . 'head-e1793308892421.jpg' => 5, $base . 'head.jpg' => 9, $base . 'head-150x150.jpg' => 3];

            $files = AttachmentFiles::forAttachment(79);
            $__nmo_test_post_meta = [];

            $this->assertSame(
                ['2026/10/head-e1793308892421.jpg', '2026/10/head.jpg', '2026/10/head-150x150.jpg'],
                array_column($files, 'relativeLocalPath'),
                'kept originals on disk are listed; missing and unsafe ones are not'
            );
            $this->assertSame(['original', 'derivative', 'derivative'], array_column($files, 'fileRole'));
        }

        /**
         * An edited image whose edited file was removed after it was
         * offloaded, with WordPress's originals still on disk: the state of
         * three gomotify.com attachments in December 2026 (#64).
         */
        public function test_local_files_lists_kept_originals_when_the_main_file_is_gone(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;
            global $__nmo_test_post_meta;

            $base = 'C:/site/app/public/wp-content/uploads/2026/05/';
            $__nmo_test_attachment_metadata = [80 => ['file' => '2026/05/pic-e1781633835138.jpg', 'sizes' => []]];
            $__nmo_test_attachment_mime_types = [80 => 'image/jpeg'];
            $__nmo_test_post_meta = [80 => ['_wp_attachment_backup_sizes' => ['full-orig' => ['file' => 'pic.jpg']]]];
            $__nmo_test_existing_files = [$base . 'pic.jpg'];
            $__nmo_test_file_sizes = [$base . 'pic.jpg' => 7];

            $forAttachment = AttachmentFiles::forAttachment(80);
            $local = AttachmentFiles::localFiles(80);
            $__nmo_test_post_meta = [];

            $this->assertSame([], $forAttachment, 'no local copy of the current file');
            $this->assertSame(['2026/05/pic.jpg'], array_column($local, 'relativeLocalPath'));
        }

        public function test_unsafe_file_in_incoming_metadata_falls_back_to_the_stored_copy(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_existing_files;
            global $__nmo_test_file_sizes;

            $__nmo_test_attachment_metadata = [78 => ['file' => '2026/10/safe.jpg']];
            $__nmo_test_existing_files = ['C:/site/app/public/wp-content/uploads/2026/10/safe.jpg'];
            $__nmo_test_file_sizes = ['C:/site/app/public/wp-content/uploads/2026/10/safe.jpg' => 10];

            $this->assertSame(
                ['2026/10/safe.jpg'],
                array_column(AttachmentFiles::forAttachment(78, ['file' => '../../wp-config.php']), 'relativeLocalPath')
            );
        }
    }
}
