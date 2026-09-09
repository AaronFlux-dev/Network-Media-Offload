<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Relative-to-uploads-basedir paths computed from WordPress's own
 * stored attachment metadata, deliberately NOT gated on the physical
 * file still existing — this is what URL resolution needs to call
 * after retention has already removed the local copy. Contrast with
 * AttachmentFiles, which only lists files that actually exist on disk
 * (what pushing needs).
 */
final class AttachmentRelativePath
{
    public static function original(int $attachmentId): ?string
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (is_array($metadata) && isset($metadata['file']) && is_string($metadata['file'])) {
            return $metadata['file'];
        }

        $absolute = get_attached_file($attachmentId);

        if (! $absolute) {
            return null;
        }

        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);

        return str_starts_with($absolute, $basedir) ? substr($absolute, strlen($basedir)) : null;
    }

    public static function forSize(int $attachmentId, string $size): ?string
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata) || ! isset($metadata['sizes'][$size]['file'])) {
            return null;
        }

        $original = self::original($attachmentId);

        if ($original === null) {
            return null;
        }

        $dir = dirname($original);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);

        return $dir . $metadata['sizes'][$size]['file'];
    }
}
