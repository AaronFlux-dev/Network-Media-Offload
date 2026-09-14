<?php

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\ObjectKeyGenerator;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-scaled-original-images.php\n");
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
    'execute' => false,
    'all' => false,
    'blog-id' => null,
    'attachment-id' => null,
    'limit' => null,
];

foreach ($scriptArgs as $arg) {
    if ($arg === 'execute' || $arg === '--execute') {
        $options['execute'] = true;
        continue;
    }

    if ($arg === 'all' || $arg === '--all') {
        $options['all'] = true;
        continue;
    }

    foreach (['blog-id', 'attachment-id', 'limit'] as $key) {
        foreach ([$key . '=', '--' . $key . '='] as $prefix) {
            if (str_starts_with($arg, $prefix)) {
                $options[$key] = substr($arg, strlen($prefix));
                continue 3;
            }
        }
    }

    WP_CLI::error("Unknown argument: {$arg}");
}

$blogId = $options['blog-id'] !== null ? (int) $options['blog-id'] : get_current_blog_id();
$attachmentIdFilter = $options['attachment-id'] !== null ? (int) $options['attachment-id'] : null;
$limit = $options['limit'] !== null ? max(1, (int) $options['limit']) : null;
$switched = false;

if ($attachmentIdFilter === null && ! $options['all']) {
    WP_CLI::error('Pass attachment-id=<id> for a targeted repair, or pass all to scan scaled-image metadata across the site.');
}

if (is_multisite() && get_current_blog_id() !== $blogId) {
    switch_to_blog($blogId);
    $switched = true;
}

