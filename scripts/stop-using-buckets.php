<?php

/**
 * Moves every site back to serving media from its own server
 * (plan/07-OPEN-QUESTIONS.md #63).
 *
 *   wp eval-file wp-content/plugins/network-media-offload/scripts/stop-using-buckets.php [execute]
 *
 * Dry run by default: reports what each step would do. With `execute`:
 *   1. every site: automatic offloading off, keep local files;
 *   2. "Pull media back to server" on every site;
 *   3. every verified file of every offloaded attachment is checked on
 *      disk by size and MD5. Anything missing or different stops the
 *      script here, before any URL is rewritten;
 *   4. bucket URLs saved in content (post content, Elementor data,
 *      options) are rewritten to the local upload URLs, plain and
 *      JSON-escaped, skipping this plugin's own tables and `guid` (#62);
 *   5. Elementor CSS is regenerated and caches are flushed.
 * The bucket copies and backups are not touched. Deactivating the plugin
 * afterwards is left to you; the script prints how.
 */

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Services\PullMediaService;
use NetworkMediaOffload\Storage\DeliveryUrl;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/stop-using-buckets.php\n");
    exit(1);
}

if (! defined('WP_CLI') || ! WP_CLI) {
    wp_die('Run this script through WP-CLI.');
}

if (! class_exists(PullMediaService::class)) {
    WP_CLI::error('Network Media Offload classes are not loaded. Make sure the plugin is active.');
}

$execute = false;
foreach ((isset($args) && is_array($args)) ? $args : [] as $arg) {
    if (in_array($arg, ['execute', '--execute'], true)) {
        $execute = true;
        continue;
    }
    WP_CLI::error("Unknown argument: {$arg}");
}

global $wpdb;
$network = (new NetworkSettingsRepository())->get();
$siteRepo = new SiteSettingsRepository();
$pull = new PullMediaService();
$blogIds = array_map('intval', get_sites(['fields' => 'ids', 'number' => 0]));

$offloadedFiles = static function (int $blogId) use ($wpdb): array {
    return $wpdb->get_results($wpdb->prepare(
        'SELECT f.relative_local_path, f.object_key, f.bucket_name, f.delivery_domain, f.expected_size, f.checksum, o.attachment_id
         FROM ' . Tables::objectFiles() . ' f
         JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id AND o.current_revision = f.revision
         WHERE o.blog_id = %d AND o.status = 'offloaded' AND f.status = 'verified'",
        $blogId
    ), ARRAY_A);
};

// Bucket URL prefix => local upload URL prefix, from the current files of
// offloaded attachments only: exactly the files step 2 pulls and step 3
// verifies. The key prefix is each object key minus its relative path.
$urlMap = static function () use ($blogIds, $wpdb, $network): array {
    $map = [];
    foreach ($blogIds as $blogId) {
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT f.bucket_name, f.delivery_domain, f.object_key, f.relative_local_path FROM ' . Tables::objectFiles() . ' f
             JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id AND o.current_revision = f.revision
             WHERE o.blog_id = %d AND o.status = 'offloaded' AND f.status = 'verified' AND f.bucket_name <> ''",
            $blogId
        ), ARRAY_A);
        // The site's own domain plus its uploads path: under WP-CLI,
        // wp_get_upload_dir() can report the main site's domain for a subsite.
        switch_to_blog($blogId);
        $uploadsPath = (string) wp_parse_url(wp_get_upload_dir()['baseurl'], PHP_URL_PATH);
        $local = untrailingslashit(get_site_url($blogId)) . trailingslashit($uploadsPath);
        restore_current_blog();
        foreach ($rows as $r) {
            if (! str_ends_with($r['object_key'], $r['relative_local_path'])) {
                continue;
            }
            $keyPrefix = substr($r['object_key'], 0, -strlen($r['relative_local_path']));
            $bucketPrefix = DeliveryUrl::build($r['bucket_name'], $network->region, $r['delivery_domain'], rtrim($keyPrefix, '/')) . '/';
            $map[$bucketPrefix] = $local;
        }
    }
    return $map;
};

$searchReplace = static function (string $from, string $to, bool $dryRun): int {
    $skipTables = implode(',', [
        Tables::objects(), Tables::objectFiles(), Tables::jobs(), Tables::networkSettings(),
        Tables::siteSettings(), Tables::backupRuns(), Tables::bucketState(),
    ]);
    // Run inside this process: no shell, so no quoting differences between
    // Linux and Windows. WP-CLI's own argument parser reads the quotes.
    $quote = static fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'";
    $command = sprintf(
        'search-replace %s %s --network --all-tables --skip-tables=%s --skip-columns=guid --format=count%s',
        $quote($from),
        $quote($to),
        $quote($skipTables),
        $dryRun ? ' --dry-run' : ''
    );
    $result = WP_CLI::runcommand($command, ['return' => 'all', 'exit_error' => false, 'launch' => false]);
    if ($result->return_code !== 0) {
        WP_CLI::warning("search-replace failed for {$from}: " . trim($result->stderr));
        return -1;
    }
    return (int) trim($result->stdout);
};

