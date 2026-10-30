<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The private object at `.network-media-offload/owner.json` in every
 * bucket the plugin writes to: which install owns the bucket, and a
 * sequence number raised on each request that writes to it. A database
 * whose own sequence for the bucket is lower is older than the bucket.
 * The leading dot keeps the key apart from every key the plugin
 * generates. See plan/12-STAGING-AND-DISASTER-RECOVERY.md B2/B3.
 */
final class OwnerMarker
{
    public const KEY = '.network-media-offload/owner.json';

    public function __construct(
        public readonly string $fingerprint,
        public readonly int $sequence,
        // Network domain and server hostname, for messages only.
        public readonly string $label,
        // UTC, `Y-m-d H:i:s`.
        public readonly string $writtenAt
    ) {
    }

    public function toJson(): string
    {
        return (string) json_encode([
            'fingerprint' => $this->fingerprint,
            'sequence' => $this->sequence,
            'label' => $this->label,
            'written_at' => $this->writtenAt,
        ]);
    }

    /**
     * Anything unreadable counts as no marker, never as a different
     * owner: the owner then writes a fresh one.
     */
    public static function fromJson(?string $json): ?self
    {
        $data = $json !== null ? json_decode($json, true) : null;

        if (! is_array($data) || ! is_string($data['fingerprint'] ?? null) || $data['fingerprint'] === '' || ! is_int($data['sequence'] ?? null)) {
            return null;
        }

        return new self(
            $data['fingerprint'],
            $data['sequence'],
            is_string($data['label'] ?? null) ? $data['label'] : '',
            is_string($data['written_at'] ?? null) ? $data['written_at'] : ''
        );
    }
}
