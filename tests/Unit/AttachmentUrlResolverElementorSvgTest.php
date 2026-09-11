<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services {
    function get_post_mime_type($attachmentId)
    {
        global $__nmo_test_attachment_mime_types;

        return $__nmo_test_attachment_mime_types[(int) $attachmentId] ?? '';
    }

    function get_current_blog_id(): int
    {
        return 7;
    }

    function wp_get_upload_dir(): array
    {
        return [
            'basedir' => 'C:/site/app/public/wp-content/uploads',
            'baseurl' => 'http://spaces-sync.local/wp-content/uploads',
        ];
    }

    function file_exists(string $path): bool
    {
        global $__nmo_test_existing_files;

        return in_array(str_replace('\\', '/', $path), $__nmo_test_existing_files ?? [], true);
    }

    function wp_remote_get(string $url, array $args = [])
    {
        global $__nmo_test_remote_gets, $__nmo_test_remote_responses;

        $__nmo_test_remote_gets[] = [$url, $args];

        return $__nmo_test_remote_responses[$url] ?? [
            'response' => ['code' => 404],
            'body' => '',
        ];
    }

    function is_wp_error($value): bool
    {
        return false;
    }

    function wp_remote_retrieve_response_code($response): int
    {
        return (int) ($response['response']['code'] ?? 0);
    }

    function wp_remote_retrieve_body($response): string
    {
        return (string) ($response['body'] ?? '');
    }
}

namespace NetworkMediaOffload\Support {
    function wp_get_attachment_metadata(int $attachmentId)
    {
        global $__nmo_test_attachment_metadata;

        return $__nmo_test_attachment_metadata[$attachmentId] ?? false;
    }

    function get_attached_file(int $attachmentId)
    {
        global $__nmo_test_attached_files;

        return $__nmo_test_attached_files[$attachmentId] ?? false;
    }

    function wp_get_upload_dir(): array
    {
        return [
            'basedir' => 'C:/site/app/public/wp-content/uploads',
            'baseurl' => 'http://spaces-sync.local/wp-content/uploads',
        ];
    }
}

namespace NetworkMediaOffload\Tests\Unit {
    use NetworkMediaOffload\Services\AttachmentUrlResolver;
    use PHPUnit\Framework\TestCase;

    final class AttachmentUrlResolverElementorSvgTest extends TestCase
    {
        protected function setUp(): void
        {
            global $wpdb;
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_attached_files;
            global $__nmo_test_existing_files;
            global $__nmo_test_remote_gets;
            global $__nmo_test_remote_responses;

            $wpdb = new class {
                public string $base_prefix = 'wp_';

                public function prepare(string $query, ...$args): string
                {
                    return $query;
                }

                public function get_row(string $query, $output)
                {
                    if (str_contains($query, 'network_media_network_settings')) {
                        return [
                            'region' => 'nyc3',
                            'access_key' => '',
                            'secret_key' => '',
                            'bucket_mode' => 'shared',
                            'shared_bucket_name' => 'media-bucket',
                            'shared_delivery_domain' => null,
                            'delete_remote_on_attachment_delete' => 0,
                            'remove_data_on_uninstall' => 0,
                            'updated_at' => null,
                        ];
                    }

                    if (str_contains($query, 'network_media_object_files')) {
                        return [
                            'id' => 22,
                            'media_object_id' => 11,
                            'revision' => 1,
                            'relative_local_path' => '2025/09/icon.svg',
                            'object_key' => 'sites/7/uploads/2025/09/icon.svg',
                            'bucket_name' => 'media-bucket',
                            'delivery_domain' => null,
                            'file_role' => 'original',
                            'mime_type' => 'image/svg+xml',
                            'expected_size' => 77,
                            'remote_size' => 77,
                            'etag' => 'abc',
                            'checksum' => 'abc',
                            'status' => 'verified',
                            'verified_at' => '2026-09-11 00:00:00',
                        ];
                    }

                    if (str_contains($query, 'network_media_objects')) {
                        return [
                            'id' => 11,
                            'blog_id' => 7,
                            'attachment_id' => 42,
                            'current_revision' => 1,
                            'status' => 'offloaded',
                            'offloaded_at' => '2026-09-11 00:00:00',
                            'verified_at' => '2026-09-11 00:00:00',
                            'last_error_code' => null,
                            'last_error_message' => null,
                            'has_local_copy' => 0,
                        ];
                    }

                    return null;
                }
            };

            $__nmo_test_attachment_metadata = [
                42 => ['file' => '2025/09/icon.svg'],
            ];
            $__nmo_test_attachment_mime_types = [
                42 => 'image/svg+xml',
            ];
            $__nmo_test_attached_files = [
                42 => 'C:/site/app/public/wp-content/uploads/2025/09/icon.svg',
            ];
            $__nmo_test_existing_files = [];
            $__nmo_test_remote_gets = [];
            $__nmo_test_remote_responses = [
                'https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg' => [
                    'response' => ['code' => 200],
                    'body' => '<svg viewBox="0 0 10 10"><path d="M0 0h10v10z"/></svg>',
                ],
            ];
        }

        protected function tearDown(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_attached_files;
            global $__nmo_test_existing_files;
            global $__nmo_test_remote_gets;
            global $__nmo_test_remote_responses;

            $__nmo_test_attachment_metadata = [];
            $__nmo_test_attachment_mime_types = [];
            $__nmo_test_attached_files = [];
            $__nmo_test_existing_files = [];
            $__nmo_test_remote_gets = [];
            $__nmo_test_remote_responses = [];
        }

        public function test_elementor_inline_svg_meta_is_loaded_from_verified_offloaded_svg(): void
        {
            $svg = (new AttachmentUrlResolver())->filterElementorInlineSvgMeta(
                null,
                42,
                '_elementor_inline_svg',
                true,
                'post'
            );

            $this->assertSame('<svg viewBox="0 0 10 10"><path d="M0 0h10v10z"/></svg>', $svg);
        }

        public function test_other_meta_keys_are_not_intercepted(): void
        {
            global $__nmo_test_remote_gets;

            $value = (new AttachmentUrlResolver())->filterElementorInlineSvgMeta(
                null,
                42,
                '_thumbnail_id',
                true,
                'post'
            );

            $this->assertNull($value);
            $this->assertSame([], $__nmo_test_remote_gets);
        }

        public function test_existing_local_svg_is_left_to_elementor(): void
        {
            global $__nmo_test_existing_files;
            global $__nmo_test_remote_gets;

            $__nmo_test_existing_files = [
                'C:/site/app/public/wp-content/uploads/2025/09/icon.svg',
            ];

            $value = (new AttachmentUrlResolver())->filterElementorInlineSvgMeta(
                null,
                42,
                '_elementor_inline_svg',
                true,
                'post'
            );

            $this->assertNull($value);
            $this->assertSame([], $__nmo_test_remote_gets);
        }
    }
}
