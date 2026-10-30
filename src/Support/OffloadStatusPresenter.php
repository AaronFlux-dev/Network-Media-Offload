<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

use NetworkMediaOffload\Persistence\MediaObject;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Plain-language status label shared by every Phase 2 display surface
 * (list column, Grid popup, single edit screen) — see
 * plan/05-ADMIN-UI.md §4 and plan/07-OPEN-QUESTIONS.md #19. Phase 3
 * adds `queued`/`pushing` as states this can actually observe, per
 * plan/07-OPEN-QUESTIONS.md #21.
 */
final class OffloadStatusPresenter
{
    public static function label(?MediaObject $mediaObject): string
    {
        if ($mediaObject === null) {
            return __('Not yet pushed', 'network-media-offload');
        }

        return match ($mediaObject->status) {
            'offloaded' => self::offloadedLabel($mediaObject),
            'queued' => __('Queued', 'network-media-offload'),
            'pushing' => __('Pushing…', 'network-media-offload'),
            'failed' => sprintf(
                /* translators: %s: plain-language reason the push failed */
                __('Failed: %s', 'network-media-offload'),
                $mediaObject->lastErrorMessage !== null && $mediaObject->lastErrorMessage !== ''
                    ? $mediaObject->lastErrorMessage
                    : __('unknown error', 'network-media-offload')
            ),
            // Phase 6's audit found this attachment's file in neither
            // the local uploads directory nor the bucket — see
            // plan/07-OPEN-QUESTIONS.md #47.
            'missing' => __('Missing (a file could not be found or recovered; see the audit results)', 'network-media-offload'),
            default => __('Not yet pushed', 'network-media-offload'),
        };
    }

    /**
     * Three distinct offloaded states, all gated on the stored
     * `has_local_copy` flag (not a live file_exists() check — see
     * `MediaObject::$hasLocalCopy`'s own docblock and
     * plan/07-OPEN-QUESTIONS.md #36). Gating `local_delete_failed` on
     * `hasLocalCopy` too, rather than trusting that flag on its own,
     * means a stale error from a delete that's since actually
     * succeeded (by any means, not just this plugin retrying) can
     * never keep claiming "still on disk" once the file is genuinely
     * gone.
     */
    private static function offloadedLabel(MediaObject $mediaObject): string
    {
        if ($mediaObject->hasLocalCopy !== true) {
            return __('Offloaded', 'network-media-offload');
        }

        if ($mediaObject->lastErrorCode === 'local_delete_failed') {
            return __('Offloaded (local copy could not be removed — still on disk)', 'network-media-offload');
        }

        return __('Offloaded, local copy intact', 'network-media-offload');
    }

    /**
     * The CSS-class-safe counterpart to `label()` — same status
     * grouping (an `offloaded` row with a `local_delete_failed` note
     * is still styled as "offloaded," matching `label()`'s own
     * treatment of it as a success with a caveat, not a failure).
     */
    public static function statusSlug(?MediaObject $mediaObject): string
    {
        if ($mediaObject === null) {
            return 'not-pushed';
        }

        return match ($mediaObject->status) {
            'offloaded' => $mediaObject->hasLocalCopy === true ? 'offloaded-local-intact' : 'offloaded',
            'queued' => 'queued',
            'pushing' => 'pushing',
            'failed' => 'failed',
            'missing' => 'missing',
            default => 'not-pushed',
        };
    }

    /**
     * @return array{slug: string, label: string}
     */
    public static function data(?MediaObject $mediaObject): array
    {
        return [
            'slug' => self::statusSlug($mediaObject),
            'label' => self::label($mediaObject),
        ];
    }

    /**
     * `label()` wrapped as a colored pill — the one markup
     * implementation every display surface (list column, Grid popup,
     * edit screen) uses, so the wording and the styling never drift
     * apart between them. See plan/05-ADMIN-UI.md §4.
     */
    public static function pill(?MediaObject $mediaObject): string
    {
        return sprintf(
            '<span class="nmo-status-pill nmo-status-pill--%s">%s</span>',
            esc_attr(self::statusSlug($mediaObject)),
            esc_html(self::label($mediaObject))
        );
    }
}
