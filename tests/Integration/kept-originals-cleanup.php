<?php

/**
 * The kept originals of an edited image are freed after "push again",
 * even though the edited main file is already gone from disk
 * (plan/07-OPEN-QUESTIONS.md #65): right away with backup off, and by the
 * backup sweep once mirrored with backup on.
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/kept-originals-cleanup.php source=<bucket> backup=<bucket>
 *
 * Isolation, as in backup-restore-e2e.php: both buckets must be empty, the
 * plugin's tables are swapped for throwaway `nmokoc_` copies, and every
 * attachment, file and bucket object it creates is removed at the end,
 * pass or fail. The real settings are only read, for the credentials.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\PushAttachmentService;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\ObjectKeyGenerator;
use NetworkMediaOffload\Support\RunState;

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
$backupBucket = $options['backup'] ?? '';

if ($sourceBucket === '' || $backupBucket === '' || $sourceBucket === $backupBucket) {
    WP_CLI::error('Pass two different, empty, throwaway buckets: source=<bucket> backup=<bucket>');
}

$real = (new NetworkSettingsRepository())->get();

if (! $real->hasCredentials() || $real->region === '') {
    WP_CLI::error('No saved credentials/region to test with.');
}

$sdk = new S3Client([
    'version' => 'latest',
    'region' => $real->region,
    'endpoint' => SpacesEndpoint::forRegion($real->region),
    'credentials' => ['key' => $real->accessKey, 'secret' => $real->secretKey],
]);

foreach ([$sourceBucket, $backupBucket] as $bucket) {
    if (($sdk->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) > 0) {
        WP_CLI::error("Bucket \"{$bucket}\" is not empty. This test only runs against empty throwaway buckets.");
    }
}

global $wpdb;
$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};
$head = static function (string $bucket, string $key) use ($sdk): ?string {
    try {
        return trim((string) $sdk->headObject(['Bucket' => $bucket, 'Key' => $key])['ETag'], '"');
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

$blogId = 1;
$realPrefix = $wpdb->base_prefix;
$realHistoryReset = get_site_option('network_media_offload_backup_history_reset_at', null);
$wpdb->base_prefix = 'nmokoc_';
$attachmentIds = [];
$createdFiles = [];

try {
    Schema::migrate();

    $settingsRepo = new NetworkSettingsRepository();
    $saveSettings = static function (string $backup) use ($settingsRepo, $real, $sourceBucket): void {
        $settingsRepo->save($real->region, $real->accessKey, $real->secretKey, 'shared', $sourceBucket, null, false, false, $backup, 30, null);
    };
    // Automatic offloading off, so uploading and editing queue nothing.
    (new SiteSettingsRepository())->saveSiteAdminSettings($blogId, 'remove_after_verified', false, true);

    // Claimed with both buckets configured, as a real install would be;
    // backup is then off for step 1.
    $saveSettings($backupBucket);
    BucketOwnership::reset();
    BucketOwnership::instance()->claim();
    $saveSettings('');

    $objects = new MediaObjectRepository();

    // An edited image as found on live: the edited file and its sizes are
    // verified in the bucket and gone from disk; WordPress's kept
    // originals are on disk and were never pushed. Built with backup off.
    $makeEditedImage = static function () use ($blogId, $png, $objects, $wpdb, &$attachmentIds, &$createdFiles): array {
        $uploads = wp_upload_dir();
        $name = 'nmo-koc-' . strtolower(wp_generate_password(6, false));
        $originalPath = $uploads['path'] . "/{$name}.png";
        $png($originalPath, 800, 600, [30, 90, 160]);
        $createdFiles[] = $originalPath;

        $attachmentId = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit'], $originalPath);
        $attachmentIds[] = $attachmentId;
        $metadata = wp_generate_attachment_metadata($attachmentId, $originalPath);
        wp_update_attachment_metadata($attachmentId, $metadata);
        foreach ($metadata['sizes'] ?? [] as $size) {
            $createdFiles[] = $uploads['path'] . '/' . $size['file'];
        }

        // The edit, as wp_save_image() leaves it.
        $editedPath = $uploads['path'] . "/{$name}-e" . str_pad((string) (time() * 1000), 13, '0') . '.png';
        $png($editedPath, 600, 600, [160, 40, 40]);
        $createdFiles[] = $editedPath;
        $newSizes = wp_get_image_editor($editedPath)->multi_resize(['thumbnail' => ['width' => 150, 'height' => 150, 'crop' => true]]);
        foreach ($newSizes as $size) {
            $createdFiles[] = $uploads['path'] . '/' . $size['file'];
        }
        $backupSizes = ['full-orig' => ['width' => 800, 'height' => 600, 'file' => "{$name}.png"]];
        foreach ($metadata['sizes'] ?? [] as $sizeName => $size) {
            $backupSizes["{$sizeName}-orig"] = $size;
        }
        update_attached_file($attachmentId, $editedPath);
        $edited = $metadata;
        $edited['file'] = _wp_relative_upload_path($editedPath);
        $edited['sizes'] = $newSizes;
        wp_update_attachment_metadata($attachmentId, $edited);

        // Pushed before the kept originals were known to the plugin (the
        // pre-0.2.4 state), then the edited files freed.
        $pushed = (new PushAttachmentService())->push($blogId, $attachmentId);
        update_post_meta($attachmentId, '_wp_attachment_backup_sizes', $backupSizes);
        switch_to_blog($blogId);
        foreach ([$editedPath, ...array_map(static fn ($s) => $uploads['path'] . '/' . $s['file'], $newSizes)] as $path) {
            @unlink($path);
        }
        $keptOriginals = AttachmentFiles::localFiles($attachmentId);
        restore_current_blog();
        $object = $objects->findByAttachment($blogId, $attachmentId);
        $wpdb->update(Tables::objects(), ['has_local_copy' => 0], ['id' => $object->id]);

        return [
            'id' => $attachmentId,
            'object' => $object->id,
            'pushed' => $pushed->success,
            'originals' => array_column($keptOriginals, 'absoluteLocalPath', 'relativeLocalPath'),
        ];
    };
    $keyFor = static function (int $mediaObjectId, string $relativePath) use ($wpdb): ?string {
        return $wpdb->get_var($wpdb->prepare(
            'SELECT object_key FROM ' . Tables::objectFiles() . " WHERE media_object_id = %d AND relative_local_path = %s AND status = 'verified'",
            $mediaObjectId,
            $relativePath
        ));
    };
    $onDisk = static fn (array $paths): int => count(array_filter($paths, 'file_exists'));

    WP_CLI::log('1. Backup off: "push again" pushes the kept originals and frees them right away');
    $a = $makeEditedImage();
    $check($a['pushed'] && count($a['originals']) >= 2 && $objects->findById($a['object'])->hasLocalCopy === false, 'set up: edited file in the bucket and gone locally, ' . count($a['originals']) . ' kept originals on disk');
    $topUp = (new PushAttachmentService())->push($blogId, $a['id']);
    $object = $objects->findById($a['object']);
    $inBucket = 0;
    foreach ($a['originals'] as $rel => $path) {
        $key = $keyFor($a['object'], $rel);
        $inBucket += ($key !== null && $head($sourceBucket, $key) !== null) ? 1 : 0;
    }
    $check($topUp->success && ! $topUp->alreadyOffloaded, 'push again succeeded: ' . $topUp->message);
    $check($inBucket === count($a['originals']), "all kept originals are verified in the bucket ({$inBucket})");
    $check($onDisk($a['originals']) === 0, 'and removed from disk, with no backup to wait for');
    $check($object->isOffloaded() && $object->lastErrorCode === null, 'still offloaded, with no error noted');

    WP_CLI::log('2. Backup on: the sweep frees them once they are mirrored');
    $b = $makeEditedImage();
    $saveSettings($backupBucket);
    $topUp = (new PushAttachmentService())->push($blogId, $b['id']);
    $check($topUp->success && $onDisk($b['originals']) === count($b['originals']), 'push again succeeded and kept the files until they are backed up');

    $sweep = new BackupSweepService();
    $progress = $sweep->start('Kept originals test', null);
    for ($i = 0; is_array($progress) && ! $progress['done'] && $i < 100; $i++) {
        $progress = $sweep->tick();
    }
    $check(is_array($progress) && $progress['done'] && $progress['failed'] === 0, 'the backup run finished with no failures');

    $removalJobs = static fn (int $mediaObjectId): int => (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE media_object_id = %d AND job_type = 'remove_local_copy'",
        $mediaObjectId
    ));
    $check($removalJobs($b['object']) === 1, 'the backup queued the removal, though the main file is not on disk (#65)');
    $check($removalJobs($a['object']) === 0, 'nothing is queued for an attachment with no local files left');

    $md5s = array_map('md5_file', $b['originals']);
    for ($i = 0; $i < 10 && $onDisk($b['originals']) > 0; $i++) {
        (new JobDispatcher())->dispatch();
    }
    $mirrored = 0;
    foreach ($md5s as $rel => $md5) {
        $key = $keyFor($b['object'], $rel);
        $mirrored += ($key !== null && $head($backupBucket, ObjectKeyGenerator::backupCurrent($sourceBucket, $key)) === $md5) ? 1 : 0;
    }
    $check($onDisk($b['originals']) === 0, 'the removal job freed the kept originals');
    $check($mirrored === count($b['originals']), "each one is in the backup bucket ({$mirrored})");
    $check($objects->findById($b['object'])->lastErrorCode === null, 'no error noted');
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
} finally {
    WP_CLI::log('Cleaning up…');

    foreach ($attachmentIds as $attachmentId) {
        switch_to_blog($blogId);
        delete_post_meta($attachmentId, '_wp_attachment_backup_sizes');
        wp_delete_attachment($attachmentId, true);
        restore_current_blog();
    }
    foreach ($createdFiles as $path) {
        @unlink($path);
    }

    foreach ([$sourceBucket, $backupBucket] as $bucket) {
        try {
            foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $bucket]) as $listing) {
                foreach ($listing['Contents'] ?? [] as $item) {
                    $sdk->deleteObject(['Bucket' => $bucket, 'Key' => $item['Key']]);
                }
            }
            $check((int) ($sdk->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) === 0, "cleanup emptied {$bucket}");
        } catch (\Throwable $exception) {
            WP_CLI::warning("Could not empty {$bucket}: " . $exception->getMessage());
        }
    }

    foreach ($wpdb->get_col("SELECT id FROM {$wpdb->base_prefix}network_media_backup_runs") ?: [] as $runId) {
        RunState::delete('network_media_offload_backup_cursor_' . $runId);
    }
    if ($realHistoryReset === null) {
        delete_site_option('network_media_offload_backup_history_reset_at');
    } else {
        update_site_option('network_media_offload_backup_history_reset_at', $realHistoryReset);
    }
    foreach (['bucket_state', 'backup_runs', 'jobs', 'object_files', 'objects', 'site_settings', 'network_settings'] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}network_media_{$table}");
    }
    $wpdb->base_prefix = $realPrefix;
    BucketOwnership::reset();
}

$failures === 0 ? WP_CLI::success('All kept-originals checks passed.') : WP_CLI::error("{$failures} check(s) failed.");
