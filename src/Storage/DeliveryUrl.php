<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The public URL for an object key, computed at render time. Callers
 * pass the bucket and delivery domain pinned on the file row at push
 * time, so changing a delivery domain only affects files pushed after
 * the change. See plan/03-MULTISITE-AND-STORAGE.md §5.
 */
final class DeliveryUrl
{
    public static function build(string $bucketName, string $region, ?string $customDomain, string $objectKey): string
    {
        $domain = $customDomain !== null && $customDomain !== ''
            ? $customDomain
            : "{$bucketName}.{$region}.digitaloceanspaces.com";

        $domain = rtrim(preg_replace('#^https?://#', '', $domain), '/');

        return "https://{$domain}/{$objectKey}";
    }
}
