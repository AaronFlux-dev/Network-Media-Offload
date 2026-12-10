<?php

/**
 * scripts/stop-using-buckets.php end to end (plan/07-OPEN-QUESTIONS.md
 * #63): a dry run changes nothing; `execute` turns offloading off, pulls
 * the media back, verifies it and rewrites bucket URLs saved in content
 * (plain and JSON-escaped) to local ones, leaving this plugin's tables
 * alone.
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/stop-using-buckets.php source=<bucket>
 *
 * `source` must be the bucket site 1 pushes to, empty, with backup off, on
 * an install where site 1 has no other offloaded media. Site 1's settings
 * are put back and everything created is removed afterwards.
 */

use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\LocalCopyRemover;
use NetworkMediaOffload\Services\PushAttachmentService;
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

global $wpdb;
$sourceBucket = $options['source'] ?? '';
$blogId = 1;
$settings = (new NetworkSettingsRepository())->get();
$siteRepo = new SiteSettingsRepository();
$siteBefore = $siteRepo->get($blogId);
$objects = new MediaObjectRepository();

if ($sourceBucket === '' || $settings->bucketNameForSite($siteBefore) !== $sourceBucket || $settings->hasBackup()) {
    WP_CLI::error("Pass source=<the bucket site {$blogId} pushes to>, with backup off.");
}
if (BucketOwnership::instance()->installState() !== BucketOwnership::OWNER) {
    WP_CLI::error('This site has not claimed its buckets.');
}
if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::objects() . " WHERE blog_id = %d AND status = 'offloaded'", $blogId)) > 0) {
    WP_CLI::error("Site {$blogId} already has offloaded media; this test would pull and rewrite it.");
}

$sdk = new S3Client(['version' => 'latest', 'region' => $settings->region, 'endpoint' => SpacesEndpoint::forRegion($settings->region),
    'credentials' => ['key' => $settings->accessKey, 'secret' => $settings->secretKey]]);
