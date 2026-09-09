<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A durable marker on the WordPress attachment itself, independent of
 * this plugin's own `network_media_objects`/`network_media_object_files`
 * tables — a last-resort way to find where an attachment's original
 * file actually lives in the bucket if those tables were ever lost or
 * reset. Only tracks the original file, not every derivative (those
 * are recomputable from WordPress's own attachment metadata the same
 * way `AttachmentFiles` already does). WordPress core deletes this
 * automatically along with every other bit of postmeta when the
 * attachment itself is deleted — nothing here needs its own cleanup
 * path. See plan/07-OPEN-QUESTIONS.md #34.
 */
final class OffloadLocationMeta
{
    public const META_KEY = '_network_media_offload_location';

    public static function set(int $attachmentId, string $bucketName, string $objectKey, ?string $deliveryDomain): void
    {
        update_post_meta($attachmentId, self::META_KEY, wp_json_encode([
            'bucket_name' => $bucketName,
            'object_key' => $objectKey,
            'delivery_domain' => $deliveryDomain,
        ]));
    }

    /**
     * @return array{bucket_name: string, object_key: string, delivery_domain: string|null}|null
     */
    public static function get(int $attachmentId): ?array
    {
        $raw = get_post_meta($attachmentId, self::META_KEY, true);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! isset($decoded['bucket_name'], $decoded['object_key'])) {
            return null;
        }

        return [
            'bucket_name' => (string) $decoded['bucket_name'],
            'object_key' => (string) $decoded['object_key'],
            'delivery_domain' => isset($decoded['delivery_domain']) && $decoded['delivery_domain'] !== null
                ? (string) $decoded['delivery_domain']
                : null,
        ];
    }
}
