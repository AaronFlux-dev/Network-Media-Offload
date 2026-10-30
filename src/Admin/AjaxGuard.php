<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\BucketOwnership;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The capability-then-nonce gate every AJAX handler in this plugin
 * needs before doing anything. `wp_send_json_error()` itself halts
 * execution via `wp_die()`, so a caller after this call can assume
 * both checks passed. Found duplicated — with only the capability
 * string and nonce action varying — across five call sites during a
 * full-codebase audit. See plan/07-OPEN-QUESTIONS.md #38.
 */
final class AjaxGuard
{
    public static function requireCapability(string $capability, string $nonceAction): void
    {
        if (! current_user_can($capability)) {
            wp_send_json_error(
                ['message' => __('You do not have permission to do this.', 'network-media-offload')],
                403
            );
        }

        check_ajax_referer($nonceAction);
    }

    /**
     * For a site action that queues bucket writes (push, retry, audit):
     * refused up front on an install that may not write to the site's
     * bucket, instead of queueing jobs that only wait. Safety Rule 13.
     */
    public static function requireBucketWritesForSite(int $blogId): void
    {
        $settings = (new NetworkSettingsRepository())->get();
        $bucket = $settings->bucketNameForSite((new SiteSettingsRepository())->get($blogId));
        $refusal = $bucket !== '' ? BucketOwnership::instance()->refusal($bucket, false) : null;

        if ($refusal !== null) {
            wp_send_json_error(['message' => $refusal]);
        }
    }
}
