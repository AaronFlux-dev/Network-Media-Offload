<?php

/**
 * End-to-end check of Phase 7 backup and restore against the real
 * DigitalOcean API — the part unit tests can't prove: that `CopyObject`
 * works between two buckets and keeps the ETag, and that sweep, restore,
 * and retention behave as designed (plan/07-OPEN-QUESTIONS.md #53).
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/backup-restore-e2e.php source=<bucket> backup=<bucket>
 *
 * Isolation, per plan/09-CODING-STANDARDS.md (never mutate real settings
 * to test):
 * - Both buckets must be empty when it starts, or it refuses to run —
 *   a restore deletes files, so it must never point at a real bucket.
 * - The plugin's tables are swapped for throwaway `nmoe2e_` copies for
 *   the whole run. The real tables and settings are only read (for the
 *   saved credentials and region), never written.
 * - Everything it created, in both buckets and the database, is removed
 *   at the end, pass or fail.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\BackupRunRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Services\BackupRestoreService;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\DeleteRemoteFilesService;
use NetworkMediaOffload\Storage\DeliveryUrl;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\ObjectKeyGenerator;

if (! defined('WP_CLI') || ! WP_CLI) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file .../tests/Integration/backup-restore-e2e.php source=<bucket> backup=<bucket>\n");
    exit(1);
}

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
    $listing = $sdk->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1]);

    if (($listing['KeyCount'] ?? 0) > 0) {
        WP_CLI::error("Bucket \"{$bucket}\" is not empty. This test only runs against empty throwaway buckets.");
    }
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if ($condition) {
        WP_CLI::log("  PASS  {$label}");

        return;
    }

    $failures++;
    WP_CLI::log("  FAIL  {$label}");
};

global $wpdb;

$realPrefix = $wpdb->base_prefix;
$wpdb->base_prefix = 'nmoe2e_';
$runTag = 'nmo-e2e/' . gmdate('YmdHis') . '/';
$tempFiles = [];

try {
    Schema::migrate();

    $settingsRepo = new NetworkSettingsRepository();
    $saveSettings = static function (string $backup) use ($settingsRepo, $real, $sourceBucket): void {
        $settingsRepo->save($real->region, $real->accessKey, $real->secretKey, 'shared', $sourceBucket, null, false, false, $backup, 30, null);
    };
    $saveSettings($backupBucket);

    $settings = $settingsRepo->get();
    $source = SpacesClient::forBucket($settings, $sourceBucket);
    $backup = SpacesClient::forBucket($settings, $backupBucket);
    $objectFiles = new MediaObjectFileRepository();
    $runs = new BackupRunRepository();
    $sweep = new BackupSweepService();
    $restore = new BackupRestoreService();

    $wpdb->insert(Tables::objects(), [
        'blog_id' => 1, 'attachment_id' => 999999, 'current_revision' => 1, 'status' => 'offloaded',
        'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql'),
    ]);
    $mediaObjectId = (int) $wpdb->insert_id;

    // A verified file row, as a push would leave it. `$upload = false`
    // records the row without putting anything in the bucket.
    $addFile = static function (string $name, int $revision, bool $upload = true) use ($wpdb, $source, $sourceBucket, $mediaObjectId, $runTag, &$tempFiles): int {
        $content = "{$name} " . uniqid('', true);
        $key = $runTag . $name . '.txt';
        $path = wp_tempnam($name);
        file_put_contents($path, $content);
        $tempFiles[] = $path;

        if ($upload) {
            $source->put($key, $path, 'text/plain');
        }

        $now = current_time('mysql');
        $wpdb->insert(Tables::objectFiles(), [
            'media_object_id' => $mediaObjectId, 'revision' => $revision, 'relative_local_path' => $name . '.txt',
            'object_key' => $key, 'bucket_name' => $sourceBucket, 'file_role' => 'original', 'mime_type' => 'text/plain',
            'expected_size' => strlen($content), 'remote_size' => strlen($content), 'etag' => md5($content),
            'checksum' => md5($content), 'status' => 'verified', 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    };
    $row = static fn (int $id) => $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::objectFiles() . ' WHERE id = %d', $id), ARRAY_A);
    $objectsFor = static fn (array $ids) => array_map(static fn (int $id) => $objectFiles->findByRelativePath($mediaObjectId, (int) $row($id)['revision'], (string) $row($id)['relative_local_path']), $ids);
    $publicStatus = static function (string $key) use ($sourceBucket, $real): int {
        $response = wp_remote_get(DeliveryUrl::build($sourceBucket, $real->region, null, $key) . '?nocache=' . uniqid());

        return (int) wp_remote_retrieve_response_code($response);
    };
    $runSweep = static function () use ($sweep): array {
        $progress = $sweep->start('E2E run', 'integration test');

        for ($i = 0; is_array($progress) && ! $progress['done'] && $i < 100; $i++) {
            $progress = $sweep->tick();
        }

        return is_array($progress) ? $progress : ['error' => $progress];
    };
    $runRestore = static function (int $runId) use ($restore, $sourceBucket): array {
        $progress = $restore->start($sourceBucket, $runId);

        for ($i = 0; is_array($progress) && ! $progress['done'] && $i < 100; $i++) {
            $progress = $restore->tick();
        }

        return is_array($progress) ? $progress : ['error' => $progress];
    };

    WP_CLI::log('1. Mirror: newly verified files are copied into current/ by a sweep');
    $v1 = [$addFile('photo-v1', 1), $addFile('thumb-v1', 1)];
    sleep(2);
    $run1 = $runSweep();
    $check(($run1['mirrored'] ?? null) === 2 && ($run1['failed'] ?? null) === 0, 'sweep mirrored 2 files, 0 failed');

    foreach ($objectsFor($v1) as $file) {
        $copy = $backup->head(ObjectKeyGenerator::backupCurrent($sourceBucket, $file->objectKey));
        $check($copy !== null && $copy['etag'] === $file->etag, "cross-bucket CopyObject kept the MD5 ETag for {$file->relativeLocalPath}");
        $check($file->backedUpAt !== null, "backed_up_at recorded for {$file->relativeLocalPath}");
    }

    $check($runs->find($run1['run_id'])?->status === 'completed', 'run 1 recorded as completed');

    WP_CLI::log('2. Repeat sweep with nothing new is an honest no-op');
    sleep(2);
    $repeat = $runSweep();
    $check(($repeat['mirrored'] ?? null) === 0 && ($repeat['archived'] ?? null) === 0, 'second sweep copied nothing');

    WP_CLI::log('3. Superseded with backup on: marked obsolete, still live until the sweep archives it');
    sleep(2);
    $v2 = [$addFile('photo-v2', 2), $addFile('thumb-v2', 2)];
    $wpdb->update(Tables::objects(), ['current_revision' => 2], ['id' => $mediaObjectId]);
    $removeFailures = (new DeleteRemoteFilesService())->removeFromLiveBucket($settings, $objectsFor($v1));
    $check($removeFailures === 0, 'removal reported no failures');

    foreach ($objectsFor($v1) as $file) {
        $check($file->status === 'obsolete', "{$file->relativeLocalPath} marked obsolete");
        $check($source->head($file->objectKey) !== null, "{$file->relativeLocalPath} still in the live bucket");
    }

    WP_CLI::log('4. Sweep archives-then-deletes obsolete files and mirrors the new ones');
    sleep(2);
    $run2 = $runSweep();
    $check(($run2['archived'] ?? null) === 2 && ($run2['mirrored'] ?? null) === 2, 'run 2 archived 2 and mirrored 2');

    foreach ($objectsFor($v1) as $file) {
        $check($file->status === 'deleted' && $file->archivedAt !== null, "{$file->relativeLocalPath} deleted with archived_at set");
        $check($source->head($file->objectKey) === null, "{$file->relativeLocalPath} gone from the live bucket");
        $archived = $backup->head(ObjectKeyGenerator::backupArchive($sourceBucket, (string) $file->archivedAt, $file->id, $file->objectKey));
        $check($archived !== null && $archived['etag'] === $file->etag, "{$file->relativeLocalPath} in archive/<date>/ with matching ETag");
        $check($backup->head(ObjectKeyGenerator::backupCurrent($sourceBucket, $file->objectKey)) === null, "{$file->relativeLocalPath} removed from current/");
    }

    WP_CLI::log('5. Restore to run 1: v2 removed (archived first), v1 brought back and public');
    $preview = $restore->preview($sourceBucket, $run1['run_id']);
    $check(is_array($preview) && $preview['remove'] === 2 && $preview['restore'] === 2, 'preview: remove 2, bring back 2');

    $active = $runs->start('manual', 'blocker', null);
    $check(is_string($restore->start($sourceBucket, $run1['run_id'])), 'restore refuses to start while a backup is running');
    $check($runs->start('manual', 'second', null) === null, 'a second concurrent backup run cannot start');
    $runs->complete($active->id);

    sleep(2);
    $restored1 = $runRestore($run1['run_id']);
    $check(($restored1['restored'] ?? null) === 2 && ($restored1['removed'] ?? null) === 2 && ($restored1['failed'] ?? null) === 0, 'restore put back 2, removed 2, 0 failed');

    foreach ($objectsFor($v1) as $file) {
        $head = $source->head($file->objectKey);
        $check($file->status === 'verified' && $head !== null && $head['etag'] === $file->etag, "{$file->relativeLocalPath} live again with matching ETag");
        $check($publicStatus($file->objectKey) === 200, "{$file->relativeLocalPath} publicly reachable without credentials");
    }

    foreach ($objectsFor($v2) as $file) {
        $check($file->status === 'deleted' && $source->head($file->objectKey) === null, "{$file->relativeLocalPath} removed from the live bucket");
        $check($backup->head(ObjectKeyGenerator::backupArchive($sourceBucket, (string) $file->archivedAt, $file->id, $file->objectKey)) !== null, "{$file->relativeLocalPath} kept in the archive, not lost");
    }

    $again = $restore->preview($sourceBucket, $run1['run_id']);
    $check(is_array($again) && $again['remove'] === 0 && $again['restore'] === 0, 'repeating the same restore finds nothing to do');

    WP_CLI::log('6. Restore to a later run (run 2): v2 brought back');
    sleep(2);
    $restored2 = $runRestore($run2['run_id']);
    $check(($restored2['restored'] ?? null) === 2 && ($restored2['failed'] ?? null) === 0, 'restore to run 2 put back 2 files');

    foreach ($objectsFor($v2) as $file) {
        $check($file->status === 'verified' && $source->head($file->objectKey) !== null, "{$file->relativeLocalPath} live again");
    }

    WP_CLI::log('7. Failed copy stays obsolete and is never deleted; retention prunes only expired dated folders');
    $missingId = $addFile('never-uploaded', 2, false);
    $wpdb->update(Tables::objectFiles(), ['status' => 'obsolete'], ['id' => $missingId]);

    $expiredKey = ObjectKeyGenerator::backupArchivePrefix($sourceBucket) . '2000-01-01/' . $runTag . 'old.txt';
    $keepKey = ObjectKeyGenerator::backupArchivePrefix($sourceBucket) . 'keepme/' . $runTag . 'keep.txt';
    $backup->put($expiredKey, $tempFiles[0], 'text/plain');
    $backup->put($keepKey, $tempFiles[0], 'text/plain');

    sleep(2);
    $run3 = $runSweep();
    $check(($run3['failed'] ?? null) === 1 && ($run3['done'] ?? false) === true, 'sweep finished with 1 failure instead of looping on it');
    $run3Status = $runs->find($run3['run_id'])?->status;
    $check($run3Status === 'completed_with_errors', "run recorded as completed_with_errors (got: {$run3Status})");
    $check($row($missingId)['status'] === 'obsolete' && $row($missingId)['archived_at'] === null, 'failed row left obsolete, no archived_at, for the next sweep to retry');
    $check($backup->head($expiredKey) === null, 'archive folder older than retention was pruned');
    $check($backup->head($keepKey) !== null, 'non-date folder under archive/ left alone');
    $wpdb->update(Tables::objectFiles(), ['status' => 'deleted'], ['id' => $missingId]);

    WP_CLI::log('7b. Cases found by the independent code review');
    $addRaw = static function (string $key, string $content, string $status, ?string $archivedAt = null) use ($wpdb, $source, $sourceBucket, $mediaObjectId, &$tempFiles): int {
        $path = wp_tempnam('raw');
        file_put_contents($path, $content);
        $tempFiles[] = $path;
        $source->put($key, $path, 'text/plain');
        $now = current_time('mysql');
        $wpdb->insert(Tables::objectFiles(), [
            'media_object_id' => $mediaObjectId, 'revision' => 2, 'relative_local_path' => basename($key) . '-' . uniqid(),
            'object_key' => $key, 'bucket_name' => $sourceBucket, 'file_role' => 'original', 'mime_type' => 'text/plain',
            'expected_size' => strlen($content), 'remote_size' => strlen($content), 'etag' => md5($content),
            'checksum' => md5($content), 'status' => $status, 'archived_at' => $archivedAt,
            'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    };
    $archiveKeyOf = static fn (array $r) => ObjectKeyGenerator::backupArchive($sourceBucket, (string) $r['archived_at'], (int) $r['id'], $r['object_key']);

    // A re-uploaded file shares its key with an older, now-obsolete row.
    $sharedKey = $runTag . 'shared-key.txt';
    $oldOwner = $addRaw($sharedKey, 'old owner bytes', 'obsolete');
    $newOwner = $addRaw($sharedKey, 'new owner bytes', 'verified');
    sleep(1);
    $runSweep();
    $head = $source->head($sharedKey);
    $check($row($oldOwner)['status'] === 'deleted', 'shared key: the older row is retired');
    $check($head !== null && $head['etag'] === md5('new owner bytes'), 'shared key: the live object, now another row\'s, was not deleted');
    $check($row($newOwner)['status'] === 'verified', 'shared key: the live row is untouched');

    // Two versions of one file archived on the same day must both survive.
    $dayKey = $runTag . 'same-day.txt';
    $dayOne = $addRaw($dayKey, 'version one', 'obsolete');
    sleep(1);
    $runSweep();
    $dayTwo = $addRaw($dayKey, 'version two', 'obsolete');
    sleep(1);
    $runSweep();
    $archiveOne = $backup->head($archiveKeyOf($row($dayOne)));
    $archiveTwo = $backup->head($archiveKeyOf($row($dayTwo)));
    $check($archiveOne !== null && $archiveOne['etag'] === md5('version one'), 'same-day archive: the first version is still intact');
    $check($archiveTwo !== null && $archiveTwo['etag'] === md5('version two'), 'same-day archive: the second version is stored separately');

    // A row remembering an archive copy that doesn't exist is archived again.
    $staleKey = $runTag . 'stale.txt';
    $stale = $addRaw($staleKey, 'stale bytes', 'obsolete', '2026-09-01 00:00:00');
    sleep(1);
    $runSweep();
    $staleRow = $row($stale);
    $staleArchive = $backup->head($archiveKeyOf($staleRow));
    $check($staleRow['status'] === 'deleted' && $staleRow['archived_at'] !== '2026-09-01 00:00:00', 'stale archived_at: archived again, record refreshed');
    $check($staleArchive !== null && $staleArchive['etag'] === md5('stale bytes'), 'stale archived_at: the archive copy exists before the live file went');
    $check($source->head($staleKey) === null, 'stale archived_at: live file removed only after that');

    // A second request must not work a run another request is working.
    $locked = $runs->start('manual', 'lock test', null);
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $lockName = 'nmo_' . substr(md5($wpdb->base_prefix . 'backup_sweep'), 0, 24);
    $check((string) $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lockName)) === '1', 'lock: a second connection can take the sweep lock');
    $busy = $sweep->tick();
    $check($busy !== null && $busy['busy'] === true && $busy['done'] === false && $runs->find($locked->id)->isRunning(), 'lock: a tick while another request holds it does no work');
    $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
    $free = $sweep->tick();

    for ($i = 0; $free !== null && ! $free['done'] && $i < 100; $i++) {
        $free = $sweep->tick();
    }

    $check($free !== null && $free['busy'] === false && $runs->find($locked->id)->isRunning() === false, 'lock: once released, the run continues and finishes');

    // Sweep and restore refuse to start over each other.
    set_site_transient('network_media_offload_backup_restore', [
        'bucket' => $sourceBucket, 'restore_point' => '2026-01-01 00:00:00', 'total' => 1, 'removed' => 0,
        'restored' => 0, 'failed' => 0, 'remove_cursor' => 0, 'restore_cursor' => 0,
    ], 60);
    $check(is_string($sweep->start('during restore', null)), 'a backup will not start while a restore is running');
    $check(is_string($restore->start($sourceBucket, $run1['run_id'])), 'a second restore will not start over a running one');
    delete_site_transient('network_media_offload_backup_restore');

    // Turning backup off closes a run that was still open.
    $open = $runs->start('manual', 'left open', null);
    $saveSettings('');
    $sweep->runFromCron();
    $check($runs->find($open->id)->isRunning() === false, 'turning backup off closes a run that was left open');
    $saveSettings($backupBucket);

    WP_CLI::log('8. Cron: a due schedule runs once a day; a later hour waits');
    $currentHour = (int) current_time('G');
    $scheduledRuns = static fn () => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::backupRuns() . " WHERE triggered_by = 'scheduled'");

    if ($currentHour < 23) {
        $settingsRepo->save($real->region, $real->accessKey, $real->secretKey, 'shared', $sourceBucket, null, false, false, $backupBucket, 30, $currentHour + 1);
        $sweep->runFromCron();
        $check($scheduledRuns() === 0, 'schedule for a later hour does not run yet');
    }

    $settingsRepo->save($real->region, $real->accessKey, $real->secretKey, 'shared', $sourceBucket, null, false, false, $backupBucket, 30, $currentHour);
    $sweep->runFromCron();
    $scheduled = $wpdb->get_row('SELECT * FROM ' . Tables::backupRuns() . " WHERE triggered_by = 'scheduled'", ARRAY_A);
    $check($scheduled !== null && $scheduled['completed_at'] !== null && $scheduled['active'] === null, 'due schedule started and finished a run from cron');
    $sweep->runFromCron();
    $check($scheduledRuns() === 1, 'a second cron visit the same day does not start another');

    WP_CLI::log('9. Backup off: removal is immediate, exactly as before Phase 7');
    $saveSettings('');
    $plainId = $addFile('no-backup', 2);
    $plainFile = $objectsFor([$plainId])[0];
    (new DeleteRemoteFilesService())->removeFromLiveBucket($settingsRepo->get(), [$plainFile]);
    $check($row($plainId)['status'] === 'deleted' && $source->head($plainFile->objectKey) === null, 'file deleted from the live bucket immediately');
    $check($settingsRepo->get()->backupScheduledHour === null, 'saved "no schedule" reads back as null, not midnight');
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage());
} finally {
    WP_CLI::log('Cleaning up…');

    foreach ([[$sourceBucket, 'nmo-e2e/'], [$backupBucket, $sourceBucket . '/']] as [$bucket, $prefix]) {
        try {
            $sdk->deleteMatchingObjects($bucket, $prefix);
        } catch (\Throwable $exception) {
            WP_CLI::warning("Could not empty {$bucket}: " . $exception->getMessage());
        }
    }

    delete_site_transient('network_media_offload_backup_restore');

    foreach ($wpdb->get_col("SELECT id FROM {$wpdb->base_prefix}network_media_backup_runs") ?: [] as $runId) {
        delete_site_transient('network_media_offload_backup_cursor_' . $runId);
    }

    foreach (['backup_runs', 'jobs', 'object_files', 'objects', 'site_settings', 'network_settings'] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}network_media_{$table}");
    }

    $wpdb->base_prefix = $realPrefix;

    foreach ($tempFiles as $path) {
        @unlink($path);
    }
}

if ($failures > 0) {
    WP_CLI::error("{$failures} check(s) failed.");
}

WP_CLI::success('All backup/restore checks passed.');
