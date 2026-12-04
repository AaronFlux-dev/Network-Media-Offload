<?php

/**
 * Repairs an attachment that WordPress saved under the same file names
 * as an older, offloaded attachment whose local copy had been removed
 * (plan/07-OPEN-QUESTIONS.md #57). The newer attachment's push failed as
 * `collision`, and its files on disk are its only copy, at paths the
 * older attachment's rows also claim.
 *
 *   wp eval-file scripts/repair-reused-filename.php blog-id=<id> attachment-id=<newer> held-by=<older> [execute]
 *
 * Dry run by default: it checks everything and prints the plan. With
 * `execute` it:
 *   1. renames the newer attachment's files to the next free name, as
 *      chosen by WordPress with the plugin's held-name guard (`-1`),
 *   2. updates its attached file and metadata (the plugin treats this
 *      as an edit and queues a push of the new revision; if it can't
 *      queue one, the script pushes now),
 *   3. removes its old file rows, which were never in a bucket,
 *   4. records that the older attachment has no local copy.
 * The older attachment and its bucket files are not touched.
 *
 * Every check runs again on the execute run, right before any change.
 */

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Services\PushAttachmentService;
use NetworkMediaOffload\Services\UploadFilenameGuard;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\AttachmentRelativePath;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-reused-filename.php\n");
    exit(1);
}

if (! defined('WP_CLI') || ! WP_CLI) {
    wp_die('Run this script through WP-CLI.');
}

if (! class_exists(UploadFilenameGuard::class)) {
    WP_CLI::error('Network Media Offload 0.2.3 or later must be active: this repair relies on its held-name guard.');
}

$options = ['execute' => false, 'blog-id' => null, 'attachment-id' => null, 'held-by' => null];

foreach ((isset($args) && is_array($args)) ? $args : [] as $arg) {
    $arg = ltrim((string) $arg, '-');

    if ($arg === 'execute') {
        $options['execute'] = true;
        continue;
    }

    [$key, $value] = array_pad(explode('=', $arg, 2), 2, null);

    if (! array_key_exists($key, $options) || $key === 'execute' || $value === null) {
        WP_CLI::error("Unknown argument: {$arg}");
    }

    $options[$key] = (int) $value;
}

if (! $options['blog-id'] || ! $options['attachment-id'] || ! $options['held-by']) {
    WP_CLI::error('Pass blog-id=<id> attachment-id=<the newer attachment> held-by=<the older, offloaded one>.');
}

$blogId = $options['blog-id'];
$attachmentId = $options['attachment-id'];
$heldById = $options['held-by'];

$stop = static function (string $reason): void {
    WP_CLI::error("Stopped, nothing changed: {$reason}");
};

if (is_multisite()) {
    if (! get_site($blogId)) {
        $stop("site {$blogId} does not exist.");
    }

    switch_to_blog($blogId);
}

global $wpdb;

$objects = new MediaObjectRepository();
$objectFiles = new MediaObjectFileRepository();

