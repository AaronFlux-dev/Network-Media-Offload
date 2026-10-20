<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The filterable offload statuses shown in the Media Library — same
 * query key and same wording in both the List view dropdown and the
 * Grid view toolbar filter, so they never drift apart. Mirrors the
 * vocabulary `OffloadStatusPresenter` already uses, minus the dynamic
 * "Failed: <reason>" detail (a dropdown option can't show a different
 * reason per attachment) and `local_delete_failed`'s note on
 * "Offloaded" (still just "Offloaded" here). See
 * plan/07-OPEN-QUESTIONS.md #35. `offloaded` and `offloaded_local_intact`
 * split what used to be one "Offloaded" option in two, matching the
 * presenter's own split — see plan/07-OPEN-QUESTIONS.md #36. `missing`
 * (Phase 6's audit) needs no special-cased query in
 * `MediaObjectRepository::findAttachmentIdsForStatusFilter()` — its
 * generic status-match fallback already handles it. See
 * plan/07-OPEN-QUESTIONS.md #47.
 */
final class OffloadStatusFilter
{
    public const QUERY_KEY = 'network_media_offload_status';

    /**
     * @return array<string, string> status value => plain-language label
     */
    public static function options(): array
    {
        return [
            'not_yet_pushed' => __('Not yet pushed', 'network-media-offload'),
            'queued' => __('Queued', 'network-media-offload'),
            'pushing' => __('Pushing…', 'network-media-offload'),
            'offloaded' => __('Offloaded', 'network-media-offload'),
            'offloaded_local_intact' => __('Offloaded, local copy intact', 'network-media-offload'),
            'failed' => __('Failed', 'network-media-offload'),
            'missing' => __('Missing', 'network-media-offload'),
        ];
    }

    public static function isValid(string $status): bool
    {
        return isset(self::options()[$status]);
    }
}
