<?php

/**
 * The plugin's cron events live in the main site's cron only, a site that
 * still has copies from before 0.2.5 drops them, and deactivation clears
 * every site (plan/07-OPEN-QUESTIONS.md #59).
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/cron-network.php
 *
 * Creates a temporary subsite and deletes it afterwards; the main site's
 * events are put back at the end, pass or fail.
 */

use NetworkMediaOffload\Support\Plugin;

if (! defined('WP_CLI') || ! WP_CLI) {
    fwrite(STDERR, "Run this through WP-CLI.\n");
    exit(1);
}
if (! is_multisite()) {
    WP_CLI::error('Needs a multisite install.');
}

require_once ABSPATH . 'wp-admin/includes/ms.php';

$hooks = ['network_media_offload_dispatch_queue', 'network_media_offload_backup_sweep', 'network_media_offload_owner_check'];
$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};
$scheduled = static function (int $blogId) use ($hooks): int {
    switch_to_blog($blogId);
    $n = count(array_filter($hooks, static fn ($h) => (bool) wp_next_scheduled($h)));
    restore_current_blog();
    return $n;
};
$oldStyleCopies = static function (int $blogId) use ($hooks): void {
    switch_to_blog($blogId);
    foreach ($hooks as $hook) {
        if (! wp_next_scheduled($hook)) {
            wp_schedule_event(time(), 'hourly', $hook);
        }
    }
    restore_current_blog();
};

$mainId = get_main_site_id();
$network = get_network();
$domain = 'nmo-cron-' . strtolower(wp_generate_password(6, false)) . '.' . $network->domain;
$siteId = 0;

try {
    $siteId = (int) wpmu_create_blog($domain, $network->path, 'NMO cron test', 1);
    $check($siteId > 0, "temporary site {$siteId} created");

    WP_CLI::log('1. A subsite drops copies scheduled before 0.2.5; the main site keeps its own');
    $oldStyleCopies($siteId);
    $check($scheduled($siteId) === 3, 'the subsite has 3 old-style copies');
    switch_to_blog($siteId);
    Plugin::instance()->boot();
    restore_current_blog();
    $check($scheduled($siteId) === 0, 'booting on the subsite cleared them');
    Plugin::instance()->boot();
    $check($scheduled($mainId) === 3, 'the main site has all 3');

    WP_CLI::log('2. Deactivation clears every site');
    $oldStyleCopies($siteId);
    Plugin::onDeactivate(true);
    $check($scheduled($mainId) === 0 && $scheduled($siteId) === 0, 'no events left on either site');
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage());
} finally {
    if ($siteId > 0) {
        wpmu_delete_blog($siteId, true);
    }
    // Back to how an active plugin runs.
    Plugin::instance()->boot();
    $check($scheduled($mainId) === 3, 'cleanup: the main site has its 3 events again');
}

$failures === 0 ? WP_CLI::success('All cron checks passed.') : WP_CLI::error("{$failures} check(s) failed.");
