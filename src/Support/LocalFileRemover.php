<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * `wp_delete_file()` has no return value and never throws — a failed
 * delete (permissions, a locked file) is otherwise silently invisible.
 * Re-checking `file_exists()` afterward is the only way to know it
 * didn't work (Safety Rule 10, "surface the uncertainty instead of
 * assuming success"). Shared by `PushAttachmentService` (retention
 * cleanup right after a push) and `LocalCleanupService` (retroactive,
 * on-demand cleanup) — the exact same two-line check, used in two
 * genuinely different call sites, per plan/07-OPEN-QUESTIONS.md #36.
 */
final class LocalFileRemover
{
    /**
     * @return bool true if the file is confirmed gone afterward
     *     (already-gone counts as success — nothing to do).
     */
    public static function remove(string $absolutePath): bool
    {
        if (! file_exists($absolutePath)) {
            return true;
        }

        wp_delete_file($absolutePath);

        return ! file_exists($absolutePath);
    }
}
