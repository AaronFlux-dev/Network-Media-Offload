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

if (! function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';
