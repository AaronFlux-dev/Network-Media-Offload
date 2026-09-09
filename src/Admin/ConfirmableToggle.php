<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Safety Rule 8: turning on a setting with a real consequence (deleting
 * bucket files on attachment delete, removing local files on
 * retention) requires the one-time client-side confirmation dialog to
 * have actually been confirmed *this submit* — unless the setting was
 * already in that state, in which case re-saving the form isn't a new
 * transition and doesn't need re-confirming. Found duplicated three
 * times server-side (twice in `NetworkSettingsController`, once in
 * `SiteSettingsController`) during a full-codebase audit. See
 * plan/07-OPEN-QUESTIONS.md #38.
 */
final class ConfirmableToggle
{
    /**
     * Whether a transition into a state requiring confirmation is
     * actually allowed to happen this submit. Callers with a plain
     * boolean setting (an on/off checkbox) can use this directly as
     * the new value alongside "was it even requested"; a caller with a
     * non-boolean setting (e.g. a choice between two named states,
     * like retention policy) uses this to decide whether to accept the
     * requested value or fall back to the current one — that fallback
     * shape differs enough between callers that it stays theirs to
     * express, not folded in here.
     */
    public static function permitted(bool $alreadyInTargetState, bool $confirmedThisSubmit): bool
    {
        return $alreadyInTargetState || $confirmedThisSubmit;
    }

    public static function requestedFromPost(string $field): bool
    {
        return ! empty($_POST[$field]);
    }

    public static function confirmedFromPost(string $field): bool
    {
        return ! empty($_POST[$field . '_confirmed']);
    }
}