try {
    WP_CLI::log(($options['execute'] ? 'EXECUTE' : 'DRY RUN') . ": site {$blogId}, attachment {$attachmentId}, held by {$heldById}");

    foreach ([$attachmentId, $heldById] as $id) {
        if (get_post_type($id) !== 'attachment') {
            $stop("{$id} is not an attachment on this site.");
        }
    }

    $target = $objects->findByAttachment($blogId, $attachmentId);
    $holder = $objects->findByAttachment($blogId, $heldById);

    if ($target === null || $target->isOffloaded()) {
        $stop("attachment {$attachmentId} has no record or is already offloaded.");
    }

    if ($holder === null || ! $holder->isOffloaded()) {
        $stop("attachment {$heldById} has no record or is not offloaded.");
    }

    // The newer attachment's files, from its own metadata.
    $relativeOriginal = (string) get_post_meta($attachmentId, '_wp_attached_file', true);
    $metadata = wp_get_attachment_metadata($attachmentId);

    if (! AttachmentRelativePath::isSafe($relativeOriginal) || ! is_array($metadata)) {
        $stop("attachment {$attachmentId} has no usable attached file or metadata.");
    }

    $relativeDir = dirname($relativeOriginal);
    $relativeDir = ($relativeDir === '.') ? '' : $relativeDir;
    $folder = trailingslashit(wp_get_upload_dir()['basedir']) . ($relativeDir === '' ? '' : trailingslashit($relativeDir));
    $prefix = $relativeDir === '' ? '' : trailingslashit($relativeDir);

    $names = [wp_basename($relativeOriginal)];

    foreach ((array) ($metadata['sizes'] ?? []) as $size) {
        if (is_array($size) && isset($size['file']) && is_string($size['file'])) {
            $names[] = $size['file'];
        }
    }

    if (isset($metadata['original_image']) && is_string($metadata['original_image'])) {
        $names[] = $metadata['original_image'];
    }

    $names = array_values(array_unique($names));

    foreach ($names as $name) {
        if (str_contains($name, '/') || ! AttachmentRelativePath::isSafe($prefix . $name)) {
            $stop("unexpected file name in the metadata: {$name}");
        }
    }

    // The older attachment's verified files at the same paths.
    $held = [];

    foreach ($objectFiles->getVerifiedForRevision($holder->id, $holder->currentRevision) as $row) {
        $held[$row->relativeLocalPath] = $row;
    }

    $originalHeld = $held[$relativeOriginal] ?? null;

    if ($originalHeld === null) {
        $stop("attachment {$heldById} does not hold {$relativeOriginal}, so this is not a reused name.");
    }

    // Every file is on disk, and the original is not the older one's bytes.
    WP_CLI::log('Files on disk:');

    foreach ($names as $name) {
        $path = $folder . $name;

        if (! is_file($path)) {
            $stop("{$prefix}{$name} is not on disk.");
        }

        $heldRow = $held[$prefix . $name] ?? null;
        WP_CLI::log(sprintf(
            '  %s  %d bytes  md5 %s%s',
            $name,
            filesize($path),
            md5_file($path),
            $heldRow ? "  (bucket copy of {$heldById}: {$heldRow->expectedSize} bytes, md5 {$heldRow->checksum})" : ''
        ));
    }

    if (md5_file($folder . wp_basename($relativeOriginal)) === $originalHeld->checksum) {
        $stop("the local original is the same file as attachment {$heldById}'s bucket copy. Retry the push instead: it adopts a matching copy.");
    }

    if (isset($metadata['filesize']) && (int) $metadata['filesize'] !== filesize($folder . wp_basename($relativeOriginal))) {
        $stop("the local original's size does not match attachment {$attachmentId}'s metadata, so it may not be that attachment's file.");
    }

    // The newer attachment's rows were never in a bucket.
    $staleRows = $wpdb->get_results($wpdb->prepare(
        'SELECT id, revision, relative_local_path, status, verified_at, backed_up_at, archived_at FROM ' . Tables::objectFiles() . ' WHERE media_object_id = %d',
        $target->id
    ), ARRAY_A);

    foreach ($staleRows as $row) {
        if (! in_array($row['status'], ['pending', 'failed'], true) || $row['verified_at'] !== null || $row['backed_up_at'] !== null || $row['archived_at'] !== null) {
            $stop("file row {$row['id']} of attachment {$attachmentId} is {$row['status']} or was once verified or backed up; it needs a manual look.");
        }
    }

    $openJobs = (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . Tables::jobs() . " WHERE media_object_id IN (%d, %d) AND status IN ('pending', 'processing')",
        $target->id,
        $holder->id
    ));

    if ($openJobs > 0) {
        $stop("{$openJobs} job(s) are waiting or running for these attachments. Try again once the queue has moved on.");
    }

    // The new name: what WordPress now picks for this name, with held
    // names counted as taken.
    $oldStem = pathinfo(wp_basename($relativeOriginal), PATHINFO_FILENAME);
    $newStem = pathinfo(wp_unique_filename($folder, wp_basename($relativeOriginal)), PATHINFO_FILENAME);

    if ($newStem === $oldStem) {
        $stop('WordPress offered the same name again. Is the held-name guard active?');
    }

    $renames = [];

    foreach ($names as $name) {
        if (! str_starts_with($name, $oldStem)) {
            $stop("{$name} does not start with {$oldStem}, so its new name can't be derived.");
        }

        $renames[$name] = $newStem . substr($name, strlen($oldStem));
    }

    $heldNew = $objectFiles->heldFilenamesInFolder($blogId, $relativeDir, $newStem);

    foreach ($renames as $new) {
        if (file_exists($folder . $new) || in_array(strtolower($new), $heldNew, true)) {
            $stop("{$prefix}{$new} is already taken.");
        }
    }

    WP_CLI::log('Renames:');

    foreach ($renames as $old => $new) {
        WP_CLI::log("  {$old}  ->  {$new}");
    }

    WP_CLI::log(sprintf('Old file rows of %d to remove (never in a bucket): %s', $attachmentId, implode(', ', array_column($staleRows, 'id')) ?: 'none'));
    WP_CLI::log("Attachment {$heldById}: has_local_copy " . var_export($holder->hasLocalCopy, true) . ' -> false once the files are renamed');

    if (! $options['execute']) {
        WP_CLI::success('Dry run only. Add execute to apply.');

        return;
    }

    // 1. Rename, undoing on the first failure.
    $done = [];

    foreach ($renames as $old => $new) {
        if (! @rename($folder . $old, $folder . $new)) {
            foreach (array_reverse($done, true) as $doneOld => $doneNew) {
                @rename($folder . $doneNew, $folder . $doneOld);
            }

            $stop("could not rename {$old}; the renames already made were undone.");
        }

        $done[$old] = $new;
    }

    WP_CLI::log('Renamed ' . count($done) . ' file(s).');

    // 2. Attached file and metadata. The metadata write goes through
    // WordPress, so the plugin sees an edit and queues a push.
    update_attached_file($attachmentId, $folder . $renames[wp_basename($relativeOriginal)]);

    foreach ((array) ($metadata['sizes'] ?? []) as $sizeName => $size) {
        if (is_array($size) && isset($size['file'], $renames[$size['file']])) {
            $metadata['sizes'][$sizeName]['file'] = $renames[$size['file']];
        }
    }

    if (isset($metadata['file']) && is_string($metadata['file'])) {
        $metadata['file'] = $prefix . $renames[wp_basename($relativeOriginal)];
    }

    if (isset($metadata['original_image'], $renames[$metadata['original_image']])) {
        $metadata['original_image'] = $renames[$metadata['original_image']];
    }

    wp_update_attachment_metadata($attachmentId, $metadata);
    WP_CLI::log('Attached file: ' . get_post_meta($attachmentId, '_wp_attached_file', true));

    // 3. The old rows. Only ones still never verified or backed up.
    if ($staleRows !== []) {
        $ids = array_map('intval', array_column($staleRows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $removed = $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Tables::objectFiles() . " WHERE id IN ({$placeholders}) AND status IN ('pending', 'failed')
             AND verified_at IS NULL AND backed_up_at IS NULL AND archived_at IS NULL",
            ...$ids
        ));
        WP_CLI::log("Removed {$removed} old file row(s).");
    }

    // 4. Push: queued by the edit above, or now if it couldn't be.
    $after = $objects->findById($target->id);

    if ($after !== null && $after->status === 'queued') {
        WP_CLI::log("Push queued for revision {$after->currentRevision}; the next queue run pushes it.");
    } else {
        $result = (new PushAttachmentService())->push($blogId, $attachmentId);
        $result->success
            ? WP_CLI::log('Pushed now: ' . $result->message)
            : WP_CLI::warning('Push failed: ' . $result->message . ' (' . (string) $result->errorCode . ')');
    }

    // 5. The older attachment's files are no longer on disk.
    if (AttachmentFiles::forAttachment($heldById) === []) {
        $objects->updateHasLocalCopy($holder->id, false);
        WP_CLI::log("Attachment {$heldById}: has_local_copy set to false.");
    } else {
        WP_CLI::warning("Attachment {$heldById} still has local files; has_local_copy left as it is.");
    }

    WP_CLI::success('Repaired.');
} finally {
    if (is_multisite()) {
        restore_current_blog();
    }
}
