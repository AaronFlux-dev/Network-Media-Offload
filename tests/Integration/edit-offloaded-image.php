<?php

/**
 * An image edited after its local copy was removed is pushed as a new
 * revision (plan/07-OPEN-QUESTIONS.md #58), and freeing disk space only
 * deletes files whose bytes are verified in the bucket (#60). Runs on
 * site 1 against the real tables, WordPress's image functions and a real
 * bucket:
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/edit-offloaded-image.php source=<bucket>
 *
 * `source` must be the bucket site 1 pushes to, empty, with backup off.
 * The edit is made the way `wp_save_image()` makes it: the edited file is
 * written and `_wp_attached_file` updated first, then the metadata is
 * saved, which is when the plugin's filter runs. Everything created is
 * removed afterwards, pass or fail.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Services\AttachmentEditedSubscriber;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\LocalCopyRemover;
use NetworkMediaOffload\Services\PushAttachmentService;
use NetworkMediaOffload\Storage\OwnerMarker;
use NetworkMediaOffload\Storage\SpacesEndpoint;

if (! defined('WP_CLI') || ! WP_CLI) {
    fwrite(STDERR, "Run this through WP-CLI.\n");
    exit(1);
}

require_once ABSPATH . 'wp-admin/includes/image.php';

$options = [];
foreach ((isset($args) && is_array($args)) ? $args : [] as $arg) {
    [$key, $value] = array_pad(explode('=', ltrim($arg, '-'), 2), 2, '');
    $options[$key] = $value;
}

$sourceBucket = $options['source'] ?? '';
$blogId = 1;
$settings = (new NetworkSettingsRepository())->get();
$siteSettings = (new SiteSettingsRepository())->get($blogId);

if ($sourceBucket === '' || $settings->bucketNameForSite($siteSettings) !== $sourceBucket) {
    WP_CLI::error("Pass source=<the bucket site {$blogId} pushes to>.");
}
if ($settings->hasBackup()) {
    WP_CLI::error('Turn backup off on this test install first: removal waits for a backup that this test does not run.');
}
if (BucketOwnership::instance()->installState() !== BucketOwnership::OWNER) {
    WP_CLI::error('This site has not claimed its buckets, so it writes nothing to them.');
}

$sdk = new S3Client([
    'version' => 'latest',
    'region' => $settings->region,
    'endpoint' => SpacesEndpoint::forRegion($settings->region),
    'credentials' => ['key' => $settings->accessKey, 'secret' => $settings->secretKey],
]);

if (($sdk->listObjectsV2(['Bucket' => $sourceBucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) > 0) {
    WP_CLI::error("Bucket \"{$sourceBucket}\" is not empty.");
}

global $wpdb;
$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};

$bucketStateSnapshot = $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A);
$objects = new MediaObjectRepository();
$attachmentId = 0;
$createdFiles = [];
$etag = static function (string $key) use ($sdk, $sourceBucket): ?string {
    try {
        return trim((string) $sdk->headObject(['Bucket' => $sourceBucket, 'Key' => $key])['ETag'], '"');
    } catch (\Throwable) {
        return null;
    }
};
$png = static function (string $path, int $width, int $height, array $rgb): void {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
    imagestring($image, 5, 10, 10, basename($path), imagecolorallocate($image, 255, 255, 255));
    imagepng($image, $path);
};
$rows = static function (int $mediaObjectId, int $revision) use ($wpdb): array {
    return $wpdb->get_results($wpdb->prepare(
        'SELECT relative_local_path, object_key, checksum, status FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d AND revision = %d',
        $mediaObjectId,
        $revision
    ), ARRAY_A);
};

switch_to_blog($blogId);

try {
    $uploads = wp_upload_dir();
    $name = 'nmo-edit-' . strtolower(wp_generate_password(6, false));
    $originalPath = $uploads['path'] . "/{$name}.png";
    $png($originalPath, 800, 600, [30, 90, 160]);
    $createdFiles[] = $originalPath;

    $attachmentId = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit'], $originalPath);
    wp_update_attachment_metadata($attachmentId, wp_generate_attachment_metadata($attachmentId, $originalPath));
    $metadata = wp_get_attachment_metadata($attachmentId);
    foreach ($metadata['sizes'] ?? [] as $size) {
        $createdFiles[] = $uploads['path'] . '/' . $size['file'];
    }

    WP_CLI::log('1. Uploaded, pushed and removed locally, like a site on "remove after verified"');
    $push = (new PushAttachmentService())->push($blogId, $attachmentId);
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::jobs() . " WHERE media_object_id = %d AND status = 'pending'", $object->id));
    $check($push->success && $object->isOffloaded() && $object->currentRevision === 1, 'pushed as revision 1');
    (new LocalCopyRemover())->remove($blogId, $attachmentId);
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $check(! file_exists($originalPath) && $object->hasLocalCopy === false, 'local copy removed');

    WP_CLI::log('2. Edited the way the image editor saves: new file and attached path first, metadata last');
    // A real edit comes in a later request; this one marked the attachment
    // as just created, which tells the edit subscriber to ignore it.
    (new ReflectionProperty(AttachmentEditedSubscriber::class, 'createdThisRequest'))->setValue(null, []);
    $suffix = 'e' . str_pad((string) (time() * 1000), 13, '0');
    $editedPath = $uploads['path'] . "/{$name}-{$suffix}.png";
    $png($editedPath, 600, 600, [160, 40, 40]);
    $createdFiles[] = $editedPath;
    $editor = wp_get_image_editor($editedPath);
    $newSizes = $editor->multi_resize(['thumbnail' => ['width' => 150, 'height' => 150, 'crop' => true], 'medium' => ['width' => 300, 'height' => 300, 'crop' => false]]);
    foreach ($newSizes as $size) {
        $createdFiles[] = $uploads['path'] . '/' . $size['file'];
    }
    // What wp_save_image() keeps for "Restore original image".
    $backupSizes = ['full-orig' => ['width' => 800, 'height' => 600, 'file' => "{$name}.png"]];
    foreach ($metadata['sizes'] ?? [] as $sizeName => $size) {
        $backupSizes["{$sizeName}-orig"] = $size;
    }
    update_post_meta($attachmentId, '_wp_attachment_backup_sizes', $backupSizes);
    update_attached_file($attachmentId, $editedPath);
    $edited = $metadata;
    $edited['file'] = _wp_relative_upload_path($editedPath);
    $edited['width'] = 600;
    $edited['height'] = 600;
    $edited['sizes'] = $newSizes;
    wp_update_attachment_metadata($attachmentId, $edited);

    $object = $objects->findByAttachment($blogId, $attachmentId);
    $pending = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE media_object_id = %d AND job_type = 'push_attachment' AND status = 'pending' AND revision = 2", $object->id));
    $check($object->currentRevision === 2 && $object->status === 'queued' && $pending === 1, "the edit was recorded: revision {$object->currentRevision}, status {$object->status}, {$pending} push queued (#58)");

    for ($i = 0; $i < 10 && $objects->findByAttachment($blogId, $attachmentId)->status !== 'offloaded'; $i++) {
        restore_current_blog();
        (new JobDispatcher())->dispatch();
        switch_to_blog($blogId);
    }
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $editedRows = $rows($object->id, 2);
    $allVerified = $editedRows !== [] && count(array_filter($editedRows, static fn ($r) => $r['status'] === 'verified')) === count($editedRows);
    $editedOnly = array_filter($editedRows, static fn ($r) => str_contains($r['relative_local_path'], $suffix));
    $check($object->isOffloaded() && $object->currentRevision === 2 && $allVerified && count($editedOnly) === 1 + count($newSizes), 'the edited file and its sizes are pushed and verified as revision 2');
    $editedKey = null;
    foreach ($editedRows as $r) {
        if ($r['relative_local_path'] === $edited['file']) {
            $editedKey = $r['object_key'];
        }
    }
    $check($editedKey !== null && $etag($editedKey) === md5_file($editedPath), 'the edited file is in the bucket with the same bytes');
    $originalRel = _wp_relative_upload_path($originalPath);
    $originalRows = array_values(array_filter($editedRows, static fn ($r) => $r['relative_local_path'] === $originalRel));
    $check(count($editedRows) === 1 + count($newSizes) + 1 + count($metadata['sizes'] ?? []) && $originalRows !== [], 'the kept originals moved into revision 2 instead of leaving the bucket (#64)');
    $check($originalRows !== [] && $etag($originalRows[0]['object_key']) !== null, 'the original is still in the bucket');

    WP_CLI::log('3. Freeing disk space deletes only verified, unchanged files (#60)');
    $strayPath = $uploads['path'] . "/{$name}-{$suffix}-nmo-stray.png";
    $png($strayPath, 50, 50, [0, 0, 0]);
    $createdFiles[] = $strayPath;
    $withStray = wp_get_attachment_metadata($attachmentId);
    $withStray['sizes']['nmo-stray'] = ['file' => basename($strayPath), 'width' => 50, 'height' => 50, 'mime-type' => 'image/png'];
    update_post_meta($attachmentId, '_wp_attachment_metadata', $withStray);
    $changedPath = $uploads['path'] . '/' . $newSizes['thumbnail']['file'];
    $changedBefore = filesize($changedPath);
    $fh = fopen($changedPath, 'r+');
    fseek($fh, $changedBefore - 1);
    fwrite($fh, 'X');
    fclose($fh);
    $mediumPath = $uploads['path'] . '/' . $newSizes['medium']['file'];

    $result = (new LocalCopyRemover())->remove($blogId, $attachmentId);
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $check($result === true, 'the removal job still succeeds');
    $check(! file_exists($editedPath) && ! file_exists($mediumPath), 'verified, unchanged files were deleted');
    $check(file_exists($strayPath), 'a file listed in the metadata but never pushed was kept');
    $check(file_exists($changedPath) && filesize($changedPath) === $changedBefore, 'a file whose bytes differ from its verified copy was kept');
    $check($object->lastErrorCode === 'local_delete_failed' && str_contains((string) $object->lastErrorMessage, '2 local file(s) were kept'), 'the attachment notes the 2 kept files');

    WP_CLI::log('4. Pushing again adds only the file that was never pushed (#60, #64)');
    $check($object->canBePushed(), 'the attachment offers "Push to bucket" while the note is there');
    $topUp = (new PushAttachmentService())->push($blogId, $attachmentId);
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $strayRel = _wp_relative_upload_path($strayPath);
    $strayRow = array_values(array_filter($rows($object->id, 2), static fn ($r) => $r['relative_local_path'] === $strayRel));
    $check($topUp->success && ! $topUp->alreadyOffloaded && $object->isOffloaded() && $object->currentRevision === 2, 'pushed without a new revision; still offloaded: ' . $topUp->message);
    $check($strayRow !== [] && $strayRow[0]['status'] === 'verified' && $etag($strayRow[0]['object_key']) === md5_file($strayPath), 'the never-pushed file is now verified in the bucket');
    $check($object->lastErrorCode === null, 'the "files were kept" note is cleared');
    $changedRow = array_values(array_filter($rows($object->id, 2), static fn ($r) => $r['relative_local_path'] === _wp_relative_upload_path($changedPath)));
    $check($changedRow !== [] && $etag($changedRow[0]['object_key']) !== md5_file($changedPath), 'the file with changed bytes was not pushed over its verified copy');

    WP_CLI::log('5. "Restore original image" after the edit, with no local copies (#64)');
    require_once ABSPATH . 'wp-admin/includes/image-edit.php';
    $restored = wp_restore_image($attachmentId);
    $check(empty($restored->error), 'wp_restore_image() succeeded');
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $url = wp_get_attachment_url($attachmentId);
    $thumb = wp_get_attachment_image_src($attachmentId, 'thumbnail');
    $check(get_post_meta($attachmentId, '_wp_attached_file', true) === $originalRel && ! file_exists($originalPath), 'the attachment points at the original again, which is not on disk');
    $check(str_contains($url, $sourceBucket) && str_ends_with($url, $originalRel), "its URL is the bucket copy: {$url}");
    $check(wp_remote_retrieve_response_code(wp_remote_head($url)) === 200, 'the restored original loads from the bucket');
    $check(is_array($thumb) && str_contains($thumb[0], $sourceBucket) && wp_remote_retrieve_response_code(wp_remote_head($thumb[0])) === 200, 'its thumbnail loads from the bucket too');
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
} finally {
    WP_CLI::log('Cleaning up…');

    if ($attachmentId > 0) {
        $object = $objects->findByAttachment($blogId, $attachmentId);
        delete_post_meta($attachmentId, '_wp_attachment_backup_sizes');
        wp_delete_attachment($attachmentId, true);
        if ($object !== null) {
            $wpdb->delete(Tables::jobs(), ['media_object_id' => $object->id]);
            $wpdb->delete(Tables::objectFiles(), ['media_object_id' => $object->id]);
            $wpdb->delete(Tables::objects(), ['id' => $object->id]);
        }
    }
    foreach ($createdFiles as $path) {
        @unlink($path);
    }
    restore_current_blog();

    $wpdb->query('DELETE FROM ' . Tables::bucketState());
    foreach ($bucketStateSnapshot as $stateRow) {
        $wpdb->insert(Tables::bucketState(), $stateRow);
    }

    // The bucket was verified empty at the start.
    foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $sourceBucket]) as $listing) {
        foreach ($listing['Contents'] ?? [] as $object) {
            $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => $object['Key']]);
        }
    }
    $left = (int) ($sdk->listObjectsV2(['Bucket' => $sourceBucket, 'MaxKeys' => 1])['KeyCount'] ?? 0);
    $check($left === 0, 'cleanup emptied the bucket (including ' . OwnerMarker::KEY . ')');
}

$failures === 0 ? WP_CLI::success('All edit and cleanup checks passed.') : WP_CLI::error("{$failures} check(s) failed.");
