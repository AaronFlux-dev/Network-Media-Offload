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
    /**
     * Attachment metadata is editable by anything that can write post
     * meta, and these paths decide which local files are removed and
     * where pulled files are written. A path that could leave the
     * uploads folder (a `..` segment, an absolute path, a drive letter,
     * a null byte) is never used. See plan/07-OPEN-QUESTIONS.md #56
     * (L5/L6).
     */
    public static function isSafe(string $relativePath): bool
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', $relativePath);

        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized)) {
            return false;
        }

        return ! in_array('..', explode('/', $normalized), true);
    }

    public static function original(int $attachmentId): ?string
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (is_array($metadata) && isset($metadata['file']) && is_string($metadata['file'])) {
            return self::isSafe($metadata['file']) ? $metadata['file'] : null;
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
        $path = $dir . $metadata['sizes'][$size]['file'];

        return self::isSafe($path) ? $path : null;
    }

    /**
     * @param int|string|array<int, int> $size
     * @param array<string, mixed> $metadata
     * @return array{relativeLocalPath: string, width: int, height: int}|null
     */
    public static function forRequestedSize(int $attachmentId, int|string|array $size, array $metadata): ?array
    {
        if (! is_string($size) && ! is_array($size)) {
            return null;
        }

        $intermediate = image_get_intermediate_size($attachmentId, $size);

        if (! is_array($intermediate) || ! isset($intermediate['file'])) {
            return null;
        }

        $relativePath = self::fromIntermediate($intermediate, $metadata);

        if ($relativePath === null) {
            return null;
        }

        return [
            'relativeLocalPath' => $relativePath,
            'width' => (int) ($intermediate['width'] ?? 0),
            'height' => (int) ($intermediate['height'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $intermediate
     * @param array<string, mixed> $metadata
     */
    private static function fromIntermediate(array $intermediate, array $metadata): ?string
    {
        if (isset($intermediate['path']) && is_string($intermediate['path']) && $intermediate['path'] !== '') {
            return str_replace('\\', '/', $intermediate['path']);
        }

        if (! isset($intermediate['file']) || ! is_string($intermediate['file']) || $intermediate['file'] === '') {
            return null;
        }

        if (! isset($metadata['file']) || ! is_string($metadata['file']) || $metadata['file'] === '') {
            return $intermediate['file'];
        }

        $dir = dirname($metadata['file']);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);

        return $dir . $intermediate['file'];
    }
}
