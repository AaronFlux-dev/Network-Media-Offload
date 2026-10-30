<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

if (! defined('ABSPATH')) {
    exit;
}

final class PushResult
{
    // This install may not write to the bucket right now (Safety Rule
    // 13). Nothing was recorded; the push should wait, not fail.
    public const NOT_OWNER = 'not_owner';

    private function __construct(
        public readonly bool $success,
        public readonly string $message,
        public readonly ?string $errorCode = null,
        public readonly bool $alreadyOffloaded = false
    ) {
    }

    public static function success(string $message): self
    {
        return new self(true, $message);
    }

    /**
     * Distinct from `success()` so callers that count outcomes (the
     * Bulk Actions handler) don't lump "nothing to do" in with "files
     * were actually pushed" — see plan/07-OPEN-QUESTIONS.md #20.
     */
    public static function alreadyOffloaded(string $message): self
    {
        return new self(true, $message, null, true);
    }

    public static function failure(string $message, ?string $errorCode = null): self
    {
        return new self(false, $message, $errorCode);
    }
}
