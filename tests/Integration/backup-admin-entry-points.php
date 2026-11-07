<?php

/**
 * Phase 7's admin actions driven through WordPress's real entry points
 * (network/edit.php, admin-ajax.php) over HTTP, with a real logged-in
 * super admin's cookies and the nonces the real page hands out — not by
 * calling controller methods directly (plan/09-CODING-STANDARDS.md,
 * "Testing"). Covers: the settings form, "Back up now", restore preview
 * and run, and the guards (no nonce, an unbackedup bucket).
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/backup-admin-entry-points.php source=<bucket> backup=<bucket>
 *
 * `source` must be the bucket site 1 already pushes to, and both buckets
 * must start empty. Unlike backup-restore-e2e.php this uses the real
 * tables (the screen reads them), so it snapshots the network settings
 * row first and puts it back afterward, and removes the attachments,
 * records, runs, and bucket objects it created, pass or fail.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Storage\SpacesEndpoint;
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
$blogId = 1;
$settingsRepo = new NetworkSettingsRepository();
$real = $settingsRepo->get();
$siteSettings = (new SiteSettingsRepository())->get($blogId);

if ($sourceBucket === '' || $backupBucket === '' || $real->bucketNameForSite($siteSettings) !== $sourceBucket) {
    WP_CLI::error("Pass source=<the bucket site {$blogId} pushes to> backup=<an empty throwaway bucket>.");
}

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

$settingsSnapshot = $wpdb->get_row('SELECT * FROM ' . Tables::networkSettings() . ' LIMIT 1', ARRAY_A);
$historyResetSnapshot = get_site_option('network_media_offload_backup_history_reset_at', null);
// Writing to the test buckets raises their ownership sequence (Phase 8);
// put this database's record of that back afterwards.
$bucketStateSnapshot = $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A);

if (\NetworkMediaOffload\Services\BucketOwnership::instance()->installState() !== \NetworkMediaOffload\Services\BucketOwnership::OWNER) {
    WP_CLI::error('This site has not claimed its buckets (Network Media Offload network screen), so it writes nothing to them.');
}
$attachmentIds = [];
$tempFiles = [];

// A real super admin session: the same cookies a browser would hold.
$admin = get_user_by('login', get_super_admins()[0]);
$expiration = time() + HOUR_IN_SECONDS;
$sessionToken = WP_Session_Tokens::get_instance($admin->ID)->create($expiration);
$cookies = [
    AUTH_COOKIE => wp_generate_auth_cookie($admin->ID, $expiration, 'auth', $sessionToken),
    LOGGED_IN_COOKIE => wp_generate_auth_cookie($admin->ID, $expiration, 'logged_in', $sessionToken),
];

$request = static function (string $method, string $url, array $body = []) use ($cookies): array {
    $response = wp_remote_request($url, [
        'method' => $method,
        'body' => $body,
        'cookies' => $cookies,
        'redirection' => 0,
        'timeout' => 120,
    ]);

    if (is_wp_error($response)) {
        throw new RuntimeException($response->get_error_message());
    }

    return [
        'code' => (int) wp_remote_retrieve_response_code($response),
        'body' => (string) wp_remote_retrieve_body($response),
        'location' => (string) wp_remote_retrieve_header($response, 'location'),
    ];
};

$settingsUrl = network_admin_url('admin.php?page=network-media-offload');
$ajaxUrl = admin_url('admin-ajax.php');

$loadPage = static function () use ($request, $settingsUrl): array {
    $page = $request('GET', $settingsUrl);
    preg_match('/name="_wpnonce" value="([^"]+)"/', $page['body'], $saveNonce);
    preg_match('/var networkMediaOffloadSettings = (\{.*?\});/s', $page['body'], $localized);

    return [$page, $saveNonce[1] ?? '', json_decode($localized[1] ?? '{}', true) ?: []];
};

$ajax = static function (string $action, string $nonce, array $fields = []) use ($request, $ajaxUrl): array {
    $response = $request('POST', $ajaxUrl, ['action' => $action, '_ajax_nonce' => $nonce] + $fields);

    return [$response['code'], json_decode($response['body'], true)];
};

$drive = static function (string $kind, string $nonce, array $fields) use ($ajax): ?array {
    [, $json] = $ajax("network_media_offload_start_{$kind}", $nonce, $fields);

    for ($i = 0; ($json['success'] ?? false) && ! $json['data']['done'] && $i < 100; $i++) {
        [, $json] = $ajax("network_media_offload_tick_{$kind}", $nonce, $fields);
    }

    return ($json['success'] ?? false) ? $json['data'] : null;
};

// Every field the real form posts, from the current settings plus overrides.
$saveForm = static function (string $nonce, array $overrides) use ($request, $real, $siteSettings, $blogId): array {
    $fields = [
        '_wpnonce' => $nonce,
        'action' => 'network-media-offload',
        'region' => $real->region,
        'bucket_mode' => $real->bucketMode,
        'shared_bucket_name' => $real->sharedBucketName,
        'shared_delivery_domain' => (string) $real->sharedDeliveryDomain,
        "dedicated_bucket[{$blogId}]" => $siteSettings->dedicatedBucketName,
        "dedicated_delivery_domain[{$blogId}]" => (string) $siteSettings->dedicatedDeliveryDomain,
    ] + $overrides;

    return $request('POST', network_admin_url('edit.php?action=network-media-offload'), $fields);
};

$importImage = static function (string $name) use ($blogId, &$attachmentIds, &$tempFiles): int {
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $path = get_temp_dir() . $name . '-' . uniqid() . '.png';
    copy(ABSPATH . 'wp-admin/images/w-logo-blue.png', $path);
    $tempFiles[] = $path;

    switch_to_blog($blogId);

    try {
        $id = media_handle_sideload(['name' => basename($path), 'tmp_name' => $path], 0);
    } finally {
        restore_current_blog();
    }

    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }

    $attachmentIds[] = (int) $id;

    return (int) $id;
};

$objectStatus = static fn (int $attachmentId) => $wpdb->get_var($wpdb->prepare(
    'SELECT status FROM ' . Tables::objects() . ' WHERE blog_id = %d AND attachment_id = %d',
    $blogId,
    $attachmentId
));

$runIdsBefore = $wpdb->get_col('SELECT id FROM ' . Tables::backupRuns());

try {
    WP_CLI::log('1. Settings form through network/edit.php');
    [$page, $saveNonce] = $loadPage();
    $check($page['code'] === 200 && str_contains($page['body'], 'nmo-backup-bucket'), 'settings page renders the Backup section');

    $saved = $saveForm($saveNonce, ['backup_bucket_name' => $backupBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '0']);
    $settings = $settingsRepo->get();
    $check($saved['code'] === 302 && str_contains($saved['location'], 'updated=1'), 'save redirects back with "Settings saved"');
    $check($settings->backupBucketName === $backupBucket && $settings->backupRetentionDays === 7, 'backup bucket and retention saved');
    $check($settings->backupScheduledHour === 0, 'hour 0 saved as midnight');
    $check($settings->hasCredentials() && $settings->region === $real->region, 'credentials and region untouched by the save');

    [$page] = $loadPage();
    $check(! str_contains($page['body'], 'id="nmo-backup-now"'), '"Back up now" hidden while a schedule is set');

    $saveForm($saveNonce, ['backup_bucket_name' => $backupBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    $check($settingsRepo->get()->backupScheduledHour === null, 'blank hour saved as no schedule');

    [$page, , $localized] = $loadPage();
    $check(str_contains($page['body'], 'id="nmo-backup-now"'), '"Back up now" shown with no schedule');
    $check(str_contains($page['body'], 'nothing to restore yet'), 'restore section says there is nothing to restore before any backup');
    $check(! str_contains($page['body'], 'Backups will fail until this is fixed'), 'no backup-bucket error after saving a reachable backup bucket');

    WP_CLI::log('1b. Backup bucket checks: Test Connection and save');
    // Same 404 NoSuchBucket DigitalOcean returns for a bucket in another
    // region (confirmed live), without needing a second-region bucket.
    $missingBucket = 'nmo-no-such-bucket-' . strtolower(wp_generate_password(8, false));
    $testFields = static fn (string $backup) => [
        'region' => $real->region,
        'bucket_mode' => $real->bucketMode,
        'shared_bucket_name' => $real->sharedBucketName,
        "dedicated_bucket[{$blogId}]" => $siteSettings->dedicatedBucketName,
        'backup_bucket_name' => $backup,
    ];

    [, $good] = $ajax('network_media_offload_test_connection', $localized['testNonce'], $testFields($backupBucket));
    $check(($good['success'] ?? false) && str_contains($good['data']['message'], 'backup bucket'), 'Test Connection confirms a reachable backup bucket');

    [, $live] = $ajax('network_media_offload_test_connection', $localized['testNonce'], $testFields($sourceBucket));
    $check(($live['success'] ?? true) === false && str_contains($live['data']['message'], 'also used for live files'), 'Test Connection refuses a live bucket as the backup bucket');

    [, $missing] = $ajax('network_media_offload_test_connection', $localized['testNonce'], $testFields($missingBucket));
    $check(($missing['success'] ?? true) === false && str_contains($missing['data']['message'], 'same region'), 'Test Connection explains an unreachable backup bucket, including the same-region rule');

    [, $none] = $ajax('network_media_offload_test_connection', $localized['testNonce'], $testFields(''));
    $check(($none['success'] ?? false) && ! str_contains($none['data']['message'], 'backup'), 'Test Connection with backup off checks only the live buckets');

    $saveForm($saveNonce, ['backup_bucket_name' => $missingBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    $check($settingsRepo->get()->backupBucketName === $missingBucket, 'settings still save when the backup bucket is unreachable');
    [$page] = $loadPage();
    $check(str_contains($page['body'], 'Backups will fail until this is fixed'), 'saving an unreachable backup bucket shows an error');
    [$page] = $loadPage();
    $check(! str_contains($page['body'], 'Backups will fail until this is fixed'), 'that error is shown once, not on every visit');

    $saveForm($saveNonce, ['backup_bucket_name' => $backupBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    [$page, , $localized] = $loadPage();

    WP_CLI::log('2. Guards on the AJAX entry points');
    [$code, $json] = $ajax('network_media_offload_start_backup', 'not-a-nonce');
    $check($code === 403 || $json === -1 || ($json['success'] ?? null) === false, 'start_backup with a bad nonce is refused');
    $anonymous = wp_remote_post($ajaxUrl, ['body' => ['action' => 'network_media_offload_start_backup']]);
    // WordPress answers an action with no logged-out handler with a 400
    // (body "0" on some versions, empty on others).
    $check(
        wp_remote_retrieve_response_code($anonymous) === 400 && $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::backupRuns() . ' WHERE active = 1') === '0',
        'start_backup with no login is refused and starts nothing'
    );

    WP_CLI::log('3. A real upload pushed to the bucket, then "Back up now"');
    $first = $importImage('nmo-entry-first');
    $drive('queue_drain', $localized['queueDrainNonce'], []);
    $check($objectStatus($first) === 'offloaded', 'uploaded image was pushed by "Process queue now"');

    $run = $drive('backup', $localized['backupNonce'], ['name' => 'Entry point test', 'note' => 'before second upload']);
    $check($run !== null && $run['done'] && $run['mirrored'] >= 1, 'backup run finished and copied the new upload');
    $runRow = $run !== null ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::backupRuns() . ' WHERE id = %d', $run['run_id']), ARRAY_A) : null;
    $check(($runRow['name'] ?? '') === 'Entry point test' && ($runRow['note'] ?? '') === 'before second upload', 'run name and note saved');

    $mirroredCount = static fn () => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::objectFiles() . ' WHERE backed_up_at IS NOT NULL');
    $check($mirroredCount() > 0, 'the backup recorded the files it mirrored');
    $saveForm($saveNonce, ['backup_bucket_name' => $missingBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    $check($mirroredCount() === 0, 'changing the backup bucket clears the mirrored markers so everything is mirrored again');
    $saveForm($saveNonce, ['backup_bucket_name' => $backupBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    $check($mirroredCount() === 0 && $settingsRepo->get()->backupBucketName === $backupBucket, 'switching back restores the setting');
    $drive('backup', $localized['backupNonce'], ['name' => 'Re-mirror', 'note' => '']);
    $check($mirroredCount() > 0, 'the next backup mirrors the files into the new bucket');

    // A live bucket must never be accepted as the backup bucket.
    $saveForm($saveNonce, ['backup_bucket_name' => $sourceBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    $check($settingsRepo->get()->backupBucketName === '', 'a live bucket as the backup bucket is not saved: backup stays off');
    [$page] = $loadPage();
    $check(str_contains($page['body'], 'is also used for live files') && str_contains($page['body'], 'Backup was not turned on'), 'the screen says why');
    $saveForm($saveNonce, ['backup_bucket_name' => $backupBucket, 'backup_retention_days' => '7', 'backup_scheduled_hour' => '']);
    // Backup was off in between, so the bucket counts as changed and the
    // files are mirrored again.
    $drive('backup', $localized['backupNonce'], ['name' => 'Re-mirror again', 'note' => '']);
    [$page, , $localized] = $loadPage();

    // This site already has verified records pointing at buckets that no
    // longer exist, so this run has real failed copies to report.
    if ((int) ($runRow['files_failed'] ?? 0) > 0) {
        [$page] = $loadPage();
        $check(str_contains($page['body'], 'could not copy ' . $runRow['files_failed'] . ' file(s)'), 'warning shows the last backup\'s failed copies');
    } else {
        WP_CLI::log('  SKIP  failed-copies warning: this run had no failed copies');
    }

    sleep(2);
    $second = $importImage('nmo-entry-second');
    $drive('queue_drain', $localized['queueDrainNonce'], []);
    $check($objectStatus($second) === 'offloaded', 'second image pushed');
    $secondFileIds = array_map('intval', $wpdb->get_col($wpdb->prepare(
        'SELECT f.id FROM ' . Tables::objectFiles() . ' f JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id
         WHERE o.blog_id = %d AND o.attachment_id = %d AND f.status = 'verified'",
        $blogId,
        $second
    )));

    WP_CLI::log('4. Restore through the screen: preview, refuse a wrong bucket, run');
    [$page, , $localized] = $loadPage();
    $check(str_contains($page['body'], 'value="' . $run['run_id'] . '"'), 'finished run is listed as a restore point');
    $check(str_contains($page['body'], '<option value="' . $sourceBucket . '"'), 'source bucket offered in the restore dropdown');

    [, $wrong] = $ajax('network_media_offload_preview_restore', $localized['restoreNonce'], ['bucket' => 'gonsd', 'run_id' => $run['run_id']]);
    $check(($wrong['success'] ?? true) === false, 'a bucket with no backups is refused');

    [, $preview] = $ajax('network_media_offload_preview_restore', $localized['restoreNonce'], ['bucket' => $sourceBucket, 'run_id' => $run['run_id']]);
    $check(($preview['data']['remove'] ?? null) === count($secondFileIds) && ($preview['data']['restore'] ?? null) === 0, 'preview: remove the second upload\'s files, bring back none');

    $restored = $drive('restore', $localized['restoreNonce'], ['bucket' => $sourceBucket, 'run_id' => $run['run_id']]);
    $check($restored !== null && $restored['removed'] === count($secondFileIds) && $restored['failed'] === 0, 'restore removed the files added since');

    $exists = static function (string $bucket, string $key) use ($sdk): bool {
        try {
            $sdk->headObject(['Bucket' => $bucket, 'Key' => $key]);

            return true;
        } catch (\Aws\Exception\AwsException) {
            return false;
        }
    };
    $stillLive = 0;
    $archived = 0;

    foreach ($secondFileIds as $fileId) {
        $file = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::objectFiles() . ' WHERE id = %d', $fileId), ARRAY_A);
        $stillLive += $exists($sourceBucket, $file['object_key']) ? 1 : 0;
        $archived += $file['status'] === 'deleted' && $file['archived_at'] !== null
            && $exists($backupBucket, \NetworkMediaOffload\Support\ObjectKeyGenerator::backupArchive($sourceBucket, $file['archived_at'], (int) $file['id'], $file['object_key'])) ? 1 : 0;
    }

    $check($stillLive === 0, 'second upload no longer in the live bucket');
    $check($archived === count($secondFileIds), 'second upload kept in the backup archive, row marked deleted');

    [, $again] = $ajax('network_media_offload_preview_restore', $localized['restoreNonce'], ['bucket' => $sourceBucket, 'run_id' => $run['run_id']]);
    $check(($again['data']['remove'] ?? null) === 0 && ($again['data']['restore'] ?? null) === 0, 'the same restore again has nothing to do');

    WP_CLI::log('5. Recovery from backup through the screens (plan/12-STAGING-AND-DISASTER-RECOVERY.md Part A)');
    $firstFiles = $wpdb->get_results($wpdb->prepare(
        'SELECT f.* FROM ' . Tables::objectFiles() . ' f JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id AND o.current_revision = f.revision
         WHERE o.blog_id = %d AND o.attachment_id = %d AND f.status = 'verified'",
        $blogId,
        $first
    ), ARRAY_A);
    $liveEtag = static function (string $key) use ($sdk, $sourceBucket): ?string {
        try {
            return trim((string) $sdk->headObject(['Bucket' => $sourceBucket, 'Key' => $key])['ETag'], '"');
        } catch (\Aws\Exception\AwsException) {
            return null;
        }
    };

    // Every file of the first upload deleted in the DigitalOcean dashboard.
    foreach ($firstFiles as $file) {
        $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => $file['object_key']]);
    }

    [$page, , $localized] = $loadPage();
    $check(str_contains($page['body'], 'id="nmo-network-audit-start"') && str_contains($page['body'], '<option value="' . $sourceBucket . '"'), 'network screen offers "Audit all sites using this bucket" for the live bucket');
    [, $badNonce] = $ajax('network_media_offload_start_network_audit', 'not-a-nonce', ['bucket' => $sourceBucket]);
    $check(($badNonce['success'] ?? false) === false, 'network audit with a bad nonce is refused');

    $audited = $drive('network_audit', $localized['networkAuditNonce'], ['bucket' => $sourceBucket]);
    $check($audited !== null && $audited['done'] && $audited['failed'] === 0 && $audited['total'] >= 1, 'network audit ran to completion through admin-ajax.php');
    $back = 0;

    foreach ($firstFiles as $file) {
        $back += $liveEtag($file['object_key']) === $file['etag'] ? 1 : 0;
    }

    $check($firstFiles !== [] && $back === count($firstFiles), 'every deleted file was copied back from the backup, same content');
    $check($objectStatus($first) === 'offloaded', 'the attachment is still offloaded');

    // A different file put at the original's key: never overwritten
    // until the site admin confirms "Restore from backup".
    $original = $firstFiles[0];
    $intruder = get_temp_dir() . 'nmo-intruder-' . uniqid() . '.txt';
    file_put_contents($intruder, 'not the original');
    $tempFiles[] = $intruder;
    $sdk->putObject(['Bucket' => $sourceBucket, 'Key' => $original['object_key'], 'SourceFile' => $intruder]);
    $drive('network_audit', $localized['networkAuditNonce'], ['bucket' => $sourceBucket]);
    $check($liveEtag($original['object_key']) === md5('not the original'), 'different file: the audit left it in place');
    $check($objectStatus($first) === 'missing', 'different file: the attachment is listed as missing');

    $sitePage = $request('GET', get_admin_url($blogId, 'upload.php?page=network-media-offload-site'));
    preg_match('/class="button button-small nmo-restore-from-backup-link"\s+href="([^"]+)"/', $sitePage['body'], $restoreLink);
    $check($sitePage['code'] === 200 && isset($restoreLink[1]) && str_contains($sitePage['body'], 'replaced by a different file'), 'site screen shows the finding with a "Restore from backup" button');

    if (isset($restoreLink[1])) {
        $followed = $request('GET', html_entity_decode($restoreLink[1]));
        $check($followed['code'] === 302, '"Restore from backup" link redirects back to the screen');
        $check($liveEtag($original['object_key']) === $original['etag'], '"Restore from backup" put the original back');
        $check($objectStatus($first) === 'offloaded', 'the attachment is offloaded again');
    }

    $forged = $request('GET', admin_url('admin-post.php?action=network_media_offload_restore_from_backup&attachment_id=' . $first . '&_wpnonce=forged'));
    $check($forged['code'] !== 302 || ! str_contains($forged['location'], 'updated=1'), '"Restore from backup" with a forged nonce is refused');
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage());
} finally {
    WP_CLI::log('Cleaning up…');

    if ($settingsSnapshot !== null) {
        $id = (int) $settingsSnapshot['id'];
        unset($settingsSnapshot['id']);
        $wpdb->update(Tables::networkSettings(), $settingsSnapshot, ['id' => $id]);
    }

    switch_to_blog($blogId);

    foreach ($attachmentIds as $attachmentId) {
        wp_delete_attachment($attachmentId, true);
    }

    restore_current_blog();

    if ($attachmentIds !== []) {
        $placeholders = implode(',', array_fill(0, count($attachmentIds), '%d'));
        $objectIds = $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM ' . Tables::objects() . " WHERE blog_id = %d AND attachment_id IN ({$placeholders})",
            $blogId,
            ...$attachmentIds
        ));

        if ($objectIds !== []) {
            $objectPlaceholders = implode(',', array_fill(0, count($objectIds), '%d'));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::jobs() . " WHERE media_object_id IN ({$objectPlaceholders})", ...$objectIds));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::objectFiles() . " WHERE media_object_id IN ({$objectPlaceholders})", ...$objectIds));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::objects() . " WHERE id IN ({$objectPlaceholders})", ...$objectIds));
        }
    }

    foreach ($wpdb->get_col('SELECT id FROM ' . Tables::backupRuns()) as $runId) {
        if (! in_array($runId, $runIdsBefore, true)) {
            RunState::delete('network_media_offload_backup_cursor_' . $runId);
            $wpdb->delete(Tables::backupRuns(), ['id' => (int) $runId]);
        }
    }

    RunState::delete('network_media_offload_backup_restore');
    RunState::delete('network_media_offload_network_audit');

    if ($historyResetSnapshot === null) {
        delete_site_option('network_media_offload_backup_history_reset_at');
    } else {
        update_site_option('network_media_offload_backup_history_reset_at', $historyResetSnapshot);
    }

    $wpdb->query('DELETE FROM ' . Tables::bucketState());

    foreach ($bucketStateSnapshot as $stateRow) {
        $wpdb->insert(Tables::bucketState(), $stateRow);
    }

    // Both buckets were verified empty at the start, so everything in
    // them now was created by this test.
    foreach ([$sourceBucket, $backupBucket] as $bucket) {
        $remaining = $sdk->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1])['KeyCount'] ?? 0;

        if ($remaining > 0) {
            foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $bucket]) as $listing) {
                foreach ($listing['Contents'] ?? [] as $object) {
                    $sdk->deleteObject(['Bucket' => $bucket, 'Key' => $object['Key']]);
                }
            }
        }
    }

    foreach ($tempFiles as $path) {
        @unlink($path);
    }

    WP_Session_Tokens::get_instance($admin->ID)->destroy($sessionToken);
}

if ($failures > 0) {
    WP_CLI::error("{$failures} check(s) failed.");
}

WP_CLI::success('All admin entry-point checks passed.');
