<?php

/**
 * A new upload must not take the name of a file this plugin still holds
 * (plan/07-OPEN-QUESTIONS.md #57), checked through WordPress's real
 * `wp_upload_bits()` and `wp_unique_filename()` against the real tables.
 *
 *   wp eval-file wp-content/plugins/network-media-offload/tests/Integration/upload-filename-guard.php
 *
 * Needs no bucket. It writes into a `1999/01` uploads folder on site 1
 * and adds file rows for a made-up attachment ID, with statuses nothing
 * in the background acts on without a job (`failed`, `missing`). The
 * rows, files and any folder it created are removed, pass or fail.
 */

use NetworkMediaOffload\Persistence\Tables;

if (! defined('WP_CLI') || ! WP_CLI) {
    fwrite(STDERR, "Run this through WP-CLI.\n");
    exit(1);
}

global $wpdb;

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    WP_CLI::log(($condition ? '  PASS  ' : '  FAIL  ') . $label);
    $failures += $condition ? 0 : 1;
};

switch_to_blog(1);

$token = 'nmo-guard-' . strtolower(wp_generate_password(8, false));
$month = '1999/01';
// Not created yet, so the folders this run makes can be removed after.
$dir = wp_upload_dir($month, false)['path'];
$createdDirs = [];

foreach ([dirname($dir), $dir] as $folder) {
    if (! is_dir($folder)) {
        $createdDirs[] = $folder;
    }
}

$writtenFiles = [];
$objectIds = [];
$now = current_time('mysql');

$hold = static function (array $files) use ($wpdb, $now, &$objectIds): int {
    $wpdb->insert(Tables::objects(), [
        'blog_id' => 1,
        'attachment_id' => 2000000000 + random_int(1, 99999999),
        'status' => 'failed',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $objectId = (int) $wpdb->insert_id;
    $objectIds[] = $objectId;

    foreach ($files as $path => $status) {
        $wpdb->insert(Tables::objectFiles(), [
            'media_object_id' => $objectId,
            'relative_local_path' => $path,
            'object_key' => 'uploads/' . $path,
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    return $objectId;
};

$upload = static function (string $name) use ($month, &$writtenFiles): string {
    $result = wp_upload_bits($name, null, '%PDF-1.4 guard test', $month);

    if (! empty($result['error'])) {
        WP_CLI::warning('wp_upload_bits: ' . $result['error']);

        return '';
    }

    $writtenFiles[] = $result['file'];

    return basename($result['file']);
};

try {
    WP_CLI::log("Folder: {$dir}, names start with {$token}");

    $first = $upload("{$token}.pdf");
    $check($first === "{$token}.pdf", 'a name nothing holds is kept');

    // Retention removed the local copy; the rows still hold the names.
    @unlink($dir . '/' . $first);
    $hold([
        "{$month}/{$token}.pdf" => 'failed',
        "{$month}/{$token}-pdf.jpg" => 'missing',
    ]);

    $second = $upload("{$token}.pdf");
    $check($second === "{$token}-1.pdf", "a re-upload of a held name gets -1 (got {$second})");

    $preview = wp_unique_filename($dir, "{$token}-pdf.jpg");
    $check($preview === "{$token}-pdf-1.jpg", "a held PDF preview name gets -1 (got {$preview})");

    $hold(["{$month}/{$token}-img-300x200.jpg" => 'failed']);
    $image = wp_unique_filename($dir, "{$token}-img.jpg");
    $check($image === "{$token}-img-1.jpg", "a held sub-size reserves its original's name (got {$image})");

    $upper = wp_unique_filename($dir, strtoupper($token) . '.pdf');
    $check(strtolower($upper) === "{$token}-1.pdf" || strtolower($upper) === "{$token}-2.pdf", "a held name in other letter case counts (got {$upper})");

    $wpdb->query($wpdb->prepare(
        'UPDATE ' . Tables::objectFiles() . " SET status = 'deleted' WHERE relative_local_path = %s",
        "{$month}/{$token}.pdf"
    ));
    $freed = wp_unique_filename($dir, "{$token}.pdf");
    $check($freed === "{$token}.pdf", "a deleted row no longer holds its name (got {$freed})");

    $outside = wp_unique_filename(get_temp_dir(), "{$token}-pdf.jpg");
    $check($outside === "{$token}-pdf.jpg", "a folder outside uploads is left alone (got {$outside})");

    $other = get_sites(['site__not_in' => [1], 'number' => 1, 'fields' => 'ids']);

    if ($other !== []) {
        switch_to_blog((int) $other[0]);
        $otherDir = wp_upload_dir($month, false)['path'];
        $elsewhere = wp_unique_filename($otherDir, "{$token}-pdf.jpg");
        $check($elsewhere === "{$token}-pdf.jpg", "another site's rows don't hold names here (got {$elsewhere})");
        restore_current_blog();
    } else {
        WP_CLI::log('  SKIP  another site: this network has only one');
    }
} finally {
    foreach ($writtenFiles as $file) {
        @unlink($file);
    }

    if ($objectIds !== []) {
        $placeholders = implode(',', array_fill(0, count($objectIds), '%d'));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::objectFiles() . " WHERE media_object_id IN ({$placeholders})", ...$objectIds));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . Tables::objects() . " WHERE id IN ({$placeholders})", ...$objectIds));
    }

    foreach (array_reverse($createdDirs) as $folder) {
        @rmdir($folder);
    }

    restore_current_blog();
}

$leftRows = (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM ' . Tables::objectFiles() . ' WHERE relative_local_path LIKE %s',
    $wpdb->esc_like("{$month}/{$token}") . '%'
));
$check($leftRows === 0, 'cleanup removed every test row');

$failures === 0 ? WP_CLI::success('All checks passed.') : WP_CLI::error("{$failures} check(s) failed.");
