<?php
/**
 * Plugin Name:       Network Media Offload
 * Plugin URI:        https://github.com/network-media-offload/network-media-offload
 * Description:       Pushes WordPress Media Library files to DigitalOcean Spaces, safely, across a WordPress Multisite network.
 * Version:           0.1.2
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Network:           true
 * Author:            Network Media Offload
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       network-media-offload
 */

declare(strict_types=1);

namespace NetworkMediaOffload;

if (! defined('ABSPATH')) {
    exit;
}

define('NETWORK_MEDIA_OFFLOAD_VERSION', '0.1.2');
define('NETWORK_MEDIA_OFFLOAD_FILE', __FILE__);
define('NETWORK_MEDIA_OFFLOAD_PATH', __DIR__ . '/');
define('NETWORK_MEDIA_OFFLOAD_URL', plugin_dir_url(__FILE__));

if (! is_multisite()) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>' .
            esc_html__('Network Media Offload requires WordPress Multisite.', 'network-media-offload') .
            '</p></div>';
    });

    return;
}

$network_media_offload_autoloader = NETWORK_MEDIA_OFFLOAD_PATH . 'vendor/autoload.php';

if (! file_exists($network_media_offload_autoloader)) {
    add_action('network_admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>' .
            esc_html__('Network Media Offload cannot start: run "composer install" in the plugin directory.', 'network-media-offload') .
            '</p></div>';
    });

    return;
}

require_once $network_media_offload_autoloader;

register_activation_hook(__FILE__, [Support\Plugin::class, 'onActivate']);
register_deactivation_hook(__FILE__, [Support\Plugin::class, 'onDeactivate']);

add_action('plugins_loaded', static function (): void {
    Support\Plugin::instance()->boot();
});