try {
    global $wpdb;

    $networkSettings = (new NetworkSettingsRepository())->get();

    if ($options['execute'] && ! $networkSettings->hasCredentials()) {
        WP_CLI::error('DigitalOcean Spaces credentials are not configured.');
    }

    $sql = "SELECT p.ID
            FROM {$wpdb->posts} p
            JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
            WHERE p.post_type = 'attachment'
              AND m.meta_value LIKE %s";
    $queryArgs = ['%original_image%'];

    if ($attachmentIdFilter !== null) {
        $sql .= ' AND p.ID = %d';
        $queryArgs[] = $attachmentIdFilter;
    }

    $sql .= ' ORDER BY p.ID ASC';

    if ($limit !== null) {
        $sql .= ' LIMIT %d';
        $queryArgs[] = $limit;
    }

    $attachmentIds = array_map('intval', $wpdb->get_col($wpdb->prepare($sql, ...$queryArgs)));
    $mediaObjects = new MediaObjectRepository();
    $objectFiles = new MediaObjectFileRepository();
    $clients = [];
    $matched = 0;
    $repaired = 0;
    $skipped = 0;
    $failed = 0;

    foreach ($attachmentIds as $attachmentId) {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata)
            || empty($metadata['file'])
            || ! is_string($metadata['file'])
            || empty($metadata['original_image'])
            || ! is_string($metadata['original_image'])
        ) {
            $skipped++;
            continue;
        }

        $relativeDir = dirname($metadata['file']);
        $relativeDir = ($relativeDir === '.' || $relativeDir === '') ? '' : trailingslashit($relativeDir);
        $relativeOriginal = $relativeDir . wp_basename($metadata['original_image']);
        $absoluteOriginal = trailingslashit(wp_get_upload_dir()['basedir']) . $relativeOriginal;

        if (! file_exists($absoluteOriginal)) {
            $skipped++;
            WP_CLI::warning("Attachment {$attachmentId}: local original image is missing: {$relativeOriginal}");
            continue;
        }

        $mediaObject = $mediaObjects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            $skipped++;
            continue;
        }

        $existingOriginalRow = $objectFiles->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $relativeOriginal);

        if ($existingOriginalRow !== null && $existingOriginalRow->isVerified()) {
            $skipped++;
            continue;
        }

        $currentFileRow = $objectFiles->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $metadata['file']);

        if ($currentFileRow === null || ! $currentFileRow->isVerified()) {
            $failed++;
            WP_CLI::warning("Attachment {$attachmentId}: current attachment file is not verified; skipped {$relativeOriginal}.");
            continue;
        }

        $bucketMode = str_starts_with($currentFileRow->objectKey, "sites/{$blogId}/uploads/")
            ? 'shared'
            : 'dedicated';
        $objectKey = ObjectKeyGenerator::generate($bucketMode, $blogId, $relativeOriginal);
        $mimeType = wp_check_filetype(wp_basename($relativeOriginal))['type'] ?: get_post_mime_type($attachmentId) ?: 'application/octet-stream';
        $localSize = filesize($absoluteOriginal);
        $localChecksum = md5_file($absoluteOriginal);
        $matched++;

        if ($localSize === false || $localChecksum === false) {
            $failed++;
            WP_CLI::warning("Attachment {$attachmentId}: could not read local original image: {$relativeOriginal}");
            continue;
        }

        WP_CLI::log("Attachment {$attachmentId}: {$relativeOriginal} -> {$currentFileRow->bucketName}/{$objectKey}");

        if (! $options['execute']) {
            continue;
        }

        $clientKey = $currentFileRow->bucketName;

        if (! isset($clients[$clientKey])) {
            $clients[$clientKey] = new SpacesClient(
                SpacesEndpoint::forRegion($networkSettings->region),
                $networkSettings->region,
                $networkSettings->accessKey,
                $networkSettings->secretKey,
                $currentFileRow->bucketName
            );
        }

        $client = $clients[$clientKey];
        $head = $client->head($objectKey);

        if ($head !== null) {
            if ($head['size'] === $localSize && $head['etag'] === $localChecksum) {
                $row = $objectFiles->upsertPending(
                    $mediaObject->id,
                    $mediaObject->currentRevision,
                    $relativeOriginal,
                    $objectKey,
                    $currentFileRow->bucketName,
                    $currentFileRow->deliveryDomain,
                    'derivative',
                    $mimeType,
                    $localSize
                );
                $objectFiles->markVerified($row->id, $head['size'], $head['etag'], $localChecksum);
                $repaired++;
                continue;
            }

            $failed++;
            WP_CLI::warning("Attachment {$attachmentId}: refusing to overwrite existing object with different content: {$objectKey}");
            continue;
        }

        $row = $objectFiles->upsertPending(
            $mediaObject->id,
            $mediaObject->currentRevision,
            $relativeOriginal,
            $objectKey,
            $currentFileRow->bucketName,
            $currentFileRow->deliveryDomain,
            'derivative',
            $mimeType,
            $localSize
        );
        $put = $client->put($objectKey, $absoluteOriginal, $mimeType, [
            'attachment-id' => (string) $attachmentId,
            'blog-id' => (string) $blogId,
        ]);
        $head = $client->head($objectKey);

        if ($head === null || $head['size'] !== $localSize || $head['etag'] !== $localChecksum || $put['etag'] !== $localChecksum) {
            $objectFiles->markFailed($row->id);
            $failed++;
            WP_CLI::warning("Attachment {$attachmentId}: uploaded object could not be verified: {$objectKey}");
            continue;
        }

        $objectFiles->markVerified($row->id, $head['size'], $head['etag'], $localChecksum);
        $repaired++;
    }

    if (! $options['execute']) {
        WP_CLI::warning("Dry run only. {$matched} missing original image file(s) would be pushed. Re-run with execute to upload and update rows.");
        WP_CLI::log("Scanned " . count($attachmentIds) . " attachment(s); skipped {$skipped}; failed {$failed}.");
        return;
    }

    WP_CLI::success("Repaired {$repaired} original image file(s). Scanned " . count($attachmentIds) . " attachment(s); skipped {$skipped}; failed {$failed}.");
} finally {
    if ($switched) {
        restore_current_blog();
    }
}
