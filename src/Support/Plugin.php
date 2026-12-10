<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

use NetworkMediaOffload\Admin\AttachmentStatusController;
use NetworkMediaOffload\Admin\LocalCleanupBulkActionController;
use NetworkMediaOffload\Admin\MediaLibraryStatusFilter;
use NetworkMediaOffload\Admin\NetworkSettingsController;
use NetworkMediaOffload\Admin\NewSiteNotice;
use NetworkMediaOffload\Admin\OwnershipController;
use NetworkMediaOffload\Admin\PushAttachmentController;
use NetworkMediaOffload\Admin\QueueHealthNotice;
use NetworkMediaOffload\Admin\SiteSettingsController;
use NetworkMediaOffload\Persistence\Schema;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Services\AttachmentEditedSubscriber;
use NetworkMediaOffload\Services\AttachmentUrlResolver;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\DeleteAttachmentSubscriber;
use NetworkMediaOffload\Services\NewAttachmentSubscriber;
use NetworkMediaOffload\Services\SiteDeletedSubscriber;
use NetworkMediaOffload\Services\UploadFilenameGuard;

if (! defined('ABSPATH')) {
    exit;
}

final class Plugin
{
    private const CRON_HOOK = 'network_media_offload_dispatch_queue';
    // Phase 7's backup sweep: its own hook on the same 5-minute schedule,
    // so a long backup never eats into the queue dispatcher's time.
    private const BACKUP_CRON_HOOK = 'network_media_offload_backup_sweep';
    private const CRON_SCHEDULE = 'network_media_offload_five_minutes';
    // Phase 8: reads every bucket's ownership marker once an hour, so a
    // database that went behind is flagged even if nothing writes.
    private const OWNER_CHECK_CRON_HOOK = 'network_media_offload_owner_check';
    private const CRON_HOOKS = [self::CRON_HOOK, self::BACKUP_CRON_HOOK, self::OWNER_CHECK_CRON_HOOK];

    private static ?Plugin $instance = null;

    public static function instance(): Plugin
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function onActivate(): void
    {
        Schema::migrate();
    }

    /**
     * WordPress passes whether this was a network deactivation. Either
     * way every site is cleared: before 0.2.5 each site's own cron
     * scheduled its copies (plan/07-OPEN-QUESTIONS.md #59).
     */
    public static function onDeactivate(bool $networkWide = false): void
    {
        self::clearScheduledEventsOnAllSites();
    }

    /**
     * Removes this plugin's cron events from every site's cron. Shared by
     * deactivation and uninstall.php.
     */
    public static function clearScheduledEventsOnAllSites(): void
    {
        $blogIds = function_exists('get_sites') && is_multisite()
            ? array_map('intval', get_sites(['fields' => 'ids', 'number' => 0]))
            : [get_current_blog_id()];

        foreach ($blogIds as $blogId) {
            $switched = is_multisite() && $blogId !== get_current_blog_id();

            if ($switched) {
                switch_to_blog($blogId);
            }

            self::clearScheduledEvents();

            if ($switched) {
                restore_current_blog();
            }
        }
    }

