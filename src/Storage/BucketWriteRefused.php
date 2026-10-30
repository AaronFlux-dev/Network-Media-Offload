<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A bucket write this install isn't allowed to make (Safety Rule 13).
 * Nothing was sent to the bucket.
 */
final class BucketWriteRefused extends \RuntimeException
{
    public function __construct(public readonly string $bucket, public readonly string $state)
    {
        parent::__construct(sprintf('Refused to write to bucket "%s": this install is %s for it.', $bucket, $state));
    }
}
