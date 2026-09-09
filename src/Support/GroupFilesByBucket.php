<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

use NetworkMediaOffload\Persistence\MediaObjectFile;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Groups a list of `MediaObjectFile` rows by their own stored
 * `bucketName` — every bucket call this plugin makes against more
 * than one file needs its files grouped by bucket first, since a
 * `SpacesClient` is scoped to one bucket. Shared instead of retyped
 * per caller; found duplicated verbatim in `PushAttachmentService` and
 * `DeleteAttachmentSubscriber` during a full-codebase audit. See
 * plan/07-OPEN-QUESTIONS.md #38.
 */
final class GroupFilesByBucket
{
    /**
     * @param array<int, MediaObjectFile> $files
     * @return array<string, array<int, MediaObjectFile>>
     */
    public static function group(array $files): array
    {
        $grouped = [];

        foreach ($files as $file) {
            $grouped[$file->bucketName][] = $file;
        }

        return $grouped;
    }
}
