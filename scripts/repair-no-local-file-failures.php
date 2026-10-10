<?php

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Support\AttachmentFiles;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-no-local-file-failures.php\n");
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

$sql = 'SELECT id, blog_id, attachment_id
        FROM ' . Tables::objects() . "
        WHERE status = 'failed' AND last_error_code = 'no_local_file'";
$queryArgs = [];

if ($blogIdFilter !== null) {
    $sql .= ' AND blog_id = %d';
    $queryArgs[] = $blogIdFilter;
}

$sql .= ' ORDER BY blog_id ASC, id ASC';

if ($limit !== null) {
    $sql .= ' LIMIT %d';
    $queryArgs[] = $limit;
}

$rows = $queryArgs === []
    ? $wpdb->get_results($sql, ARRAY_A)
    : $wpdb->get_results($wpdb->prepare($sql, ...$queryArgs), ARRAY_A);

if ($rows === []) {
    WP_CLI::success('No attachments are stuck failed with a missing-local-file error.');
    return;
}

$rowsByBlog = [];

foreach ($rows as $row) {
    $rowsByBlog[(int) $row['blog_id']][] = $row;
}

$candidates = [];
$stillMissing = 0;

foreach ($rowsByBlog as $blogId => $blogRows) {
    switch_to_blog($blogId);

    try {
        foreach ($blogRows as $row) {
            $attachmentId = (int) $row['attachment_id'];

            if (AttachmentFiles::forAttachment($attachmentId) === []) {
                $stillMissing++;
                continue;
            }

            $candidates[] = [
                'media_object_id' => (int) $row['id'],
                'blog_id' => $blogId,
                'attachment_id' => $attachmentId,
            ];
        }
    } finally {
        restore_current_blog();
    }
}

foreach ($candidates as $candidate) {
    WP_CLI::log(sprintf(
        'Media object %d: blog %d, attachment %d now has a local file -- would re-queue.',
        $candidate['media_object_id'],
        $candidate['blog_id'],
        $candidate['attachment_id']
    ));
}

if (! $options['execute']) {
    WP_CLI::warning(sprintf(
        'Dry run only. %d attachment(s) would be re-queued (%d still have no local file and were left alone). Re-run with --execute to update rows.',
        count($candidates),
        $stillMissing
    ));
    return;
}

$objects = new MediaObjectRepository();
$jobs = new MediaJobRepository();
$requeued = 0;

foreach ($candidates as $candidate) {
    $mediaObject = $objects->findById($candidate['media_object_id']);

    // Re-checked against the live row rather than trusting the earlier
    // scan: something else (a manual push, a real edit) may have
    // already moved this attachment on since the dry-run scan above.
    if ($mediaObject === null || $mediaObject->status !== 'failed') {
        continue;
    }

    $jobs->create($candidate['blog_id'], $mediaObject->id, $mediaObject->currentRevision);
    $objects->markQueued($mediaObject->id);
    $requeued++;
}

WP_CLI::success("Re-queued {$requeued} attachment(s) that now have a local file (left {$stillMissing} still missing one alone).");
