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

        // Each path segment is encoded, so a key with a space, `#`, `?`
        // or `%` still points at that object (plan/07-OPEN-QUESTIONS.md
        // #56, L4). The `/` separators are kept.
        $path = implode('/', array_map('rawurlencode', explode('/', $objectKey)));

        return "https://{$domain}/{$path}";
    }
}
