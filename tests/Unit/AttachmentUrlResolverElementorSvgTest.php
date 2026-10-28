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

    function wp_styles()
    {
        global $__nmo_test_wp_styles;

        return $__nmo_test_wp_styles;
    }

    function wp_remote_retrieve_response_code($response): int
    {
        return (int) ($response['response']['code'] ?? 0);
    }

    function wp_remote_retrieve_body($response): string
    {
        return (string) ($response['body'] ?? '');
    }

    function is_404(): bool
    {
        global $__nmo_test_is_404;

        return (bool) ($__nmo_test_is_404 ?? false);
    }

    function wp_parse_url($url, $component = -1)
    {
        return parse_url((string) $url, $component);
    }

    final class RedirectStopException extends \RuntimeException
    {
    }

    function wp_redirect(string $location, int $status = 302): bool
    {
        global $__nmo_test_redirects;

        $__nmo_test_redirects[] = [$location, $status];

        throw new RedirectStopException();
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

namespace Elementor {
    final class Plugin
    {
        public static $instance = null;
    }
}

namespace NetworkMediaOffload\Tests\Unit {
    use NetworkMediaOffload\Services\AttachmentUrlResolver;
    use NetworkMediaOffload\Services\RedirectStopException;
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
            global $__nmo_test_site_settings_row;
            global $__nmo_test_is_admin;
            global $__nmo_test_wp_doing_ajax;
            global $__nmo_test_wp_is_serving_rest_request;
            global $__nmo_test_wp_styles;
            global $__nmo_test_is_404;
            global $__nmo_test_redirects;

            $wpdb = new class {
                public string $base_prefix = 'wp_';
                /** @var array<int, mixed> */
                public array $lastPrepareArgs = [];

                public function prepare(string $query, ...$args): string
                {
                    $this->lastPrepareArgs = $args;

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
                            'backup_bucket_name' => '',
                            'backup_retention_days' => 30,
                            'backup_scheduled_hour' => null,
                            'updated_at' => null,
                        ];
                    }

                    if (str_contains($query, 'network_media_site_settings')) {
                        global $__nmo_test_site_settings_row;

                        return $__nmo_test_site_settings_row;
                    }

                    if (str_contains($query, 'network_media_object_files')) {
                        $relativePath = end($this->lastPrepareArgs);

                        if ($relativePath !== '2025/09/icon.svg') {
                            return null;
                        }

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
                        if (($this->lastPrepareArgs[1] ?? null) !== 42) {
                            return null;
                        }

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
            $__nmo_test_site_settings_row = null;
            $__nmo_test_remote_responses = [
                'https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg' => [
                    'response' => ['code' => 200],
                    'body' => '<svg viewBox="0 0 10 10"><path d="M0 0h10v10z"/></svg>',
                ],
            ];
            $__nmo_test_is_admin = false;
            $__nmo_test_wp_doing_ajax = false;
            $__nmo_test_wp_is_serving_rest_request = false;
            $__nmo_test_wp_styles = null;
            $__nmo_test_is_404 = false;
            $__nmo_test_redirects = [];
            \Elementor\Plugin::$instance = null;
        }

        protected function tearDown(): void
        {
            global $__nmo_test_attachment_metadata;
            global $__nmo_test_attachment_mime_types;
            global $__nmo_test_attached_files;
            global $__nmo_test_existing_files;
            global $__nmo_test_remote_gets;
            global $__nmo_test_remote_responses;
            global $__nmo_test_site_settings_row;
            global $__nmo_test_is_admin;
            global $__nmo_test_wp_doing_ajax;
            global $__nmo_test_wp_is_serving_rest_request;
            global $__nmo_test_wp_styles;
            global $__nmo_test_is_404;
            global $__nmo_test_redirects;

            $__nmo_test_attachment_metadata = [];
            $__nmo_test_attachment_mime_types = [];
            $__nmo_test_attached_files = [];
            $__nmo_test_existing_files = [];
            $__nmo_test_remote_gets = [];
            $__nmo_test_remote_responses = [];
            $__nmo_test_site_settings_row = null;
            $__nmo_test_is_admin = false;
            $__nmo_test_wp_doing_ajax = false;
            $__nmo_test_wp_is_serving_rest_request = false;
            $__nmo_test_wp_styles = null;
            $__nmo_test_is_404 = false;
            $__nmo_test_redirects = [];
            \Elementor\Plugin::$instance = null;
            unset($_SERVER['REQUEST_URI']);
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

        public function test_content_uploads_urls_are_rewritten_to_verified_offloaded_urls(): void
        {
            $content = '<a href="http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg?download=1">Download</a>'
                . '<script>const icon = "http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg";</script>';

            $rewritten = (new AttachmentUrlResolver())->filterContent($content);

            $this->assertSame(
                '<a href="https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg?download=1">Download</a>'
                . '<script>const icon = "https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg";</script>',
                $rewritten
            );
        }

        public function test_root_relative_uploads_urls_are_rewritten(): void
        {
            $content = '<a href="/wp-content/uploads/2025/09/icon.svg#download">Download</a>';

            $this->assertSame(
                '<a href="https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg#download">Download</a>',
                (new AttachmentUrlResolver())->filterContent($content)
            );
        }

        public function test_absolute_uploads_urls_do_not_need_to_match_current_domain(): void
        {
            $content = '<a href="https://cdn.example.test/site/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame(
                '<a href="https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg">Download</a>',
                (new AttachmentUrlResolver())->filterContent($content)
            );
        }

        public function test_escaped_javascript_uploads_urls_are_rewritten(): void
        {
            $content = '<script>const icon = "http:\/\/spaces-sync.local\/wp-content\/uploads\/2025\/09\/icon.svg?download=1";</script>';

            $rewritten = (new AttachmentUrlResolver())->filterContent($content);

            $this->assertSame(
                '<script>const icon = "https:\/\/media-bucket.nyc3.digitaloceanspaces.com\/sites\/7\/uploads\/2025\/09\/icon.svg?download=1";</script>',
                $rewritten
            );
        }

        public function test_content_uploads_urls_are_left_alone_while_local_file_exists(): void
        {
            global $__nmo_test_existing_files;

            $__nmo_test_existing_files = [
                'C:/site/app/public/wp-content/uploads/2025/09/icon.svg',
            ];

            $content = '<a href="http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_when_setting_is_disabled(): void
        {
            global $__nmo_test_site_settings_row;

            $__nmo_test_site_settings_row = [
                'blog_id' => 7,
                'dedicated_bucket_name' => '',
                'dedicated_delivery_domain' => null,
                'retention_policy' => 'remove_after_verified',
                'enabled' => 1,
                'rewrite_embedded_upload_urls' => 0,
            ];

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_in_admin_context(): void
        {
            global $__nmo_test_is_admin;

            $__nmo_test_is_admin = true;

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_during_ajax(): void
        {
            global $__nmo_test_wp_doing_ajax;

            $__nmo_test_wp_doing_ajax = true;

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_during_rest_request(): void
        {
            global $__nmo_test_wp_is_serving_rest_request;

            $__nmo_test_wp_is_serving_rest_request = true;

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_in_elementor_editor_context(): void
        {
            \Elementor\Plugin::$instance = (object) [
                'editor' => new class {
                    public function is_edit_mode(): bool
                    {
                        return true;
                    }
                },
            ];

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_content_uploads_urls_are_left_alone_in_elementor_preview_context(): void
        {
            \Elementor\Plugin::$instance = (object) [
                'editor' => new class {
                    public function is_edit_mode(): bool
                    {
                        return false;
                    }
                },
                'preview' => new class {
                    public function is_preview_mode(): bool
                    {
                        return true;
                    }
                },
            ];

            $content = '<a href="/wp-content/uploads/2025/09/icon.svg">Download</a>';

            $this->assertSame($content, (new AttachmentUrlResolver())->filterContent($content));
        }

        public function test_elementor_custom_fonts_inline_style_urls_are_rewritten(): void
        {
            global $__nmo_test_wp_styles;

            $__nmo_test_wp_styles = (object) [
                'registered' => [
                    'elementor-pro-custom-fonts' => (object) [
                        'extra' => [
                            'after' => [
                                "@font-face{font-family:\"My Font\";"
                                    . "src:url('http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg') format('woff2');}",
                                "@font-face{font-family:\"Other Font\";"
                                    . "src:url(http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg) format('woff2');}",
                            ],
                        ],
                    ],
                ],
            ];

            (new AttachmentUrlResolver())->rewriteElementorCustomFontsInlineStyle();

            $this->assertSame(
                [
                    "@font-face{font-family:\"My Font\";"
                        . "src:url('https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg') format('woff2');}",
                    "@font-face{font-family:\"Other Font\";"
                        . "src:url(https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg) format('woff2');}",
                ],
                $__nmo_test_wp_styles->registered['elementor-pro-custom-fonts']->extra['after']
            );
        }

        public function test_elementor_custom_fonts_inline_style_left_alone_when_handle_not_registered(): void
        {
            global $__nmo_test_wp_styles;

            $__nmo_test_wp_styles = (object) ['registered' => []];

            (new AttachmentUrlResolver())->rewriteElementorCustomFontsInlineStyle();

            $this->assertSame([], $__nmo_test_wp_styles->registered);
        }

        public function test_elementor_custom_fonts_inline_style_left_alone_when_setting_is_disabled(): void
        {
            global $__nmo_test_wp_styles;
            global $__nmo_test_site_settings_row;

            $__nmo_test_site_settings_row = [
                'blog_id' => 7,
                'dedicated_bucket_name' => '',
                'dedicated_delivery_domain' => null,
                'retention_policy' => 'remove_after_verified',
                'enabled' => 1,
                'rewrite_embedded_upload_urls' => 0,
            ];

            $css = "@font-face{src:url('http://spaces-sync.local/wp-content/uploads/2025/09/icon.svg');}";
            $__nmo_test_wp_styles = (object) [
                'registered' => [
                    'elementor-pro-custom-fonts' => (object) ['extra' => ['after' => [$css]]],
                ],
            ];

            (new AttachmentUrlResolver())->rewriteElementorCustomFontsInlineStyle();

            $this->assertSame(
                [$css],
                $__nmo_test_wp_styles->registered['elementor-pro-custom-fonts']->extra['after']
            );
        }

        public function test_404_on_missing_upload_redirects_to_bucket_url(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects;

            $__nmo_test_is_404 = true;
            $_SERVER['REQUEST_URI'] = '/wp-content/uploads/2025/09/icon.svg';

            try {
                (new AttachmentUrlResolver())->redirectMissingUploadToBucket();
                $this->fail('Expected redirectMissingUploadToBucket() to redirect and stop execution.');
            } catch (RedirectStopException) {
                // expected — the real method calls exit() right after wp_redirect()
            }

            $this->assertSame(
                [['https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg', 302]],
                $__nmo_test_redirects
            );
        }

        public function test_404_with_query_string_still_matches(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects;

            $__nmo_test_is_404 = true;
            $_SERVER['REQUEST_URI'] = '/wp-content/uploads/2025/09/icon.svg?ver=5';

            try {
                (new AttachmentUrlResolver())->redirectMissingUploadToBucket();
                $this->fail('Expected redirectMissingUploadToBucket() to redirect and stop execution.');
            } catch (RedirectStopException) {
                // expected
            }

            $this->assertSame(
                [['https://media-bucket.nyc3.digitaloceanspaces.com/sites/7/uploads/2025/09/icon.svg', 302]],
                $__nmo_test_redirects
            );
        }

        public function test_non_404_requests_are_left_alone(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects;

            $__nmo_test_is_404 = false;
            $_SERVER['REQUEST_URI'] = '/wp-content/uploads/2025/09/icon.svg';

            (new AttachmentUrlResolver())->redirectMissingUploadToBucket();

            $this->assertSame([], $__nmo_test_redirects);
        }

        public function test_404_outside_uploads_path_is_left_alone(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects;

            $__nmo_test_is_404 = true;
            $_SERVER['REQUEST_URI'] = '/some/other/page';

            (new AttachmentUrlResolver())->redirectMissingUploadToBucket();

            $this->assertSame([], $__nmo_test_redirects);
        }

        public function test_404_for_untracked_upload_path_is_left_alone(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects;

            $__nmo_test_is_404 = true;
            $_SERVER['REQUEST_URI'] = '/wp-content/uploads/2025/09/unknown.jpg';

            (new AttachmentUrlResolver())->redirectMissingUploadToBucket();

            $this->assertSame([], $__nmo_test_redirects);
        }

        public function test_404_with_local_file_present_is_left_alone(): void
        {
            global $__nmo_test_is_404, $__nmo_test_redirects, $__nmo_test_existing_files;

            $__nmo_test_existing_files = [
                'C:/site/app/public/wp-content/uploads/2025/09/icon.svg',
            ];
            $__nmo_test_is_404 = true;
            $_SERVER['REQUEST_URI'] = '/wp-content/uploads/2025/09/icon.svg';

            (new AttachmentUrlResolver())->redirectMissingUploadToBucket();

            $this->assertSame([], $__nmo_test_redirects);
        }
    }
}
