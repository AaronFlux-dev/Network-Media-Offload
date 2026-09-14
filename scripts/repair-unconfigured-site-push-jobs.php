<?php

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-unconfigured-site-push-jobs.php\n");
    exit(1);
}

if (! defined('WP_CLI') || ! WP_CLI) {
    wp_die('Run this script through WP-CLI.');
}

if (! class_exists(Tables::class)) {
    WP_CLI::error('Network Media Offload classes are not loaded. Make sure the plugin is active.');
}

$scriptArgs = isset($args) && is_array($args) ? $args : [];
$options = [
    'execute' => false,
    'blog-id' => null,
    'limit' => null,
];

foreach ($scriptArgs as $arg) {
    if ($arg === '--execute' || $arg === 'execute') {
        $options['execute'] = true;
        continue;
    }

    foreach (['blog-id', 'limit'] as $key) {
        foreach (['--' . $key . '=', $key . '='] as $prefix) {
            if (str_starts_with($arg, $prefix)) {
                $options[$key] = substr($arg, strlen($prefix));
                continue 3;
            }
        }
    }

    WP_CLI::error("Unknown argument: {$arg}");
}

$blogIdFilter = $options['blog-id'] !== null ? (int) $options['blog-id'] : null;
$limit = $options['limit'] !== null ? max(1, (int) $options['limit']) : null;

global $wpdb;

$networkSettings = (new NetworkSettingsRepository())->get();
$siteSettings = new SiteSettingsRepository();
$sql = 'SELECT j.id AS job_id,
               j.blog_id,
               j.media_object_id,
               o.attachment_id,
               o.status AS object_status
        FROM ' . Tables::jobs() . ' j
        JOIN ' . Tables::objects() . " o ON o.id = j.media_object_id
        WHERE j.job_type = 'push_attachment'
          AND j.status = 'pending'";
$queryArgs = [];

if ($blogIdFilter !== null) {
    $sql .= ' AND j.blog_id = %d';
    $queryArgs[] = $blogIdFilter;
}

$sql .= ' ORDER BY j.id ASC';

if ($limit !== null) {
    $sql .= ' LIMIT %d';
    $queryArgs[] = $limit;
}

$rows = $queryArgs === []
    ? $wpdb->get_results($sql, ARRAY_A)
    : $wpdb->get_results($wpdb->prepare($sql, ...$queryArgs), ARRAY_A);
$candidates = [];

foreach ($rows as $row) {
    $blogId = (int) $row['blog_id'];

    if ($networkSettings->hasBucketForSite($siteSettings->get($blogId))) {
        continue;
    }

    $candidates[] = $row;
}

if ($candidates === []) {
    WP_CLI::success('No pending push jobs were found for unconfigured sites.');
    return;
}

$jobIds = [];
$mediaObjectIdsToReset = [];

foreach ($candidates as $row) {
    $jobId = (int) $row['job_id'];
    $mediaObjectId = (int) $row['media_object_id'];
    $objectStatus = (string) $row['object_status'];
    $jobIds[] = $jobId;

    WP_CLI::log(sprintf(
        'Job %d: blog %d, attachment %d, media object %d, status %s',
        $jobId,
        (int) $row['blog_id'],
        (int) $row['attachment_id'],
        $mediaObjectId,
        $objectStatus
    ));

    if (in_array($objectStatus, ['queued', 'pushing'], true)) {
        $mediaObjectIdsToReset[] = $mediaObjectId;
    }
}

if (! $options['execute']) {
    WP_CLI::warning(sprintf(
        'Dry run only. %d pending push job(s) would be marked done; %d queued/pushing media object(s) would return to local_only. Re-run with --execute to update rows.',
        count($jobIds),
        count($mediaObjectIdsToReset)
    ));
    return;
}

$now = current_time('mysql');
$updatedJobs = 0;
$updatedObjects = 0;

foreach ($jobIds as $jobId) {
    $result = $wpdb->update(
        Tables::jobs(),
        [
            'status' => 'done',
            'updated_at' => $now,
        ],
        [
            'id' => $jobId,
            'status' => 'pending',
        ],
        ['%s', '%s'],
        ['%d', '%s']
    );

    if ($result === false) {
        WP_CLI::error("Failed to update job {$jobId}: {$wpdb->last_error}");
    }

    $updatedJobs += (int) $result;
}

foreach (array_unique($mediaObjectIdsToReset) as $mediaObjectId) {
    $result = $wpdb->update(
        Tables::objects(),
        [
            'status' => 'local_only',
            'updated_at' => $now,
        ],
        [
            'id' => $mediaObjectId,
        ],
        ['%s', '%s'],
        ['%d']
    );

    if ($result === false) {
        WP_CLI::error("Failed to update media object {$mediaObjectId}: {$wpdb->last_error}");
    }

    $updatedObjects += (int) $result;
}

WP_CLI::success("Marked {$updatedJobs} pending push job(s) done and returned {$updatedObjects} media object(s) to local_only.");
