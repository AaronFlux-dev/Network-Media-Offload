<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The `tick` response every batch-driving AJAX handler in this plugin
 * sends: the service's own progress array on success, or a
 * plain-language "nothing running" error when the run state a batch
 * tracks itself in (RunState) has expired or was never started. Found duplicated
 * across six near-identical handler bodies (push existing media, retry
 * all, the Media Library bulk push, the Media Library bulk local
 * cleanup, the per-site local cleanup button, and "process queue now")
 * during a full-codebase audit. See plan/07-OPEN-QUESTIONS.md #38.
 *
 * `candidates` and `start` handlers stay each controller's own —
 * unlike `tick`, they genuinely differ in shape between a bulk action
 * (re-validates a client-posted selection against current eligibility
 * before starting) and a site-wide trigger (nothing to re-validate
 * against), so forcing them through one shared implementation would
 * hide real differences rather than remove duplicated ones.
 */
final class BatchAjaxResponses
{
    /**
     * @param array<string, mixed>|null $progress
     */
    public static function tick(?array $progress, string $noRunMessage): void
    {
        if ($progress === null) {
            wp_send_json_error(['message' => $noRunMessage]);
        }

        wp_send_json_success($progress);
    }
}
