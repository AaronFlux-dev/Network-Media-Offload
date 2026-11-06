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

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Persistence\Tables;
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
