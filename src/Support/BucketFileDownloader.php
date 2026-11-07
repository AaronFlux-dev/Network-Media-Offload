<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Storage\SpacesClient;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Downloads one verified bucket file back to its original relative
 * local path, creating the destination directory first if it's gone
 * too. Shared by `PullAttachmentService` (restoring a whole attachment)
 * and `RegenerateDerivativesService` (restoring one missing derivative
 * before falling back to regenerating it) rather than each
 * reimplementing the same mkdir-then-download shape. See
 * plan/07-OPEN-QUESTIONS.md #47/#48.
 */
final class BucketFileDownloader
{
    public static function download(SpacesClient $client, MediaObjectFile $file, string $basedir): bool
    {
        // Never write outside the uploads folder, whatever the row says.
        if (! AttachmentRelativePath::isSafe($file->relativeLocalPath)) {
            return false;
        }

        $destination = $basedir . $file->relativeLocalPath;
        $directory = dirname($destination);

        if (! is_dir($directory) && ! wp_mkdir_p($directory)) {
            return false;
        }

        try {
            $client->get($file->objectKey, $destination);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
