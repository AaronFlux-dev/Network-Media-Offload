<?php

declare(strict_types=1);

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\ObjectKeyGenerator;
use NetworkMediaOffload\Support\OffloadLocationMeta;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-moovnation-icon-2-svg.php\n");
    exit(1);
}

if (! defined('WP_CLI') || ! WP_CLI) {
    wp_die('Run this script through WP-CLI.');
}

if (! class_exists(NetworkSettingsRepository::class)) {
    WP_CLI::error('Network Media Offload classes are not loaded. Make sure the plugin is active.');
}

$scriptArgs = isset($args) && is_array($args) ? $args : [];
$options = [
    'target' => '2025/09/Icon-2.svg',
    'execute' => false,
    'delete-old' => false,
    'blog-id' => null,
];

foreach ($scriptArgs as $arg) {
    if ($arg === '--execute') {
        $options['execute'] = true;
        continue;
    }

    if ($arg === '--delete-old') {
        $options['delete-old'] = true;
        continue;
    }

    foreach (['target', 'blog-id'] as $key) {
        $prefix = '--' . $key . '=';

        if (str_starts_with($arg, $prefix)) {
            $options[$key] = substr($arg, strlen($prefix));
            continue 2;
        }
    }

    WP_CLI::error("Unknown argument: {$arg}");
}

$blogId = $options['blog-id'] !== null ? (int) $options['blog-id'] : get_current_blog_id();
$targetRelativePath = ltrim(str_replace('\\', '/', (string) $options['target']), '/');
$switched = false;

if (is_multisite() && get_current_blog_id() !== $blogId) {
    switch_to_blog($blogId);
    $switched = true;
}

try {
    global $wpdb;

    $attachmentIds = array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
        $targetRelativePath
    )));

    if ($attachmentIds === []) {
        WP_CLI::error("No attachment found with _wp_attached_file={$targetRelativePath} on blog {$blogId}.");
    }

    if (count($attachmentIds) > 1) {
        WP_CLI::error('More than one attachment has that _wp_attached_file value: ' . implode(', ', $attachmentIds));
    }

    $attachmentId = $attachmentIds[0];
    $absoluteLocalPath = trailingslashit(wp_get_upload_dir()['basedir']) . $targetRelativePath;

    if (! file_exists($absoluteLocalPath)) {
        WP_CLI::error("Local file does not exist: {$absoluteLocalPath}");
    }

    $networkSettings = (new NetworkSettingsRepository())->get();
    $siteSettings = (new SiteSettingsRepository())->get($blogId);

    if (! $networkSettings->hasCredentials()) {
        WP_CLI::error('DigitalOcean Spaces credentials are not configured.');
    }

    $mediaObject = (new MediaObjectRepository())->findByAttachment($blogId, $attachmentId);

    if ($mediaObject === null) {
        WP_CLI::error("No network_media_objects row found for attachment {$attachmentId} on blog {$blogId}.");
    }

    $fileRow = (new MediaObjectFileRepository())->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $targetRelativePath);

    if ($fileRow === null) {
        WP_CLI::error("No network_media_object_files row found for {$targetRelativePath} at current revision {$mediaObject->currentRevision}.");
    }

    $bucketMode = $fileRow->bucketName === $networkSettings->sharedBucketName ? 'shared' : 'dedicated';
    $newObjectKey = ObjectKeyGenerator::generate($bucketMode, $blogId, $targetRelativePath);
    $oldObjectKey = $fileRow->objectKey;
    $bucketName = $fileRow->bucketName;
    $mimeType = $fileRow->mimeType !== '' ? $fileRow->mimeType : (wp_check_filetype(basename($targetRelativePath))['type'] ?: 'application/octet-stream');
    $localSize = filesize($absoluteLocalPath);
    $localChecksum = md5_file($absoluteLocalPath);

    if ($localSize === false || $localChecksum === false) {
        WP_CLI::error("Could not read local file for verification: {$absoluteLocalPath}");
    }

    if ($bucketMode === 'dedicated' && $siteSettings->dedicatedBucketName !== '' && $bucketName !== $siteSettings->dedicatedBucketName) {
        WP_CLI::warning("Stored bucket {$bucketName} differs from this site's current dedicated bucket {$siteSettings->dedicatedBucketName}; repairing the stored bucket row only.");
    }

    WP_CLI::log("Blog: {$blogId}");
    WP_CLI::log("Attachment: {$attachmentId}");
    WP_CLI::log("Local path: {$targetRelativePath}");
    WP_CLI::log("Bucket: {$bucketName}");
    WP_CLI::log("Old object key: {$oldObjectKey}");
    WP_CLI::log("New object key: {$newObjectKey}");

    if ($newObjectKey === $oldObjectKey) {
        WP_CLI::success('Object key is already correct. Nothing to repair.');
        return;
    }

    if (! $options['execute']) {
        WP_CLI::warning('Dry run only. Re-run with --execute to upload the corrected object and update the plugin row.');
        return;
    }

    $client = new SpacesClient(
        SpacesEndpoint::forRegion($networkSettings->region),
        $networkSettings->region,
        $networkSettings->accessKey,
        $networkSettings->secretKey,
        $bucketName
    );

    if ($client->head($newObjectKey) !== null) {
        WP_CLI::error("Refusing to overwrite existing object at {$newObjectKey}.");
    }

    $put = $client->put($newObjectKey, $absoluteLocalPath, $mimeType, [
        'attachment-id' => (string) $attachmentId,
        'blog-id' => (string) $blogId,
    ]);
    $head = $client->head($newObjectKey);

    if ($head === null || $head['size'] !== $localSize || $head['etag'] !== $localChecksum || $put['etag'] !== $localChecksum) {
        WP_CLI::error('Corrected object upload could not be verified. Plugin rows were not changed.');
    }

    $updated = $wpdb->update(Tables::objectFiles(), [
        'object_key' => $newObjectKey,
        'mime_type' => $mimeType,
        'expected_size' => $localSize,
        'remote_size' => $head['size'],
        'etag' => $head['etag'],
        'checksum' => $localChecksum,
        'status' => 'verified',
        'verified_at' => current_time('mysql'),
        'updated_at' => current_time('mysql'),
    ], [
        'id' => $fileRow->id,
    ], ['%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s'], ['%d']);

    if ($updated === false) {
        WP_CLI::error('Uploaded corrected object, but failed to update network_media_object_files.');
    }

    if ($fileRow->fileRole === 'original') {
        OffloadLocationMeta::set($attachmentId, $bucketName, $newObjectKey, $fileRow->deliveryDomain);
    }

    if ($options['delete-old']) {
        $client->delete($oldObjectKey);
        WP_CLI::log("Deleted old object: {$oldObjectKey}");
    } else {
        WP_CLI::warning("Old object left in place: {$oldObjectKey}");
    }

    WP_CLI::success("Repaired attachment {$attachmentId}: {$targetRelativePath} now points to {$newObjectKey}.");
} finally {
    if ($switched) {
        restore_current_blog();
    }
}