    private static function clearScheduledEvents(): void
    {
        foreach (self::CRON_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    public function boot(): void
    {
        Schema::maybeMigrate();

        // Needs only the database, so it runs even when credentials
        // can't be read: files already in a bucket keep their names
        // either way. See plan/07-OPEN-QUESTIONS.md #57.
        (new UploadFilenameGuard())->register();

        if (! Secrets::isAvailable()) {
            add_action('network_admin_notices', [self::class, 'renderMissingExtensionNotice']);
            add_action('admin_notices', [self::class, 'renderMissingExtensionNotice']);

            return;
        }

        add_action('admin_enqueue_scripts', [self::class, 'registerSharedBulkPopupAssets'], 5);
        add_action('admin_enqueue_scripts', [self::class, 'registerBulkActionsScript']);

        (new NetworkSettingsController())->register();
        (new AttachmentUrlResolver())->register();
        (new DeleteAttachmentSubscriber())->register();
        (new PushAttachmentController())->register();
        (new LocalCleanupBulkActionController())->register();
        (new AttachmentStatusController())->register();
        (new MediaLibraryStatusFilter())->register();
        (new NewAttachmentSubscriber())->register();
        (new AttachmentEditedSubscriber())->register();
        (new QueueHealthNotice())->register();
        (new SiteSettingsController())->register();
        (new SiteDeletedSubscriber())->register();
        (new NewSiteNotice())->register();
        (new OwnershipController())->register();

        add_filter('cron_schedules', [self::class, 'registerCronSchedule']); // phpcs:ignore WordPress.WP.CronInterval
        add_action(self::CRON_HOOK, [self::class, 'dispatchQueue']);
        add_action(self::BACKUP_CRON_HOOK, [self::class, 'runBackupSweep']);
        add_action(self::OWNER_CHECK_CRON_HOOK, [self::class, 'checkBucketOwnership']);

        // All three jobs are network-wide, so they live in the main site's
        // cron only: one copy to run and one to clear. Other sites drop the
        // copies they scheduled before 0.2.5 (plan/07-OPEN-QUESTIONS.md #59).
        if (! is_main_site()) {
            foreach (self::CRON_HOOKS as $hook) {
                if (wp_next_scheduled($hook)) {
                    self::clearScheduledEvents();
                    break;
                }
            }

            return;
        }

        foreach ([self::CRON_HOOK, self::BACKUP_CRON_HOOK] as $hook) {
            if (! wp_next_scheduled($hook)) {
                wp_schedule_event(time(), self::CRON_SCHEDULE, $hook);
            }
        }

        if (! wp_next_scheduled(self::OWNER_CHECK_CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', self::OWNER_CHECK_CRON_HOOK);
        }
    }

    public static function checkBucketOwnership(): void
    {
        BucketOwnership::instance()->checkAll();
    }

    /**
     * @param array<string, array{interval: int, display: string}> $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public static function registerCronSchedule(array $schedules): array
    {
        $schedules[self::CRON_SCHEDULE] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => __('Every 5 minutes (Network Media Offload)', 'network-media-offload'),
        ];

        return $schedules;
    }

    public static function dispatchQueue(): void
    {
        (new JobDispatcher())->dispatch();
    }

    public static function runBackupSweep(): void
    {
        (new BackupSweepService())->runFromCron();
    }

    /**
     * Registered (not enqueued) at a lower `admin_enqueue_scripts`
     * priority than every controller's own asset method, so the
     * shared review-table/progress popup used by every bulk action
     * (push existing media, retry all, Media Library bulk push,
     * process queue now) is one script/style loaded once, not copied
     * per feature — see plan/07-OPEN-QUESTIONS.md #33.
     */
    public static function registerSharedBulkPopupAssets(): void
    {
        wp_register_style(
            'network-media-offload-bulk-popup',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-bulk-action-popup.css',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION
        );

        wp_register_script(
            'network-media-offload-bulk-popup',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-bulk-action-popup.js',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );

        // Same reasoning, for the "turning this on needs a one-time
        // confirmation" checkbox/radio pattern both settings screens
        // use — one implementation instead of one per screen. See
        // plan/07-OPEN-QUESTIONS.md #38.
        wp_register_script(
            'network-media-offload-confirmable-toggle',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-confirmable-toggle.js',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );
    }

    /**
     * The Media Library's Bulk Actions dropdown can have more than one
     * entry that opens the shared review-table-then-progress popup
     * (push, remove-local-copy) — each controller contributes its own
     * config via the `network_media_offload_bulk_actions` filter
     * rather than calling `wp_localize_script()` itself, since a
     * second call with the same handle/object name would silently
     * overwrite the first controller's data instead of merging with
     * it. This is the one place that collects every contribution and
     * does the actual (single) enqueue + localize. See
     * plan/07-OPEN-QUESTIONS.md #36.
     */
    public static function registerBulkActionsScript(string $hookSuffix): void
    {
        if ($hookSuffix !== 'upload.php') {
            return;
        }

        wp_enqueue_style('network-media-offload-bulk-popup');
        wp_enqueue_script('network-media-offload-bulk-popup');

        wp_enqueue_script(
            'network-media-offload-media-library-bulk-actions',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-media-library-bulk-actions.js',
            ['network-media-offload-bulk-popup'],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );

        wp_localize_script('network-media-offload-media-library-bulk-actions', 'networkMediaOffloadBulkActions', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'actions' => apply_filters('network_media_offload_bulk_actions', []),
        ]);

        // Grid view's own "Bulk Select" toolbar has no PHP filter the
        // way the List view's Bulk Actions dropdown does — it's built
        // entirely in JS (wp.media.view.AttachmentsBrowser), the same
        // reason the status filter dropdown needed its own script for
        // that view. Same config, same popup, a second trigger only —
        // see assets/admin-media-grid-bulk-actions.js.
        wp_enqueue_script(
            'network-media-offload-media-grid-bulk-actions',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-media-grid-bulk-actions.js',
            ['media-views', 'network-media-offload-media-library-bulk-actions'],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );
    }

    /**
     * A network admin sees the real, actionable reason (found missing
     * during a real-world usage audit: previously only network admins
     * were ever told anything at all — a site admin just saw the
     * entire "Network Media Offload" menu vanish with no explanation
     * anywhere they could see). A site admin can't fix a missing PHP
     * extension, so they get a plain "this is unavailable, ask your
     * network admin" instead of the same technical detail.
     */
    public static function renderMissingExtensionNotice(): void
    {
        if (current_user_can('manage_network_options')) {
            echo '<div class="notice notice-error"><p>' .
                esc_html__(
                    'Network Media Offload requires the PHP "openssl" extension (with AES-256-GCM support) to store DigitalOcean Spaces credentials securely, and it is not available on this server. Ask your host to enable it before configuring this plugin.',
                    'network-media-offload'
                ) .
                '</p></div>';

            return;
        }

        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>' .
                esc_html__(
                    'Network Media Offload is currently unavailable on this network because a required server component is missing. Contact your network administrator.',
                    'network-media-offload'
                ) .
                '</p></div>';
        }
    }
}
