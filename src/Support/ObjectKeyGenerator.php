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
    public static function generate(string $bucketMode, int $blogId, string $relativeLocalPath): string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativeLocalPath), '/');

        return $bucketMode === 'dedicated'
            ? 'uploads/' . $relativePath
            : 'sites/' . $blogId . '/uploads/' . $relativePath;
    }
}
