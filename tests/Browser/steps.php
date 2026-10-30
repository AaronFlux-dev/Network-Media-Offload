<?php

/**
 * Server-side steps for browser-test.js, one per WP-CLI call: the test
 * snapshot and cleanup, and the things a browser can't do itself (delete
 * from the bucket out of band, play a staging push or a staging copy).
 * Only ever run against empty throwaway buckets.
 *
 *   wp eval-file tests/Browser/steps.php step=<name> source=<bucket> backup=<bucket>
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Storage\SpacesEndpoint;

if (! defined('WP_CLI') || ! WP_CLI) {
    exit;
}

$o = [];
foreach ($args as $a) { [$k, $v] = array_pad(explode('=', $a, 2), 2, ''); $o[$k] = $v; }
$stateFile = __DIR__ . '/state.json';
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];
$save = static function () use (&$state, $stateFile) { file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT)); };
global $wpdb;
$real = (new NetworkSettingsRepository())->get();
$sdk = new S3Client(['version' => 'latest', 'region' => $real->region, 'endpoint' => SpacesEndpoint::forRegion($real->region),
    'credentials' => ['key' => $real->accessKey, 'secret' => $real->secretKey]]);
$source = $o['source'] ?? '';
$backup = $o['backup'] ?? '';
if ($source === '' || $backup === '') { WP_CLI::error('source= and backup= are required'); }
$etag = static function (string $bucket, string $key) use ($sdk): ?string {
    try { return trim((string) $sdk->headObject(['Bucket' => $bucket, 'Key' => $key])['ETag'], '"'); } catch (\Aws\Exception\AwsException) { return null; }
};
$files = static function (int $attachmentId) use ($wpdb): array {
    return $wpdb->get_results($wpdb->prepare('SELECT f.* FROM ' . Tables::objectFiles() . ' f JOIN ' . Tables::objects()
        . " o ON o.id = f.media_object_id AND o.current_revision = f.revision WHERE o.blog_id = 1 AND o.attachment_id = %d AND f.status IN ('verified', 'missing')", $attachmentId), ARRAY_A);
};
$out = [];

switch ($o['step'] ?? '') {
    case 'prepare':
        foreach ([$source, $backup] as $b) {
            if (($sdk->listObjectsV2(['Bucket' => $b, 'MaxKeys' => 1])['KeyCount'] ?? 0) > 0) { WP_CLI::error("$b not empty"); }
        }
        delete_transient('network_media_offload_preview_1'); // "Push existing media" count, cached 5 minutes
        $admin = get_user_by('login', get_super_admins()[0]);
        $exp = time() + 2 * HOUR_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($admin->ID)->create($exp);
        $state = [
            'settings' => $wpdb->get_row('SELECT * FROM ' . Tables::networkSettings() . ' LIMIT 1', ARRAY_A),
            'bucketState' => $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A),
            'history' => get_site_option('network_media_offload_backup_history_reset_at', null),
            'maxPost' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}"),
            'runIds' => $wpdb->get_col('SELECT id FROM ' . Tables::backupRuns()),
            'adminId' => $admin->ID, 'token' => $token,
            'cookies' => [
                ['name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie($admin->ID, $exp, 'auth', $token)],
                ['name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie($admin->ID, $exp, 'logged_in', $token)],
            ],
            'source' => $source, 'backup' => $backup,
        ];
        $save();
        $out = ['ok' => true];
        break;

    case 'delete-live': // A bulk delete in the DigitalOcean dashboard.
        $id = (int) $o['attachment'];
        foreach ($files($id) as $f) { $sdk->deleteObject(['Bucket' => $source, 'Key' => $f['object_key']]); }
        $out = ['deleted' => count($files($id))];
        break;

    case 'intrude': // A different file put at the original's key.
        $f = $files((int) $o['attachment'])[0];
        $sdk->putObject(['Bucket' => $source, 'Key' => $f['object_key'], 'Body' => 'not the original']);
        $out = ['key' => $f['object_key']];
        break;

    case 'status':
        $id = (int) $o['attachment'];
        $fs = $files($id);
        $matching = 0;
        foreach ($fs as $f) { $matching += $etag($source, $f['object_key']) === $f['etag'] ? 1 : 0; }
        $out = [
            'status' => $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . Tables::objects() . ' WHERE blog_id = 1 AND attachment_id = %d', $id)),
            'files' => count($fs), 'matching' => $matching,
            'firstEtag' => $fs ? $etag($source, $fs[0]['object_key']) : null,
            'mirrored' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::objectFiles() . ' f JOIN ' . Tables::objects() . ' o ON o.id = f.media_object_id WHERE o.blog_id = 1 AND o.attachment_id = %d AND f.backed_up_at IS NOT NULL', $id)),
        ];
        break;

    case 'unclaim':
        (new NetworkSettingsRepository())->saveOwnerFingerprint('');
        if (($o['markers'] ?? '') === 'delete') { // A network that never claimed: no markers anywhere.
            foreach ([$source, $backup] as $b) { $sdk->deleteObject(['Bucket' => $b, 'Key' => \NetworkMediaOffload\Storage\OwnerMarker::KEY]); }
        }
        $out = ['ok' => true];
        break;

    case 'snapshot-state': // The database a staging site was cloned from.
        $state['stagingRows'] = $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A);
        $save();
        $out = ['rows' => count($state['stagingRows'])];
        break;

    case 'raise': // Live writes to the bucket after the clone, in its own request.
        $path = wp_tempnam('raise');
        file_put_contents($path, 'raise ' . uniqid());
        \NetworkMediaOffload\Storage\SpacesClient::forBucket($real, $source)->put('nmo-browser/raise-' . uniqid() . '.txt', $path, 'text/plain');
        @unlink($path);
        $out = ['ok' => true];
        break;

    case 'restore-state': // The staging database pushed onto live.
        $wpdb->query('DELETE FROM ' . Tables::bucketState());
        foreach ($state['stagingRows'] as $row) { $wpdb->insert(Tables::bucketState(), $row); }
        $out = ['ok' => true];
        break;

    case 'act-as': // Another install (a staging copy) for the HTTP requests.
        $mu = WPMU_PLUGIN_DIR . '/nmo-browser-act-as.php';
        if (($o['install'] ?? '') === '') {
            @unlink($mu);
        } else {
            wp_mkdir_p(WPMU_PLUGIN_DIR);
            file_put_contents($mu, "<?php\nadd_filter('network_media_offload_install_fingerprint', static fn () => " . var_export($o['install'], true) . ");\n");
        }
        $out = ['ok' => true];
        break;

    case 'owner':
        \NetworkMediaOffload\Services\BucketOwnership::reset();
        $ownership = \NetworkMediaOffload\Services\BucketOwnership::instance();
        $out = ['install' => $ownership->installState(), 'source' => $ownership->state($source), 'behindSince' => (new \NetworkMediaOffload\Persistence\BucketStateRepository())->get($source)->behindSince];
        break;

    case 'cleanup':
        @unlink(WPMU_PLUGIN_DIR . '/nmo-browser-act-as.php');
        $wpdb->query('DELETE FROM ' . Tables::bucketState());
        foreach ($state['bucketState'] as $row) { $wpdb->insert(Tables::bucketState(), $row); }
        $s = $state['settings'];
        $sid = (int) $s['id']; unset($s['id']);
        $wpdb->update(Tables::networkSettings(), $s, ['id' => $sid]);
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'attachment'", $state['maxPost'])));
        foreach ($ids as $id) { wp_delete_attachment($id, true); }
        if ($ids) {
            $in = implode(',', $ids);
            $objectIds = $wpdb->get_col('SELECT id FROM ' . Tables::objects() . " WHERE blog_id = 1 AND attachment_id IN ($in)");
            if ($objectIds) {
                $oin = implode(',', array_map('intval', $objectIds));
                $wpdb->query('DELETE FROM ' . Tables::jobs() . " WHERE media_object_id IN ($oin)");
                $wpdb->query('DELETE FROM ' . Tables::objectFiles() . " WHERE media_object_id IN ($oin)");
                $wpdb->query('DELETE FROM ' . Tables::objects() . " WHERE id IN ($oin)");
            }
        }
        foreach ($wpdb->get_col('SELECT id FROM ' . Tables::backupRuns()) as $runId) {
            if (! in_array($runId, $state['runIds'], true)) {
                delete_site_transient('network_media_offload_backup_cursor_' . $runId);
                $wpdb->delete(Tables::backupRuns(), ['id' => (int) $runId]);
            }
        }
        delete_site_transient('network_media_offload_backup_restore');
        delete_site_transient('network_media_offload_network_audit');
        $state['history'] === null ? delete_site_option('network_media_offload_backup_history_reset_at') : update_site_option('network_media_offload_backup_history_reset_at', $state['history']);
        foreach ([$source, $backup] as $b) {
            foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $b]) as $page) {
                foreach ($page['Contents'] ?? [] as $obj) { $sdk->deleteObject(['Bucket' => $b, 'Key' => $obj['Key']]); }
            }
        }
        WP_Session_Tokens::get_instance($state['adminId'])->destroy($state['token']);
        @unlink($stateFile);
        $out = ['attachmentsRemoved' => count($ids)];
        break;

    default:
        WP_CLI::error('Unknown step');
}

echo 'JSON:' . json_encode($out) . "\n";
