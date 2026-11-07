<?php

/**
 * Phase 8 end to end against real buckets: only the owning install
 * changes a bucket (Safety Rule 13, plan/12-STAGING-AND-DISASTER-RECOVERY.md
 * Part B and B9).
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/ownership-e2e.php source=<bucket> backup=<bucket>
 *
 * - Both buckets must start empty, and are emptied again afterwards
 *   (markers included).
 * - The plugin's tables are swapped for throwaway `nmoown_` copies, so the
 *   real network's settings, ownership and records are never touched.
 * - Other installs (a staging copy, a new server) are played through the
 *   `network_media_offload_install_fingerprint` filter; a staging push is
 *   played by putting back an earlier snapshot of the database's ownership
 *   rows, exactly what a database push does to them.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Services\BackupRestoreService;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\NetworkAuditService;
use NetworkMediaOffload\Storage\BucketWriteRefused;
use NetworkMediaOffload\Storage\OwnerMarker;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\InstallFingerprint;
use NetworkMediaOffload\Support\NamedLock;
use NetworkMediaOffload\Support\RunState;

if (! defined('WP_CLI') || ! WP_CLI) {
    fwrite(STDERR, "Run this through WP-CLI.\n");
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
$sdk = new S3Client([
    'version' => 'latest',
    'region' => $real->region,
    'endpoint' => SpacesEndpoint::forRegion($real->region),
    'credentials' => ['key' => $real->accessKey, 'secret' => $real->secretKey],
]);

foreach ([$sourceBucket, $backupBucket] as $bucket) {
    if (($sdk->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) > 0) {
        WP_CLI::error("Bucket \"{$bucket}\" is not empty.");
    }
}

global $wpdb;

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};

$realPrefix = $wpdb->base_prefix;
$wpdb->base_prefix = 'nmoown_';
$runTag = 'nmo-own/' . gmdate('YmdHis') . '/';
$tempFiles = [];

// Which install this process is acting as.
$actingAs = null;
$fingerprintFilter = static function (string $fingerprint) use (&$actingAs): string {
    return $actingAs ?? $fingerprint;
};
add_filter('network_media_offload_install_fingerprint', $fingerprintFilter);
$as = static function (?string $install) use (&$actingAs): BucketOwnership {
    $actingAs = $install;
    BucketOwnership::reset();

    return BucketOwnership::instance();
};
// A new request: nothing cached from the last one.
$request = static function (): BucketOwnership {
    BucketOwnership::reset();

    return BucketOwnership::instance();
};

try {
    Schema::migrate();

    $settingsRepo = new NetworkSettingsRepository();
    $settingsRepo->save($real->region, $real->accessKey, $real->secretKey, 'shared', $sourceBucket, null, false, false, $backupBucket, 30, null);
    $settings = $settingsRepo->get();
    $live = InstallFingerprint::compute();
    $jobs = new MediaJobRepository();

    $marker = static function (string $bucket) use ($settings): ?OwnerMarker {
        $raw = new SpacesClient(SpacesEndpoint::forRegion($settings->region), $settings->region, $settings->accessKey, $settings->secretKey, $bucket);

        return OwnerMarker::fromJson($raw->readOwnerMarker());
    };
    $file = static function (string $name) use (&$tempFiles): string {
        $path = wp_tempnam($name);
        file_put_contents($path, $name . ' ' . uniqid('', true));
        $tempFiles[] = $path;

        return $path;
    };
    $put = static function (string $name) use ($settings, $sourceBucket, $runTag, $file): string {
        $key = $runTag . $name . '.txt';
        SpacesClient::forBucket($settings, $sourceBucket)->put($key, $file($name), 'text/plain');

        return $key;
    };
    $refused = static function (callable $write): bool {
        try {
            $write();

            return false;
        } catch (BucketWriteRefused) {
            return true;
        }
    };
    $exists = static function (string $key) use ($sdk, $sourceBucket): bool {
        try {
            $sdk->headObject(['Bucket' => $sourceBucket, 'Key' => $key]);

            return true;
        } catch (\Aws\Exception\AwsException) {
            return false;
        }
    };
    $stateRows = static fn (): array => $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A);
    $putBackStateRows = static function (array $rows) use ($wpdb): void {
        $wpdb->query('DELETE FROM ' . Tables::bucketState());

        foreach ($rows as $row) {
            unset($row['id']);
            $wpdb->insert(Tables::bucketState(), $row);
        }
    };
    // A tracked, verified file in the source bucket, for the audit.
    $tracked = static function (string $name) use ($wpdb, $settings, $sourceBucket, $runTag, $file): int {
        $path = $file($name);
        $key = $runTag . $name . '.txt';
        SpacesClient::forBucket($settings, $sourceBucket)->put($key, $path, 'text/plain');
        $now = current_time('mysql');
        static $attachment = 990000;
        $attachment++;
        $wpdb->insert(Tables::objects(), ['blog_id' => 1, 'attachment_id' => $attachment, 'current_revision' => 1, 'status' => 'offloaded', 'has_local_copy' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $objectId = (int) $wpdb->insert_id;
        $wpdb->insert(Tables::objectFiles(), [
            'media_object_id' => $objectId, 'revision' => 1, 'relative_local_path' => "nmo-own/{$name}.txt", 'object_key' => $key,
            'bucket_name' => $sourceBucket, 'file_role' => 'original', 'mime_type' => 'text/plain', 'expected_size' => filesize($path),
            'remote_size' => filesize($path), 'etag' => md5_file($path), 'checksum' => md5_file($path), 'status' => 'verified',
            'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $objectId;
    };
    $pushJob = static function () use ($wpdb, $jobs): int {
        static $attachment = 980000;
        $attachment++;
        $now = current_time('mysql');
        $wpdb->insert(Tables::objects(), ['blog_id' => 1, 'attachment_id' => $attachment, 'current_revision' => 1, 'status' => 'queued', 'created_at' => $now, 'updated_at' => $now]);

        return $jobs->create(1, (int) $wpdb->insert_id, 1)->id;
    };
    $job = static fn (int $id): array => $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::jobs() . ' WHERE id = %d', $id), ARRAY_A);

    WP_CLI::log('1. Unclaimed: nothing is written until the live install claims');
    $owner = $as(null);
    $check($owner->installState() === BucketOwnership::UNCLAIMED, 'a new network starts unclaimed');
    $check($refused(fn () => $put('unclaimed')), 'a write is refused');
    $check($marker($sourceBucket) === null, 'no marker was written');
    $jobId = $pushJob();
    (new JobDispatcher())->dispatch();
    $check($job($jobId)['status'] === 'pending' && (int) $job($jobId)['attempts'] === 0, 'a push job is not even claimed, and uses no attempt');

    WP_CLI::log('2. Claim, then each request that writes raises the sequence');
    $check($owner->claim() === null && $owner->installState() === BucketOwnership::OWNER, 'claimed');
    $put('first');
    $first = $marker($sourceBucket);
    $check($first !== null && $first->fingerprint === $live && $first->sequence === 1, 'the first write wrote the marker, sequence 1');
    $put('same-request');
    $check($marker($sourceBucket)->sequence === 1, 'more writes in the same request leave it alone');
    $request();
    $put('second-request');
    $check($marker($sourceBucket)->sequence === 2 && (new \NetworkMediaOffload\Persistence\BucketStateRepository())->get($sourceBucket)->sequence === 2, 'the next request raised it to 2, in the database too');
    (new JobDispatcher())->dispatch();
    // It then fails for its own reason (the fake attachment has no file).
    $check((int) $job($jobId)['attempts'] === 1 && $job($jobId)['last_error_code'] !== 'waiting_for_owner', 'once claimed, the owner runs the waiting push job');
    $wpdb->query('DELETE FROM ' . Tables::jobs());

    WP_CLI::log('3. A copy (staging): reads only, writes nothing, starts nothing');
    $copy = $as('staging-install');
    $check($copy->installState() === BucketOwnership::COPY, 'the same database under another install is a copy');
    $before = $marker($sourceBucket);
    $key = $runTag . 'first.txt';
    $check($refused(fn () => $put('from-staging')), 'a put is refused');
    $check($refused(fn () => SpacesClient::forBucket($settings, $sourceBucket)->delete($key)), 'a delete is refused');
    $check($refused(fn () => SpacesClient::forBucket($settings, $backupBucket)->copy($sourceBucket, $key, 'x')), 'a copy into the backup bucket is refused');
    $check($exists($key) && $marker($sourceBucket)->sequence === $before->sequence, 'the bucket and the marker are unchanged');
    $check(SpacesClient::forBucket($settings, $sourceBucket)->head($key) !== null, 'reading still works');
    $jobId = $pushJob();
    (new JobDispatcher())->dispatch();
    $check($job($jobId)['status'] === 'pending' && (int) $job($jobId)['attempts'] === 0, 'a push job is not claimed and uses no attempt');
    $copyReason = $copy->refusal($sourceBucket, true);
    $check($copyReason !== null && str_contains($copyReason, 'copy of the live database'), 'the reason says it is a copy');
    $check((new BackupSweepService())->start('copy', null) === $copyReason, 'Back up now is refused with that reason');
    $check((new NetworkAuditService())->start($sourceBucket) === $copyReason, 'the network audit is refused with that reason');
    $check((new BackupRestoreService())->start($sourceBucket, 1) === $copyReason, 'a restore is refused with that reason');
    $wpdb->query('DELETE FROM ' . Tables::jobs());
    $wpdb->query('DELETE FROM ' . Tables::objects());

    WP_CLI::log('4. A staging database pushed onto live: behind, audit, then current');
    $owner = $as(null);
    $objectId = $tracked('audited');
    $stagingSnapshot = $stateRows();
    $request();
    $put('live-after-clone');
    $put('to-delete');
    $putBackStateRows($stagingSnapshot);
    $owner = $request();
    $check($owner->state($sourceBucket) === BucketOwnership::BEHIND, 'found behind: the marker is ahead of the pushed database');
    $check($owner->isBlocked($sourceBucket, true) && ! $owner->isBlocked($sourceBucket, false), 'deletes blocked, pushes allowed');
    $check(! $refused(fn () => $put('push-while-behind')), 'a push still works');
    $check($refused(fn () => SpacesClient::forBucket($settings, $sourceBucket)->delete($runTag . 'to-delete.txt')) && $exists($runTag . 'to-delete.txt'), 'a delete is refused, the file is still there');
    $request();
    $check($owner->state($sourceBucket) === BucketOwnership::BEHIND, 'still behind in the next request, although the push raised the sequence');
    $check(is_string($owner->markCurrent($sourceBucket)), '"Mark this database as current" is refused before an audit');
    $audit = new NetworkAuditService();
    $progress = $audit->start($sourceBucket);
    for ($i = 0; is_array($progress) && ! $progress['done'] && $i < 50; $i++) {
        $progress = $audit->tick();
    }
    $check(is_array($progress) && $progress['done'] && $progress['failed'] === 0, 'the network audit runs while behind');
    $owner = $request();
    $check($owner->auditFinishedSinceBehind($sourceBucket) && $owner->markCurrent($sourceBucket) === null, 'marked current after the audit');
    $owner = $request();
    $check($owner->state($sourceBucket) === BucketOwnership::CURRENT, 'current again');
    $check(! $refused(fn () => SpacesClient::forBucket($settings, $sourceBucket)->delete($runTag . 'to-delete.txt')) && ! $exists($runTag . 'to-delete.txt'), 'deletes work again');

    WP_CLI::log('5. A database pushed with no live writes since: nothing pauses');
    $snapshot = $stateRows();
    $putBackStateRows($snapshot);
    $check($request()->state($sourceBucket) === BucketOwnership::CURRENT, 'equal sequences stay current');

    WP_CLI::log('6. Two installs with the same fingerprint can never both be current (E22)');
    $databaseA = $stateRows();
    $request();
    $put('a-writes');
    $databaseA = $stateRows();
    $databaseB = $snapshot; // older
    $putBackStateRows($databaseB);
    $request();
    $put('b-writes');
    $check($request()->state($sourceBucket) === BucketOwnership::BEHIND, 'B, writing second, is behind');
    $databaseB = $stateRows();
    $putBackStateRows($databaseA);
    $check($request()->state($sourceBucket) === BucketOwnership::BEHIND, 'and A, now older than the bucket, is behind too');
    $wpdb->query('UPDATE ' . Tables::bucketState() . ' SET behind_since = NULL, sequence = ' . (int) $marker($sourceBucket)->sequence);

    WP_CLI::log('7. Another install took over a bucket: Conflict, then take it back');
    $raw = new SpacesClient(SpacesEndpoint::forRegion($settings->region), $settings->region, $settings->accessKey, $settings->secretKey, $sourceBucket);
    $sequence = $marker($sourceBucket)->sequence;
    $raw->writeOwnerMarker((new OwnerMarker('new-server-install', $sequence, 'example.org (new-server)', gmdate('Y-m-d H:i:s')))->toJson());
    $owner = $request();
    $check($owner->state($sourceBucket) === BucketOwnership::CONFLICT, 'a marker naming another install is a Conflict');
    $check($refused(fn () => $put('during-conflict')), 'writes are refused');
    $check(is_string($owner->takeOver('wrong.example')), 'taking over from an owner that wrote within a day needs the domain typed');
    $check($owner->takeOver($owner->networkDomain()) === null, 'taken over with the domain typed');
    $after = $marker($sourceBucket);
    $check($after->fingerprint === $live && $after->sequence === $sequence, 'the marker names this install again, sequence kept');
    $check($request()->state($sourceBucket) === BucketOwnership::CURRENT, 'current again');

    WP_CLI::log('8. A real move: the copy on the new server becomes the live install');
    $newServer = $as('new-server-install');
    $check($newServer->installState() === BucketOwnership::COPY, 'the new server starts as a copy');
    $check($newServer->takeOver($newServer->networkDomain()) === null && $newServer->installState() === BucketOwnership::OWNER, '"Make this the live install" there');
    $old = $as(null);
    $check($old->installState() === BucketOwnership::COPY && $refused(fn () => $put('old-server')), 'the old server is now a copy and writes nothing');
    $old->takeOver($old->networkDomain());

    WP_CLI::log('9. Marker deleted, bucket intact (E5); then the bucket emptied (E6)');
    $owner = $as(null);
    $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => OwnerMarker::KEY]);
    $request();
    $put('after-marker-lost');
    $check($marker($sourceBucket) !== null && (new \NetworkMediaOffload\Persistence\BucketStateRepository())->get($sourceBucket)->markerLostAt === null, 'the marker is written again, no alarm while the files are there');
    $auditedKey = $wpdb->get_var($wpdb->prepare('SELECT object_key FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d', $objectId));
    $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => OwnerMarker::KEY]);
    $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => $auditedKey]);
    $wpdb->update(Tables::objectFiles(), ['verified_at' => gmdate('Y-m-d H:i:s', time() + 60)], ['media_object_id' => $objectId]);
    $request();
    $put('after-bucket-emptied');
    $check((new \NetworkMediaOffload\Persistence\BucketStateRepository())->get($sourceBucket)->markerLostAt !== null, 'marker and latest file both gone: flagged, so the screen asks for the audit');
    (new NetworkAuditService())->start($sourceBucket);
    $check((new \NetworkMediaOffload\Persistence\BucketStateRepository())->get($sourceBucket)->markerLostAt === null, 'starting that audit clears the flag');
    RunState::delete('network_media_offload_network_audit');
    $wpdb->query('DELETE FROM ' . Tables::jobs());

    WP_CLI::log('10. A bucket that can\'t be reached: no writes, and the work fails as before (E8)');
    $missing = 'nmo-no-such-bucket-' . strtolower(wp_generate_password(8, false));
    $owner = $request();
    $check($owner->state($missing) === BucketOwnership::UNREACHABLE && ! $owner->isBlocked($missing, true), 'unreachable, not blocked by ownership');
    $threw = false;
    try {
        SpacesClient::forBucket($settings, $missing)->put('x', $file('x'), 'text/plain');
    } catch (\Throwable) {
        $threw = true;
    }
    $check($threw, 'the write fails before anything is sent');

    WP_CLI::log('11. Lock names are per install (E1)');
    $scoped = new \ReflectionMethod(NamedLock::class, 'scoped');
    $as(null);
    $liveLock = $scoped->invoke(null, 'backup_sweep');
    $as('staging-install');
    $check($liveLock !== $scoped->invoke(null, 'backup_sweep'), 'live and a staging copy on one database server use different lock names');
    $as(null);
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
} finally {
    WP_CLI::log('Cleaning up…');
    remove_filter('network_media_offload_install_fingerprint', $fingerprintFilter);
    RunState::delete('network_media_offload_network_audit');

    foreach ([$sourceBucket, $backupBucket] as $bucket) {
        foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $bucket]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $sdk->deleteObject(['Bucket' => $bucket, 'Key' => $object['Key']]);
            }
        }
    }

    foreach (['bucket_state', 'backup_runs', 'jobs', 'object_files', 'objects', 'site_settings', 'network_settings'] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}network_media_{$table}");
    }

    $wpdb->base_prefix = $realPrefix;
    BucketOwnership::reset();

    foreach ($tempFiles as $path) {
        @unlink($path);
    }
}

if ($failures > 0) {
    WP_CLI::error("{$failures} check(s) failed.");
}

WP_CLI::success('All ownership checks passed.');
