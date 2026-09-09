<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaJobRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WordPress's own cron only runs on a real site visit, so a
 * genuinely low-traffic network could leave queued jobs sitting
 * untouched with nothing visibly wrong. This doesn't fix that — it
 * makes sure the condition is never silently invisible. See
 * plan/07-OPEN-QUESTIONS.md #22 and plan/05-ADMIN-UI.md §6.
 */
final class QueueHealthNotice
{
    private const DEFAULT_STALE_MINUTES = 30;

    public function __construct(
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    public function register(): void
    {
        add_action('network_admin_notices', [$this, 'render']);
        add_action('admin_notices', [$this, 'render']);
    }

    public function render(): void
    {
        if (! current_user_can('manage_network_options')) {
            return;
        }

        $staleMinutes = (int) apply_filters('network_media_offload_stale_queue_minutes', self::DEFAULT_STALE_MINUTES);
        $staleCount = $this->jobs->countStalePending($staleMinutes);

        if ($staleCount === 0) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: number of files stuck waiting, 2: minutes threshold */
                __(
                    'Network Media Offload: %1$d file(s) have been waiting more than %2$d minutes to be pushed to the bucket. This usually means the network isn\'t getting enough site visits to reliably trigger WordPress\'s background tasks. For reliable automatic pushing regardless of traffic, point a real server-level cron job at wp-cron.php on a fixed schedule (and set DISABLE_WP_CRON to true in wp-config.php) instead of relying on visits.',
                    'network-media-offload'
                ),
                $staleCount,
                $staleMinutes
            ))
        );
    }
}
