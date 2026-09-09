<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Queue;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Retries are instant — no backoff delay — up to a configurable
 * attempt limit, per plan/07-OPEN-QUESTIONS.md #21. Pulled out as its
 * own pure function so the give-up boundary is unit-testable without
 * a WordPress bootstrap.
 *
 * Found during a real-world usage audit: every failure used to burn
 * through the full attempt limit identically, even ones no retry
 * could ever fix (no bucket configured, no local file, a genuine
 * collision) — three wasted cron ticks before giving up on something
 * that was never going to succeed. A permanent error now gives up
 * immediately, on its very first attempt.
 */
final class RetryPolicy
{
    /**
     * Error codes a retry can never fix — the condition itself has to
     * change (an admin configuring a bucket, a genuinely different
     * file appearing), not just time passing. Everything else
     * (`connection_failed`, `upload_failed`, `verification_connection_failed`,
     * `missing_after_upload`, `verification_failed`, or no code at
     * all) is treated as transient and keeps retrying as before.
     */
    private const PERMANENT_ERROR_CODES = [
        'not_configured',
        'site_disabled',
        'no_local_file',
        'collision',
    ];

    public static function nextStatus(int $attemptsSoFar, int $maxAttempts, ?string $errorCode = null): string
    {
        if ($errorCode !== null && in_array($errorCode, self::PERMANENT_ERROR_CODES, true)) {
            return 'failed';
        }

        return $attemptsSoFar >= $maxAttempts ? 'failed' : 'pending';
    }
}
