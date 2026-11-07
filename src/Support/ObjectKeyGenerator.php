<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Real object-key generation. The local WordPress relative path is
 * the source of truth so imported/backdated media keeps the same
 * directory identity in the bucket that it has in uploads.
 */
final class ObjectKeyGenerator
{
    /**
     * @throws \InvalidArgumentException for a path that could escape the
     *     site's folder, or an unknown bucket mode. Callers get paths from
     *     `AttachmentFiles`, which already drops unsafe ones, so this is
     *     a backstop (plan/07-OPEN-QUESTIONS.md #56, L7/L8).
     */
    public static function generate(string $bucketMode, int $blogId, string $relativeLocalPath): string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativeLocalPath), '/');

        if (! AttachmentRelativePath::isSafe($relativePath)) {
            throw new \InvalidArgumentException('Unsafe relative path for an object key.');
        }

        return match ($bucketMode) {
            'dedicated' => 'uploads/' . $relativePath,
            'shared' => 'sites/' . $blogId . '/uploads/' . $relativePath,
            default => throw new \InvalidArgumentException('Unknown bucket mode: ' . $bucketMode),
        };
    }

    /**
     * Phase 7 backup bucket layout, namespaced per source bucket:
     * `<source>/current/<key>` mirrors what's live now. See
     * plan/07-OPEN-QUESTIONS.md #53.
     */
    public static function backupCurrent(string $sourceBucket, string $objectKey): string
    {
        return $sourceBucket . '/current/' . $objectKey;
    }

    /**
     * `<source>/archive/<date>/<row id>/<key>` holds a file removed from
     * the live bucket on that date. `$archivedAt` is the row's own
     * `archived_at` (a `Y-m-d H:i:s` string), so the folder can always be
     * found again from the database alone. The row id is part of the key
     * because two different versions of one file can share an object key,
     * and without it the second archive on the same day would overwrite
     * the first.
     */
    public static function backupArchive(string $sourceBucket, string $archivedAt, int $fileId, string $objectKey): string
    {
        return self::backupArchivePrefix($sourceBucket) . substr($archivedAt, 0, 10) . '/' . $fileId . '/' . $objectKey;
    }

    public static function backupArchivePrefix(string $sourceBucket): string
    {
        return $sourceBucket . '/archive/';
    }
}
