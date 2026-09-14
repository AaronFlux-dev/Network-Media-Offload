<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\ExistingMediaPushService;
use NetworkMediaOffload\Services\LocalCleanupService;
use NetworkMediaOffload\Services\RetryFailedService;
use NetworkMediaOffload\Support\RequestIds;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Site Admin -> Network Media Offload (top-level menu item) —
 * plan/05-ADMIN-UI.md §3. Capability is `manage_options`, the
 * standard capability for a site's own Administrator — see
 * plan/07-OPEN-QUESTIONS.md #23.
 */
final class SiteSettingsController
{
    public const PAGE_SLUG = 'network-media-offload-site';
    private const SAVE_NONCE_ACTION = 'network_media_offload_save_site_settings';

    // Shared by every AJAX action on this screen — existing-media push
    // and retry-all's candidates/start/tick/stop are all gated by the
    // same `manage_options` capability check on the same page, so one
    // nonce action covers all of them rather than one per batch type.
    private const SITE_BATCH_NONCE_ACTION = 'network_media_offload_site_batch';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly ExistingMediaPushService $existingMediaPush = new ExistingMediaPushService(),
        private readonly RetryFailedService $retryFailedService = new RetryFailedService(),
        private readonly LocalCleanupService $localCleanupService = new LocalCleanupService()
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_post_network_media_offload_save_site_settings', [$this, 'handleSaveSettings']);
        add_action('wp_ajax_network_media_offload_existing_push_candidates', [$this, 'handleExistingPushCandidates']);
        add_action('wp_ajax_network_media_offload_start_existing_push', [$this, 'handleStart']);
        add_action('wp_ajax_network_media_offload_tick_existing_push', [$this, 'handleTick']);
        add_action('wp_ajax_network_media_offload_stop_existing_push', [$this, 'handleStop']);
        add_action('wp_ajax_network_media_offload_start_retry', [$this, 'handleStartRetry']);
        add_action('wp_ajax_network_media_offload_tick_retry', [$this, 'handleTickRetry']);
        add_action('wp_ajax_network_media_offload_stop_retry', [$this, 'handleStopRetry']);
        add_action('wp_ajax_network_media_offload_local_cleanup_candidates', [$this, 'handleLocalCleanupCandidates']);
        add_action('wp_ajax_network_media_offload_start_local_cleanup', [$this, 'handleStartLocalCleanup']);
        add_action('wp_ajax_network_media_offload_tick_local_cleanup', [$this, 'handleTickLocalCleanup']);
        add_action('wp_ajax_network_media_offload_stop_local_cleanup', [$this, 'handleStopLocalCleanup']);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueAssets']);
    }

    public function registerMenu(): void
    {
        if (! $this->isCurrentSiteConnected()) {
            return;
        }

        add_submenu_page(
            'upload.php',
            __('Network Media Offload', 'network-media-offload'),
            __('Network Media Offload', 'network-media-offload'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'renderPage']
        );
    }

    public function maybeEnqueueAssets(): void
    {
        if (($_GET['page'] ?? '') !== self::PAGE_SLUG) {
            return;
        }

        $this->requireCurrentSiteConnected();

        wp_enqueue_style(
            'network-media-offload-site',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-site-settings.css',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION
        );

        wp_enqueue_style('network-media-offload-bulk-popup');
        wp_enqueue_script('network-media-offload-bulk-popup');
        wp_enqueue_script('network-media-offload-confirmable-toggle');

        wp_enqueue_script(
            'network-media-offload-site',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-site-settings.js',
            ['network-media-offload-bulk-popup', 'network-media-offload-confirmable-toggle'],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );

        wp_localize_script('network-media-offload-site', 'networkMediaOffloadSite', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::SITE_BATCH_NONCE_ACTION),
            'i18n' => [
                'confirmRetention' => __(
                    'From now on, local copies will be deleted as soon as each file is confirmed safe in the bucket — including files already queued. This cannot be undone for files it already applies to. Anything that reads files directly from this server instead of through WordPress\'s own media URLs (backup plugins, malware scanners, some image-editing tools) will no longer be able to see them once removed. Continue?',
                    'network-media-offload'
                ),
                'existingPushTitle' => __('Push existing media to bucket', 'network-media-offload'),
                'existingPushReviewIntro' => __(
                    'These files have not been pushed to the bucket yet — uncheck anything you want to skip for now. Once started, this keeps working through the queue in the background even if you close this window — press Stop to actually cancel it.',
                    'network-media-offload'
                ),
                'colFile' => __('File', 'network-media-offload'),
                'colType' => __('File type', 'network-media-offload'),
                'colSize' => __('Size', 'network-media-offload'),
                'colReason' => __('Reason it failed', 'network-media-offload'),
                'retryTitle' => __('Retry failed files', 'network-media-offload'),
                'retryReviewIntro' => __(
                    'These files failed to push — uncheck anything you don\'t want to retry right now. Once started, this keeps working through the queue in the background even if you close this window — press Stop to actually cancel it.',
                    'network-media-offload'
                ),
                'cleanupTitle' => __('Free local disk space', 'network-media-offload'),
                'cleanupReviewIntro' => __(
                    'These files are already safely offloaded but still have a local copy — uncheck anything you want to keep for now. This only removes the local copy; the bucket copy is untouched either way.',
                    'network-media-offload'
                ),
                'colSpace' => __('Local space used', 'network-media-offload'),
                'startButton' => __('Start', 'network-media-offload'),
                'cancelButton' => __('Cancel', 'network-media-offload'),
                'closeButton' => __('Close', 'network-media-offload'),
                'stopButton' => __('Stop', 'network-media-offload'),
                'starting' => __('Starting…', 'network-media-offload'),
                'stopping' => __('Stopping…', 'network-media-offload'),
                'progress' => __('%1$d of %2$d done (%3$d failed)', 'network-media-offload'),
                'cleanupProgress' => __('%1$d of %2$d done (%3$d could not be removed)', 'network-media-offload'),
                'done' => __('Finished.', 'network-media-offload'),
                'nothingToDo' => __('Nothing to do right now.', 'network-media-offload'),
                'stopped' => __('Stopped. Remaining files were not touched.', 'network-media-offload'),
                'error' => __('Something went wrong. Try reloading this page.', 'network-media-offload'),
            ],
        ]);
    }

    public function renderPage(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'network-media-offload'));
        }

        $blogId = get_current_blog_id();
        $this->requireSiteConnected($blogId);

        $failed = $this->objects->findFailedForSite($blogId);

        $view = [
            'networkSettings' => $this->networkSettings->get(),
            'siteSettings' => $this->siteSettings->get($blogId),
            'statusCounts' => $this->objects->statusCountsForSite($blogId),
            'failed' => $failed,
            'retryCandidates' => $this->retryFailedService->candidates($blogId),
            'preview' => $this->existingMediaPush->preview($blogId, isset($_GET['recalculate'])),
            'existingPushInProgress' => $this->existingMediaPush->progress($blogId),
            'retryInProgress' => $this->retryFailedService->progress($blogId),
            'cleanupInProgress' => $this->localCleanupService->progress($blogId),
            // Cheap now that has_local_copy is a stored column — a
            // plain indexed count, not the filesystem scan the actual
            // candidates() list needs (see LocalCleanupService).
            'cleanupCandidateCount' => count($this->objects->findAttachmentIdsForStatusFilter($blogId, 'offloaded_local_intact')),
            'pageSlug' => self::PAGE_SLUG,
            'saveNonceAction' => self::SAVE_NONCE_ACTION,
            'justUpdated' => isset($_GET['updated']),
        ];

        extract($view, EXTR_SKIP);

        require NETWORK_MEDIA_OFFLOAD_PATH . 'src/Admin/views/site-settings.php';
    }

    public function handleSaveSettings(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::SAVE_NONCE_ACTION);

        $blogId = get_current_blog_id();
        $this->requireSiteConnected($blogId);

        $current = $this->siteSettings->get($blogId);

        $requestedRetention = ($_POST['retention_policy'] ?? 'keep_permanently') === 'remove_after_verified'
            ? 'remove_after_verified'
            : 'keep_permanently';

        // Switching TO "remove after verified" requires the one-time
        // confirmation dialog to have actually been confirmed
        // client-side first — mirrors the delete-on-delete gating in
        // NetworkSettingsController, plan/02-SAFETY.md rule 8.
        $permittedToSwitch = ConfirmableToggle::permitted(
            $current->retentionPolicy === 'remove_after_verified',
            ConfirmableToggle::confirmedFromPost('retention_policy')
        );
        $retentionPolicy = ($requestedRetention === 'remove_after_verified' && ! $permittedToSwitch)
            ? $current->retentionPolicy
            : $requestedRetention;

        $enabled = ! empty($_POST['enabled']);
        $rewriteEmbeddedUploadUrls = ! empty($_POST['rewrite_embedded_upload_urls']);

        $this->siteSettings->saveSiteAdminSettings($blogId, $retentionPolicy, $enabled, $rewriteEmbeddedUploadUrls);

        // A submenu of a real WP core admin file (registerMenu() below
        // uses 'upload.php', not a plugin-owned top-level slug) is
        // served through that file directly, not admin.php — the
        // redirect has to match wherever the menu actually lives.
        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, 'updated' => '1'],
            admin_url('upload.php')
        ));
        exit;
    }

    public function handleExistingPushCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->existingMediaPush->candidates(get_current_blog_id())]);
    }

    public function handleStart(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->existingMediaPush->start(get_current_blog_id(), RequestIds::fromPost('ids', null)));
    }

    public function handleTick(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->existingMediaPush->tick(get_current_blog_id()),
            __('No push is currently running.', 'network-media-offload')
        );
    }

    public function handleStop(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->existingMediaPush->stop(get_current_blog_id()));
    }

    public function handleStartRetry(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->retryFailedService->start(get_current_blog_id(), RequestIds::fromPost('ids', null)));
    }

    public function handleTickRetry(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->retryFailedService->tick(get_current_blog_id()),
            __('No retry run is currently in progress.', 'network-media-offload')
        );
    }

    public function handleStopRetry(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->retryFailedService->stop(get_current_blog_id()));
    }

    public function handleLocalCleanupCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->localCleanupService->candidates(get_current_blog_id())]);
    }

    public function handleStartLocalCleanup(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->localCleanupService->start(get_current_blog_id(), RequestIds::fromPost('ids')));
    }

    public function handleTickLocalCleanup(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->localCleanupService->tick(get_current_blog_id()),
            __('No cleanup run is currently in progress.', 'network-media-offload')
        );
    }

    public function handleStopLocalCleanup(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->localCleanupService->stop(get_current_blog_id()));
    }

    private function requireAjaxCapability(): void
    {
        AjaxGuard::requireCapability('manage_options', self::SITE_BATCH_NONCE_ACTION);

        if (! $this->isCurrentSiteConnected()) {
            wp_send_json_error(['message' => $this->unconfiguredSiteMessage()], 403);
        }
    }

    private function requireCurrentSiteConnected(): void
    {
        $this->requireSiteConnected(get_current_blog_id());
    }

    private function requireSiteConnected(int $blogId): void
    {
        if (! $this->isSiteConnected($blogId)) {
            wp_die(esc_html($this->unconfiguredSiteMessage()));
        }
    }

    private function isCurrentSiteConnected(): bool
    {
        return $this->isSiteConnected(get_current_blog_id());
    }

    private function isSiteConnected(int $blogId): bool
    {
        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get($blogId);

        return $networkSettings->hasBucketForSite($siteSettings);
    }

    private function unconfiguredSiteMessage(): string
    {
        return __('Network Media Offload is not configured for this site. Ask a network administrator to assign this site a dedicated bucket in Network Settings.', 'network-media-offload');
    }
}
