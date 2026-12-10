<?php

declare(strict_types=1);

/**
 * Bootstrap for the tests that plan/09-CODING-STANDARDS.md says
 * shouldn't need a full WordPress bootstrap (object key generation,
 * encryption, and other pure logic). Stubs just enough of the
 * WordPress function surface for those specific classes to load and
 * run standalone — this is NOT a WordPress test environment.
 */

if (! defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

if (! defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (! defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}

if (! defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

if (! function_exists('get_network_option')) {
    function get_network_option($network_id, $option, $default = false)
    {
        global $__nmo_test_network_options;

        return $__nmo_test_network_options[$option] ?? $default;
    }
}

if (! function_exists('update_network_option')) {
    function update_network_option($network_id, $option, $value)
    {
        global $__nmo_test_network_options;

        $__nmo_test_network_options[$option] = $value;

        return true;
    }
}

if (! function_exists('add_network_option')) {
    function add_network_option($network_id, $option, $value)
    {
        global $__nmo_test_network_options;

        if (array_key_exists($option, $__nmo_test_network_options)) {
            return false;
        }

        $__nmo_test_network_options[$option] = $value;

        return true;
    }
}

if (! function_exists('delete_network_option')) {
    function delete_network_option($network_id, $option)
    {
        global $__nmo_test_network_options;

        unset($__nmo_test_network_options[$option]);

        return true;
    }
}

if (! function_exists('apply_filters')) {
    // Returns the value unchanged unless a test set a callback for the
    // hook in $__nmo_test_filters.
    function apply_filters($hook, $value, ...$args)
    {
        global $__nmo_test_filters;

        return isset($__nmo_test_filters[$hook]) ? ($__nmo_test_filters[$hook])($value, ...$args) : $value;
    }
}

if (! function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field($value)
    {
        return trim(strip_tags((string) $value));
    }
}

if (! function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        if (is_array($value)) {
            return array_map('wp_unslash', $value);
        }

        return stripslashes((string) $value);
    }
}

if (! function_exists('wp_get_attachment_metadata')) {
    function wp_get_attachment_metadata($attachmentId)
    {
        global $__nmo_test_attachment_metadata;

        return $__nmo_test_attachment_metadata[(int) $attachmentId] ?? false;
    }
}

if (! function_exists('get_attached_file')) {
    function get_attached_file($attachmentId)
    {
        global $__nmo_test_attached_files;

        return $__nmo_test_attached_files[(int) $attachmentId] ?? false;
    }
}

if (! function_exists('wp_get_upload_dir')) {
    function wp_get_upload_dir()
    {
        global $__nmo_test_upload_dir;

        return $__nmo_test_upload_dir ?? [
            'basedir' => 'C:/site/app/public/wp-content/uploads',
            'baseurl' => 'http://spaces-sync.local/wp-content/uploads',
        ];
    }
}

if (! function_exists('get_post_mime_type')) {
    function get_post_mime_type($attachmentId)
    {
        global $__nmo_test_attachment_mime_types;

        return $__nmo_test_attachment_mime_types[(int) $attachmentId] ?? '';
    }
}

if (! function_exists('wp_check_filetype')) {
    function wp_check_filetype($filename)
    {
        $extension = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        $types = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'svg' => 'image/svg+xml',
            'txt' => 'text/plain',
        ];

        return [
            'ext' => $extension,
            'type' => $types[$extension] ?? '',
        ];
    }
}

if (! function_exists('wp_basename')) {
    function wp_basename($path)
    {
        return basename((string) $path);
    }
}

if (! function_exists('current_time')) {
    function current_time($type, $gmt = 0)
    {
        return $type === 'timestamp' ? strtotime('2026-09-10 00:00:00 UTC') : '2026-09-10 00:00:00';
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit($value)
    {
        return rtrim((string) $value, '/\\') . '/';
    }
}

if (! function_exists('is_admin')) {
    function is_admin()
    {
        global $__nmo_test_is_admin;

        return (bool) ($__nmo_test_is_admin ?? false);
    }
}

if (! function_exists('wp_doing_ajax')) {
    function wp_doing_ajax()
    {
        global $__nmo_test_wp_doing_ajax;

        return (bool) ($__nmo_test_wp_doing_ajax ?? false);
    }
}

if (! function_exists('wp_is_serving_rest_request')) {
    function wp_is_serving_rest_request()
    {
        global $__nmo_test_wp_is_serving_rest_request;

        return (bool) ($__nmo_test_wp_is_serving_rest_request ?? false);
    }
}

if (! function_exists('image_get_intermediate_size')) {
    function image_get_intermediate_size($post_id, $size = 'thumbnail')
    {
        global $__nmo_test_intermediate_sizes;

        $key = is_array($size)
            ? 'array:' . implode('x', array_map('intval', $size))
            : (string) $size;

        return $__nmo_test_intermediate_sizes[(int) $post_id][$key] ?? false;
    }
}

if (! function_exists('absint')) {
    function absint($maybeint)
    {
        return abs((int) $maybeint);
    }
}

// uninstall.php's per-site loop: two sites, and every call recorded in
// $__nmo_test_uninstall_calls in order.
if (! function_exists('get_sites')) {
    function get_sites($args = [])
    {
        return [1, 2];
    }
}

if (! function_exists('switch_to_blog')) {
    function switch_to_blog($blog_id)
    {
        $GLOBALS['__nmo_test_uninstall_calls'][] = ['switch_to_blog', $blog_id];

        return true;
    }
}

if (! function_exists('restore_current_blog')) {
    function restore_current_blog()
    {
        $GLOBALS['__nmo_test_uninstall_calls'][] = ['restore_current_blog'];

        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option($option)
    {
        $GLOBALS['__nmo_test_uninstall_calls'][] = ['delete_option', $option];

        return true;
    }
}

if (! function_exists('delete_post_meta_by_key')) {
    function delete_post_meta_by_key($post_meta_key)
    {
        $GLOBALS['__nmo_test_uninstall_calls'][] = ['delete_post_meta_by_key', $post_meta_key];

        return true;
    }
}

if (! function_exists('wp_normalize_path')) {
    function wp_normalize_path($path)
    {
        return (string) preg_replace('|(?<=.)/+|', '/', str_replace('\\', '/', (string) $path));
    }
}

if (! function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false)
    {
        global $__nmo_test_post_meta;

        return $__nmo_test_post_meta[(int) $post_id][$key] ?? ($single ? '' : []);
    }
}

if (! function_exists('is_multisite')) {
    function is_multisite()
    {
        return true;
    }
}

if (! function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook)
    {
        $GLOBALS['__nmo_test_uninstall_calls'][] = ['wp_clear_scheduled_hook', $hook];

        return 0;
    }
}

if (! function_exists('get_current_blog_id')) {
    function get_current_blog_id()
    {
        return 1;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';
