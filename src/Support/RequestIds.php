<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads an array of attachment/media IDs from `$_POST[$key]`, the same
 * shape every bulk-action AJAX handler in this plugin needs. `$default`
 * is what's returned when the key is absent or isn't an array — most
 * callers want `[]` (nothing selected), one caller
 * (`SiteSettingsController`) deliberately wants `null` to distinguish
 * "no explicit selection was posted" from "an empty selection was
 * posted," so that stays the caller's choice rather than a hidden
 * assumption baked in here. Found duplicated three times, with that
 * one difference silently drifting between copies, during a
 * full-codebase audit. See plan/07-OPEN-QUESTIONS.md #38.
 */
final class RequestIds
{
    /**
     * @template T of array<int, int>|null
     * @param T $default
     * @return array<int, int>|T
     */
    public static function fromPost(string $key, ?array $default = []): ?array
    {
        if (! isset($_POST[$key]) || ! is_array($_POST[$key])) {
            return $default;
        }

        // A nested array would cast to 1 and select attachment 1, so only
        // scalar values are read, and 0 is never a real ID
        // (plan/07-OPEN-QUESTIONS.md #56, I3).
        $ids = array_map('absint', array_filter($_POST[$key], 'is_scalar'));

        return array_values(array_filter($ids, static fn (int $id) => $id > 0));
    }
}
