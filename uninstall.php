<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$network_media_offload_autoloader = __DIR__ . '/vendor/autoload.php';

if (! file_exists($network_media_offload_autoloader)) {
    return;
}

require_once $network_media_offload_autoloader;

use NetworkMediaOffload\Admin\NewSiteNotice;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Support\OffloadLocationMeta;
use NetworkMediaOffload\Support\RunState;
use NetworkMediaOffload\Support\Secrets;

// Only ever destroys data if the network admin explicitly opted into
// "Remove all plugin data if this plugin is deleted" — default is off,
// same as every other destructive action in this plugin (Safety Rule
// 8). See plan/07-OPEN-QUESTIONS.md #9.
if (! (new NetworkSettingsRepository())->get()->removeDataOnUninstall) {
    return;
}

global $wpdb;

// These are network-wide tables (base_prefix, not per-site prefix) —
// one DROP each covers the whole network, not once per site.
foreach ([
    Tables::bucketState(),
    Tables::backupRuns(),
    Tables::jobs(),
    Tables::objectFiles(),
    Tables::objects(),
    Tables::siteSettings(),
    Tables::networkSettings(),
] as $table) {
    $wpdb->query('DROP TABLE IF EXISTS ' . $table); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

delete_network_option(null, Schema::DB_VERSION_OPTION);
delete_network_option(null, Secrets::KEY_OPTION);
delete_network_option(null, 'network_media_offload_backup_history_reset_at');

// Progress left by a batch, audit, restore or backup still running.
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
    $wpdb->esc_like(RunState::OPTION_PREFIX) . '%'
));

// Short-lived messages and caches. They expire on their own, but
// without a persistent object cache the expired rows would stay until
// WordPress's daily cleanup.
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
    $wpdb->esc_like('_site_transient_network_media_offload_') . '%',
    $wpdb->esc_like('_site_transient_timeout_network_media_offload_') . '%'
));

// Per-site records: the new-site setup notice flag, the "push existing
// media" preview cache, and each attachment's offload location
// (plan/07-OPEN-QUESTIONS.md #34).
foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $network_media_offload_blog_id) {
    switch_to_blog((int) $network_media_offload_blog_id);

    delete_option(NewSiteNotice::OPTION);
    delete_post_meta_by_key(OffloadLocationMeta::META_KEY);
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_network_media_offload_') . '%',
        $wpdb->esc_like('_transient_timeout_network_media_offload_') . '%'
    ));

    restore_current_blog();
}