WP_CLI::log(($execute ? 'EXECUTE' : 'DRY RUN') . ': stop using buckets on ' . count($blogIds) . ' site(s)');

// 1. Settings.
WP_CLI::log('1. Site settings: automatic offloading off, keep local files');
foreach ($blogIds as $blogId) {
    $s = $siteRepo->get($blogId);
    $line = sprintf('   site %d: enabled=%s retention=%s', $blogId, var_export($s->enabled, true), $s->retentionPolicy);
    if ($execute && ($s->enabled || $s->retentionPolicy !== 'keep_permanently')) {
        $ok = $siteRepo->saveSiteAdminSettings($blogId, 'keep_permanently', false, $s->rewriteEmbeddedUploadUrls);
        $line .= $ok ? ' -> off, keep local files' : ' -> SAVE FAILED';
    }
    WP_CLI::log($line);
}

// 2. Pull.
WP_CLI::log('2. Pull media back to server');
foreach ($blogIds as $blogId) {
    $ids = array_map(static fn (array $c): int => (int) $c['id'], $pull->candidates($blogId));
    if ($ids === [] || ! $execute) {
        WP_CLI::log(sprintf('   site %d: %d attachment(s) %s', $blogId, count($ids), $execute ? 'to pull' : 'would be pulled'));
        continue;
    }
    $progress = $pull->start($blogId, $ids);
    $started = time();
    while (is_array($progress) && empty($progress['done']) && time() - $started < 5400) {
        $progress = $pull->tick($blogId);
    }
    WP_CLI::log(sprintf('   site %d: %s', $blogId, wp_json_encode($progress)));
}

// 3. Verify.
WP_CLI::log('3. Every verified file on disk with the same size and MD5');
$problems = [];
$checked = 0;
foreach ($blogIds as $blogId) {
    switch_to_blog($blogId);
    $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
    foreach ($offloadedFiles($blogId) as $r) {
        $checked++;
        $path = $basedir . $r['relative_local_path'];
        if (! is_file($path)) {
            $problems[] = "site {$blogId} att {$r['attachment_id']}: missing {$r['relative_local_path']}";
        } elseif ($r['expected_size'] !== null && (int) $r['expected_size'] !== filesize($path)) {
            $problems[] = "site {$blogId} att {$r['attachment_id']}: size differs {$r['relative_local_path']}";
        } elseif ($r['checksum'] && md5_file($path) !== $r['checksum']) {
            $problems[] = "site {$blogId} att {$r['attachment_id']}: md5 differs {$r['relative_local_path']}";
        }
    }
    restore_current_blog();
}
WP_CLI::log(sprintf('   %d file(s) checked, %d problem(s)%s', $checked, count($problems), $execute ? '' : ' (dry run: nothing was pulled, so files still in the bucket count as missing)'));
foreach (array_slice($problems, 0, 20) as $p) {
    WP_CLI::log('   ' . $p);
}
if ($execute && $problems !== []) {
    WP_CLI::error('Stopped before rewriting any URL: the files above are not all on this server. Fix or pull them, then run again.');
}

// 4. Stored bucket URLs.
WP_CLI::log('4. Bucket URLs saved in content -> local upload URLs');
$escape = static fn (string $url): string => str_replace('/', '\/', $url);
$total = 0;
foreach ($urlMap() as $bucketPrefix => $localPrefix) {
    foreach ([[$bucketPrefix, $localPrefix], [$escape($bucketPrefix), $escape($localPrefix)]] as [$from, $to]) {
        $n = $searchReplace($from, $to, ! $execute);
        $total += max(0, $n);
        WP_CLI::log(sprintf('   %s -> %s: %s', $from, $to, $n < 0 ? 'FAILED' : $n . ($execute ? ' replaced' : ' to replace')));
    }
}

// 5. Caches.
if ($execute) {
    WP_CLI::log('5. Elementor CSS and caches');
    if (defined('ELEMENTOR_VERSION')) {
        $r = WP_CLI::runcommand('elementor flush-css --regenerate --network', ['return' => 'all', 'exit_error' => false, 'launch' => false]);
        WP_CLI::log('   Elementor CSS: ' . ($r->return_code === 0 ? 'regenerated' : 'FAILED ' . trim($r->stderr)));
    }
    wp_cache_flush();
    WP_CLI::log('   object cache flushed');
    if (class_exists('Breeze_PurgeCache')) {
        $r = WP_CLI::runcommand('breeze purge --cache=all', ['return' => 'all', 'exit_error' => false, 'launch' => false]);
        WP_CLI::log('   Breeze: ' . ($r->return_code === 0 ? 'purged' : 'FAILED'));
    }
}

WP_CLI::log('');
if (! $execute) {
    WP_CLI::success('Dry run only. Add execute to apply.');
    return;
}
WP_CLI::log('Next, if you are done with the buckets: wp plugin deactivate network-media-offload --network');
WP_CLI::log("To also remove this plugin's data when you delete it, add define('NETWORK_MEDIA_OFFLOAD_REMOVE_DATA_ON_UNINSTALL', true); to wp-config.php first.");
WP_CLI::success("Sites now serve their media from this server. {$total} stored bucket URL(s) rewritten.");
