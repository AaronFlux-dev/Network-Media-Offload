<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Storage\DeliveryUrl;
use NetworkMediaOffload\Support\AttachmentRelativePath;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Once retention has removed an attachment's local files, WordPress
 * still needs to serve it from somewhere — this resolves the bucket
 * URL for a specific file (the original, or a named size) when that's
 * the case, or returns null to mean "let WordPress do its normal
 * thing" otherwise. Wired into wp_get_attachment_url, image_downsize,
 * and wp_calculate_image_srcset (arbitrary [width, height] size
 * requests still aren't covered — see plan/07-OPEN-QUESTIONS.md #16).
 */
final class AttachmentUrlResolver
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('wp_get_attachment_url', [$this, 'filterAttachmentUrl'], 10, 2);
        add_filter('image_downsize', [$this, 'filterImageDownsize'], 10, 3);
        add_filter('wp_calculate_image_srcset', [$this, 'filterSrcset'], 10, 5);
    }

    public function filterAttachmentUrl(string $url, int $attachmentId): string
    {
        $relativePath = AttachmentRelativePath::original($attachmentId);

        if ($relativePath === null) {
            return $url;
        }

        return $this->resolve($attachmentId, $relativePath) ?? $url;
    }

    /**
     * @param mixed $default
     * @param int|string|array $size
     * @return mixed
     */
    public function filterImageDownsize($default, int $attachmentId, $size)
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata)) {
            return $default;
        }

        if ($size === 'full') {
            // A non-image attachment (a PDF, say) has no full-size
            // "image" of its own beyond the file itself, which
            // wp_get_attachment_url already resolves regardless of
            // mime type — only a real image's full size belongs here.
            if (! wp_attachment_is_image($attachmentId)) {
                return $default;
            }

            $relativePath = AttachmentRelativePath::original($attachmentId);
            $width = (int) ($metadata['width'] ?? 0);
            $height = (int) ($metadata['height'] ?? 0);
            $isIntermediate = false;
        } elseif (is_string($size) && isset($metadata['sizes'][$size])) {
            // Deliberately NOT gated on wp_attachment_is_image() —
            // WordPress generates and stores preview thumbnails for
            // PDFs (and other non-image types) in this exact same
            // metadata['sizes'] structure, and image_downsize() itself
            // doesn't gate on mime type either (core applies this
            // filter unconditionally, before its own is-image check).
            // A real-world usage audit found this gate was silently
            // excluding every non-image attachment's thumbnail from
            // ever being resolved once its local copy was removed.
            $relativePath = AttachmentRelativePath::forSize($attachmentId, $size);
            $width = (int) ($metadata['sizes'][$size]['width'] ?? 0);
            $height = (int) ($metadata['sizes'][$size]['height'] ?? 0);
            $isIntermediate = true;
        } else {
            // Arbitrary [width, height] requests and unregistered size
            // names aren't covered yet — falls through to WordPress's
            // own (unchanged, pre-Phase-2) behavior.
            return $default;
        }

        if ($relativePath === null) {
            return $default;
        }

        $url = $this->resolve($attachmentId, $relativePath);

        return $url === null ? $default : [$url, $width, $height, $isIntermediate];
    }

    /**
     * WordPress's own wp_calculate_image_srcset() rebuilds every size's
     * URL straight from the local uploads path, ignoring whatever
     * wp_get_attachment_url/image_downsize already resolved — it needs
     * its own filter, not a side effect of the other two.
     *
     * @param array<int, array{url: string, descriptor: string, value: int}> $sources
     * @param array{width: int, height: int} $sizeArray
     * @param array<string, mixed> $imageMeta
     * @return array<int, array{url: string, descriptor: string, value: int}>
     */
    public function filterSrcset(array $sources, array $sizeArray, string $imageSrc, array $imageMeta, int $attachmentId): array
    {
        $relativePathsByBasename = $this->relativePathsByBasename($imageMeta);

        if ($relativePathsByBasename === []) {
            return $sources;
        }

        foreach ($sources as $width => $source) {
            $relativePath = $relativePathsByBasename[wp_basename($source['url'])] ?? null;

            if ($relativePath === null) {
                continue;
            }

            $resolvedUrl = $this->resolve($attachmentId, $relativePath);

            if ($resolvedUrl !== null) {
                $sources[$width]['url'] = $resolvedUrl;
            }
        }

        return $sources;
    }

    /**
     * Every relative-to-uploads-basedir path this attachment could
     * have, keyed by filename — built from the exact $imageMeta the
     * srcset filter already received, not a fresh metadata fetch, so
     * it's guaranteed consistent with what WordPress used to build
     * $sources in the first place.
     *
     * @param array<string, mixed> $imageMeta
     * @return array<string, string>
     */
    private function relativePathsByBasename(array $imageMeta): array
    {
        if (! isset($imageMeta['file']) || ! is_string($imageMeta['file'])) {
            return [];
        }

        $original = $imageMeta['file'];
        $map = [wp_basename($original) => $original];

        $dir = dirname($original);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);

        foreach ($imageMeta['sizes'] ?? [] as $size) {
            if (! isset($size['file']) || ! is_string($size['file'])) {
                continue;
            }

            $map[$size['file']] = $dir . $size['file'];
        }

        return $map;
    }

    private function resolve(int $attachmentId, string $relativeLocalPath): ?string
    {
        $blogId = get_current_blog_id();
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null || ! $mediaObject->isOffloaded()) {
            return null;
        }

        $fileRow = $this->objectFiles->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $relativeLocalPath);

        if ($fileRow === null || ! $fileRow->isVerified()) {
            return null;
        }

        // Deliberately not gated on the site's *current* retention
        // policy — found live during Phase 5 hardening: a site that
        // switches from "remove after verified" back to "keep
        // permanently" after files were already removed would
        // otherwise fall straight through to WordPress's own URL
        // logic, pointing at a local file that no longer exists
        // (broken image). Whether the local copy is actually still
        // there is the real question, and checking that directly
        // stays correct no matter how the setting changes later —
        // Safety Rule 10.
        $absoluteLocalPath = trailingslashit(wp_get_upload_dir()['basedir']) . $relativeLocalPath;

        if (file_exists($absoluteLocalPath)) {
            return null;
        }

        // bucket_name/delivery_domain come from the file row itself —
        // pinned to what was actually true when this file was pushed
        // (see PushAttachmentService::doPush()), not recomputed from
        // current network/site settings, which may have changed since.
        // Region is the one exception: it's treated as a stable,
        // network-wide constant that isn't expected to change without
        // a full re-push anyway (nothing in this plan supports moving
        // an account between regions).
        return DeliveryUrl::build(
            $fileRow->bucketName,
            $this->networkSettings->get()->region,
            $fileRow->deliveryDomain,
            $fileRow->objectKey
        );
    }
}
