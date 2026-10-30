<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Asked by `SpacesClient` before every bucket write, as the last line of
 * Safety Rule 13 (only the owning install changes a bucket). Both throw
 * `BucketWriteRefused` to stop the write before any request is sent.
 */
interface WriteGuard
{
    /** Before a put or copy into `$bucket`. */
    public function beforeWrite(string $bucket): void;

    /** Before a delete from `$bucket`. */
    public function beforeDelete(string $bucket): void;
}
