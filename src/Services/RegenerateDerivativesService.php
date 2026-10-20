<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\AttachmentRelativePath;
use NetworkMediaOffload\Support\BucketFileDownloader;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-attachment work behind a `regenerate_derivatives` job.
 * Scoped to attachments this plugin already tracks as offloaded, with
 * a local original to work from — not a general "fix any attachment's
 * missing thumbnails" tool (dedicated plugins already cover that). For
 * each derivative size WordPress's own metadata currently expects but
 * that's missing from disk: restore it from a verified bucket copy
 * first (byte-identical, no processing — same download path
 * `PullAttachmentService` uses); only fall back to WordPress's own
 * `wp_generate_attachment_metadata()` for whatever's still missing
 * after that. See plan/07-OPEN-QUESTIONS.md #48.
 */
final class RegenerateDerivativesService
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    public function regenerate(int $blogId, int $attachmentId): bool
    {
        switch_to_blog($blogId);

        try {
            return $this->doRegenerate($blogId, $attachmentId);
        } finally {
            restore_current_blog();
        }
    }

    private function doRegenerate(int $blogId, int $attachmentId): bool
    {
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            return true;
        }

        if (! AttachmentFiles::originalExists($attachmentId)) {
            // Scoped out on purpose: nothing to regenerate from, and
            // restoring a lone derivative without the original it
            // belongs to isn't this feature's job — "Pull media back to
            // server" already covers restoring the original itself.
            return true;
        }

        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata) || empty($metadata['sizes']) || ! is_array($metadata['sizes'])) {
            return true;
        }

        $relativeOriginal = AttachmentRelativePath::original($attachmentId);

        if ($relativeOriginal === null) {
            return true;
        }

        $dir = dirname($relativeOriginal);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);
        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);

        $verifiedByPath = [];

        foreach ($this->objectFiles->getVerifiedForRevision($mediaObject->id, $mediaObject->currentRevision) as $file) {
            $verifiedByPath[$file->relativeLocalPath] = $file;
        }

        $networkSettings = $this->networkSettings->get();
        $hasCredentials = $networkSettings->hasCredentials();
        $pullFailures = 0;
        $stillMissing = false;

        foreach ($metadata['sizes'] as $sizeInfo) {
            if (! is_array($sizeInfo) || ! isset($sizeInfo['file']) || ! is_string($sizeInfo['file'])) {
                continue;
            }

            $relativePath = $dir . $sizeInfo['file'];

            if (file_exists($basedir . $relativePath)) {
                continue;
            }

            $fileRow = $verifiedByPath[$relativePath] ?? null;

            if ($fileRow === null || ! $hasCredentials) {
                $stillMissing = true;

                continue;
            }

            if ($this->pullOne($fileRow, $networkSettings, $basedir)) {
                continue;
            }

            $pullFailures++;
            $stillMissing = true;
        }

        if ($stillMissing) {
            $this->regenerateViaWordPress($attachmentId);
        }

        return $pullFailures === 0;
    }

    private function pullOne(MediaObjectFile $fileRow, NetworkSettings $networkSettings, string $basedir): bool
    {
        $client = new SpacesClient(
            SpacesEndpoint::forRegion($networkSettings->region),
            $networkSettings->region,
            $networkSettings->accessKey,
            $networkSettings->secretKey,
            $fileRow->bucketName
        );

        return BucketFileDownloader::download($client, $fileRow, $basedir);
    }

    /**
     * Regenerates every currently-registered size from the original,
     * not only the one(s) found missing above. `wp_create_image_subsizes()`
     * always starts from a fresh, empty `sizes` array before generating
     * (confirmed by reading `wp-admin/includes/image.php` directly, not
     * assumed) — `_wp_make_subsizes()`'s own "skip a size that already
     * exists" check never has anything to skip when called this way, so
     * there is no core entry point for "regenerate just this one size"
     * short of reimplementing that function's internals. The resulting
     * `wp_update_attachment_metadata()` write is already hooked by
     * `AttachmentEditedSubscriber`, which bumps the revision and
     * enqueues a fresh `push_attachment` job for the whole attachment
     * automatically — this method pushes nothing itself.
     */
    private function regenerateViaWordPress(int $attachmentId): void
    {
        if (! function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }

        $file = get_attached_file($attachmentId);

        if ($file === false) {
            return;
        }

        $newMetadata = wp_generate_attachment_metadata($attachmentId, $file);

        if (! empty($newMetadata)) {
            wp_update_attachment_metadata($attachmentId, $newMetadata);
        }
    }
}
