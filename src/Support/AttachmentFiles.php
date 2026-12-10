<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The real file list for one attachment: the current attachment file,
 * WordPress-retained original image, and every distinct derivative
 * that actually exists on disk. Read entirely from
 * WordPress's own attachment metadata at call time — no manifest
 * table, per plan/01-ARCHITECTURE-AND-DATA.md §4.
 */
final class AttachmentFiles
{
    public static function typeLabel(int $attachmentId): string
    {
        $mimeType = get_post_mime_type($attachmentId);

        if (is_string($mimeType) && $mimeType !== '') {
            return $mimeType;
        }

        $relativePath = AttachmentRelativePath::original($attachmentId);

        if ($relativePath === null) {
            return __('Unknown', 'network-media-offload');
        }

        $fileType = wp_check_filetype(wp_basename($relativePath));

        if (is_array($fileType) && ! empty($fileType['type']) && is_string($fileType['type'])) {
            return $fileType['type'];
        }

        if (is_array($fileType) && ! empty($fileType['ext']) && is_string($fileType['ext'])) {
            return strtoupper($fileType['ext']);
        }

        return __('Unknown', 'network-media-offload');
    }

    /**
     * A cheap existence check for just the original file — used
     * anywhere that only needs to know "is there still a local copy,"
     * not the full derivative listing `forAttachment()` computes (that
     * one also reads attachment metadata and stats every registered
     * size; this one is a single `file_exists()` call).
     */
    public static function originalExists(int $attachmentId): bool
    {
        $relativeOriginal = AttachmentRelativePath::original($attachmentId);

        if ($relativeOriginal === null) {
            return false;
        }

        $absoluteOriginal = trailingslashit(wp_get_upload_dir()['basedir']) . $relativeOriginal;

        return file_exists($absoluteOriginal);
    }

    /**
     * The attachment's files that exist on disk, as its metadata
     * describes them. Pass `$metadata` to ask about metadata WordPress
     * hasn't saved yet: the `wp_update_attachment_metadata` filter runs
     * before the save, so the stored metadata still describes the
     * previous version (plan/07-OPEN-QUESTIONS.md #58).
     *
     * @param array<string, mixed>|null $metadata
     * @return array<int, array{relativeLocalPath: string, absoluteLocalPath: string, fileRole: string, mimeType: string, size: int}>
     */
    public static function forAttachment(int $attachmentId, ?array $metadata = null): array
    {
        $relativeOriginal = ($metadata !== null && isset($metadata['file']) && is_string($metadata['file']) && AttachmentRelativePath::isSafe($metadata['file']))
            ? $metadata['file']
            : AttachmentRelativePath::original($attachmentId);
        $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
        $absoluteOriginal = $relativeOriginal !== null ? $basedir . $relativeOriginal : null;

        if ($relativeOriginal === null || $absoluteOriginal === null || ! file_exists($absoluteOriginal)) {
            return [];
        }

        $files = [
            $relativeOriginal => [
                'relativeLocalPath' => $relativeOriginal,
                'absoluteLocalPath' => $absoluteOriginal,
                'fileRole' => 'original',
                'mimeType' => get_post_mime_type($attachmentId) ?: 'application/octet-stream',
                'size' => filesize($absoluteOriginal),
            ],
        ];

        $relativeDir = dirname($relativeOriginal);
        $relativeDir = ($relativeDir === '.' || $relativeDir === '') ? '' : trailingslashit($relativeDir);

        $metadata ??= wp_get_attachment_metadata($attachmentId);
        $sizes =is_array($metadata) && isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : [];

        if (is_array($metadata) && isset($metadata['original_image']) && is_string($metadata['original_image']) && $metadata['original_image'] !== '') {
            $relativeWordPressOriginal = $relativeDir . wp_basename($metadata['original_image']);

            if (! isset($files[$relativeWordPressOriginal])) {
                $absoluteWordPressOriginal = $basedir . $relativeWordPressOriginal;

                if (file_exists($absoluteWordPressOriginal)) {
                    $files[$relativeWordPressOriginal] = [
                        'relativeLocalPath' => $relativeWordPressOriginal,
                        'absoluteLocalPath' => $absoluteWordPressOriginal,
                        'fileRole' => 'derivative',
                        'mimeType' => (string) (wp_check_filetype($metadata['original_image'])['type'] ?: get_post_mime_type($attachmentId) ?: 'application/octet-stream'),
                        'size' => filesize($absoluteWordPressOriginal),
                    ];
                }
            }
        }

        foreach ($sizes as $size) {
            if (! isset($size['file'])) {
                continue;
            }

            $relativeDerivative = $relativeDir . $size['file'];

            if (! AttachmentRelativePath::isSafe($relativeDerivative)) {
                continue;
            }

            // Dedupe: multiple registered sizes can produce identical
            // output (same crop/dimensions collapsing to one file) —
            // one physical file gets one row, per
            // plan/01-ARCHITECTURE-AND-DATA.md §3.
            if (isset($files[$relativeDerivative])) {
                continue;
            }

            $absoluteDerivative = $basedir . $relativeDerivative;

            if (! file_exists($absoluteDerivative)) {
                continue;
            }

            $files[$relativeDerivative] = [
                'relativeLocalPath' => $relativeDerivative,
                'absoluteLocalPath' => $absoluteDerivative,
                'fileRole' => 'derivative',
                'mimeType' => (string) ($size['mime-type'] ?? wp_check_filetype($size['file'])['type'] ?? 'application/octet-stream'),
                'size' => filesize($absoluteDerivative),
            ];
        }

        return array_values($files);
    }
}
