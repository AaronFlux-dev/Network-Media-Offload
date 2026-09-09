<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The public URL for an object key — computed at render time, never
 * stored, so changing a delivery domain later needs no migration of
 * existing rows. See plan/03-MULTISITE-AND-STORAGE.md §5.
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