if (($sdk->listObjectsV2(['Bucket' => $sourceBucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) > 0) {
    WP_CLI::error("Bucket \"{$sourceBucket}\" is not empty.");
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};
$script = WP_PLUGIN_DIR . '/network-media-offload/scripts/stop-using-buckets.php';
// In this process: launching a new one fails on Windows when PHP's path has
// a space, which says nothing about the script.
$run = static function (bool $execute) use ($script): object {
    return WP_CLI::runcommand("eval-file '{$script}'" . ($execute ? ' execute' : ''), ['return' => 'all', 'exit_error' => false, 'launch' => false]);
};

$bucketStateSnapshot = $wpdb->get_results('SELECT * FROM ' . Tables::bucketState(), ARRAY_A);
$attachmentId = 0;
$postId = 0;
$createdFiles = [];

switch_to_blog($blogId);
try {
    $uploads = wp_upload_dir();
    $name = 'nmo-stop-' . strtolower(wp_generate_password(6, false));
    $path = $uploads['path'] . "/{$name}.png";
    $image = imagecreatetruecolor(640, 480);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 60));
    imagepng($image, $path);
    $createdFiles[] = $path;
    $attachmentId = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit'], $path);
    wp_update_attachment_metadata($attachmentId, wp_generate_attachment_metadata($attachmentId, $path));
    foreach (wp_get_attachment_metadata($attachmentId)['sizes'] ?? [] as $size) {
        $createdFiles[] = $uploads['path'] . '/' . $size['file'];
    }
    $object = $objects->findByAttachment($blogId, $attachmentId);
    $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::jobs() . " WHERE media_object_id = %d AND status = 'pending'", $object->id));
    $check((new PushAttachmentService())->push($blogId, $attachmentId)->success, 'pushed');
    (new LocalCopyRemover())->remove($blogId, $attachmentId);
    $check(! file_exists($path), 'local copy removed');

    $rel = _wp_relative_upload_path($path);
    $bucketUrl = "https://{$sourceBucket}.{$settings->region}.digitaloceanspaces.com/uploads/{$rel}";
    $localUrl = trailingslashit($uploads['baseurl']) . $rel;
    $postId = wp_insert_post(['post_title' => $name, 'post_status' => 'draft', 'post_content' => "<img src=\"{$bucketUrl}\">"]);
    update_post_meta($postId, '_nmo_test_elementor', wp_slash(wp_json_encode(['url' => $bucketUrl])));
    $keyBefore = $wpdb->get_var($wpdb->prepare('SELECT object_key FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d AND relative_local_path = %s', $object->id, $rel));

    WP_CLI::log('1. Dry run changes nothing');
    $dry = $run(false);
    $check($dry->return_code === 0 && str_contains($dry->stdout, 'Dry run only'), 'dry run finished');
    if ($dry->return_code !== 0 || ! str_contains($dry->stdout, 'Dry run only')) {
        WP_CLI::log('   return ' . $dry->return_code . "\n   stdout: " . substr($dry->stdout, 0, 1500) . "\n   stderr: " . substr($dry->stderr, 0, 800));
    }
    $check(str_contains($dry->stdout, '1 attachment(s) would be pulled'), 'it would pull the attachment');
    $check((bool) preg_match('#/uploads/ -> \S+: [1-9]\d* to replace#', $dry->stdout), 'it would replace the stored bucket URL');
    $s = $siteRepo->get($blogId);
    $check($s->enabled === $siteBefore->enabled && $s->retentionPolicy === $siteBefore->retentionPolicy && ! file_exists($path) && str_contains(get_post_field('post_content', $postId, 'raw'), $bucketUrl), 'settings, files and content unchanged');

    WP_CLI::log('2. Execute');
    $exec = $run(true);
    $check($exec->return_code === 0 && str_contains($exec->stdout, 'Sites now serve their media from this server'), 'execute finished');
    if ($exec->return_code !== 0) {
        WP_CLI::log($exec->stdout . $exec->stderr);
    }
    $s = $siteRepo->get($blogId);
    $check($s->enabled === false && $s->retentionPolicy === 'keep_permanently', 'automatic offloading off, keep local files');
    $row = $wpdb->get_row($wpdb->prepare('SELECT checksum, object_key FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d AND relative_local_path = %s', $object->id, $rel), ARRAY_A);
    $check(file_exists($path) && md5_file($path) === $row['checksum'], 'the file is back on disk with the verified bytes');
    clean_post_cache($postId);
    $content = get_post_field('post_content', $postId, 'raw');
    $check(str_contains($content, $localUrl) && ! str_contains($content, $sourceBucket), "post content now points at {$localUrl}");
    $meta = (string) get_post_meta($postId, '_nmo_test_elementor', true);
    $check(str_contains($meta, str_replace('/', '\/', $localUrl)) && ! str_contains($meta, $sourceBucket), 'the JSON-escaped URL was rewritten too');
    $check($row['object_key'] === $keyBefore, "the plugin's own records were not rewritten");
} catch (\Throwable $exception) {
    $failures++;
    WP_CLI::warning('Stopped early: ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
} finally {
    WP_CLI::log('Cleaning up…');
    $siteRepo->saveSiteAdminSettings($blogId, $siteBefore->retentionPolicy, $siteBefore->enabled, $siteBefore->rewriteEmbeddedUploadUrls);
    if ($postId) {
        wp_delete_post($postId, true);
    }
    if ($attachmentId) {
        $object = $objects->findByAttachment($blogId, $attachmentId);
        wp_delete_attachment($attachmentId, true);
        if ($object) {
            $wpdb->delete(Tables::jobs(), ['media_object_id' => $object->id]);
            $wpdb->delete(Tables::objectFiles(), ['media_object_id' => $object->id]);
            $wpdb->delete(Tables::objects(), ['id' => $object->id]);
        }
    }
    foreach ($createdFiles as $file) {
        @unlink($file);
    }
    restore_current_blog();
    $wpdb->query('DELETE FROM ' . Tables::bucketState());
    foreach ($bucketStateSnapshot as $stateRow) {
        $wpdb->insert(Tables::bucketState(), $stateRow);
    }
    foreach ($sdk->getPaginator('ListObjectsV2', ['Bucket' => $sourceBucket]) as $listing) {
        foreach ($listing['Contents'] ?? [] as $o) {
            $sdk->deleteObject(['Bucket' => $sourceBucket, 'Key' => $o['Key']]);
        }
    }
    $s = $siteRepo->get($blogId);
    $check($s->enabled === $siteBefore->enabled && $s->retentionPolicy === $siteBefore->retentionPolicy, 'site 1 settings restored');
    $check((int) ($sdk->listObjectsV2(['Bucket' => $sourceBucket, 'MaxKeys' => 1])['KeyCount'] ?? 0) === 0, 'bucket emptied');
}

$failures === 0 ? WP_CLI::success('All stop-using-buckets checks passed.') : WP_CLI::error("{$failures} check(s) failed.");
