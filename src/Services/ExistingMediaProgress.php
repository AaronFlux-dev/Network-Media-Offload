<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The pure arithmetic behind the "push existing media" progress
 * popup — pulled out of ExistingMediaPushService so the done/
 * remaining boundary is unit-testable without a WordPress bootstrap.
 */
final class ExistingMediaProgress
{
    /**
     * @return array{total: int, offloaded: int, failed: int, remaining: int, done: bool}
     */
    public static function compute(int $total, int $offloaded, int $failed): array
    {
        return [
            'total' => $total,
            'offloaded' => $offloaded,
            'failed' => $failed,
            'remaining' => max(0, $total - $offloaded - $failed),
            'done' => $total === 0 || ($offloaded + $failed) >= $total,
        ];
    }
}
