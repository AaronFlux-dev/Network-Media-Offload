<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\LocalCleanupService;
use NetworkMediaOffload\Support\RequestIds;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The Media Library's "Remove local copy from server" Bulk Actions
 * entry — the same review-table-then-progress popup every other bulk
 * action in this plugin uses, over `LocalCleanupService`. Adding this
 * cost almost nothing once the per-site "Free local disk space"
 * button (and the `has_local_copy` column it depends on) already
 * existed — see plan/07-OPEN-QUESTIONS.md #36.
 */
final class LocalCleanupBulkActionController
{
    private const BULK_ACTION = 'network_media_offload_bulk_local_cleanup';
    private const BULK_BATCH_NONCE_ACTION = 'network_media_offload_bulk_local_cleanup_batch';

    public function __construct(
        private readonly LocalCleanupService $localCleanupService = new LocalCleanupService(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('bulk_actions-upload', [$this, 'addBulkAction']);
        add_action('wp_ajax_network_media_offload_bulk_local_cleanup_candidates', [$this, 'handleBulkCandidates']);
        add_action('wp_ajax_network_media_offload_start_bulk_local_cleanup', [$this, 'handleBulkStart']);
        add_action('wp_ajax_network_media_offload_tick_bulk_local_cleanup', [$this, 'handleBulkTick']);
        add_action('wp_ajax_network_media_offload_stop_bulk_local_cleanup', [$this, 'handleBulkStop']);
        add_filter('network_media_offload_bulk_actions', [$this, 'registerBulkActionConfig']);
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addBulkAction(array $actions): array
    {
        if (! $this->isCurrentSiteConnected()) {
            return $actions;
        }

        $actions[self::BULK_ACTION] = __('Remove local copy from server', 'network-media-offload');

        return $actions;
    }

    /**
     * @param array<int, array<string, mixed>> $actions
     * @return array<int, array<string, mixed>>
     */
    public function registerBulkActionConfig(array $actions): array
    {
        if (! $this->isCurrentSiteConnected()) {
            return $actions;
        }

        $actions[] = [
            'bulkAction' => self::BULK_ACTION,
            'nonce' => wp_create_nonce(self::BULK_BATCH_NONCE_ACTION),
            'candidatesAction' => 'network_media_offload_bulk_local_cleanup_candidates',
            'startAction' => 'network_media_offload_start_bulk_local_cleanup',
            'tickAction' => 'network_media_offload_tick_bulk_local_cleanup',
            'stopAction' => 'network_media_offload_stop_bulk_local_cleanup',
            'doneField' => 'removed',
            'title' => __('Remove local copy from server', 'network-media-offload'),
            'columns' => [
                __('File', 'network-media-offload'),
                __('File type', 'network-media-offload'),
                __('Local space used', 'network-media-offload'),
            ],
            'i18n' => [
                'reviewIntro' => __(
                    'Uncheck anything you want to keep for now. This only removes the local copy; the bucket copy is untouched either way.',
                    'network-media-offload'
                ),
                'reviewIntroWithSkipped' => __(
                    '%d of your selection either aren\'t offloaded yet or already have no local copy, and are not shown below. Uncheck anything else you want to keep for now.',
                    'network-media-offload'
                ),
                'allSkipped' => __('Nothing in your selection has a local copy to remove.', 'network-media-offload'),
                'nothingToDo' => __('Nothing to remove.', 'network-media-offload'),
                'startButton' => __('Start', 'network-media-offload'),
                'cancelButton' => __('Cancel', 'network-media-offload'),
                'closeButton' => __('Close', 'network-media-offload'),
                'stopButton' => __('Stop', 'network-media-offload'),
                'starting' => __('Starting…', 'network-media-offload'),
                'stopping' => __('Stopping…', 'network-media-offload'),
                'progress' => __('%1$d of %2$d done (%3$d failed)', 'network-media-offload'),
                'done' => __('Finished.', 'network-media-offload'),
                'stopped' => __('Stopped. Remaining files were not touched.', 'network-media-offload'),
                'error' => __('Something went wrong. Try reloading this page.', 'network-media-offload'),
                'retrying' => __('The connection dropped. Trying again…', 'network-media-offload'),
            ],
        ];

        return $actions;
    }

    public function handleBulkCandidates(): void
    {
        $this->requireBulkAjaxCapability();

        wp_send_json_success($this->localCleanupService->candidatesFromSelection(get_current_blog_id(), RequestIds::fromPost('ids')));
    }

    public function handleBulkStart(): void
    {
        $this->requireBulkAjaxCapability();

        $blogId = get_current_blog_id();

        // Same reasoning as PushAttachmentController's bulk start: the
        // review screen already excluded ineligible attachments, but
        // re-filter here too rather than trust the client's posted
        // list outright.
        $result = $this->localCleanupService->candidatesFromSelection($blogId, RequestIds::fromPost('ids'));
        $toClean = array_column($result['candidates'], 'id');

        wp_send_json_success($this->localCleanupService->start($blogId, $toClean));
    }

    public function handleBulkTick(): void
    {
        $this->requireBulkAjaxCapability();

        BatchAjaxResponses::tick(
            $this->localCleanupService->tick(get_current_blog_id()),
            __('No cleanup run is currently in progress.', 'network-media-offload')
        );
    }

    public function handleBulkStop(): void
    {
        $this->requireBulkAjaxCapability();

        wp_send_json_success($this->localCleanupService->stop(get_current_blog_id()));
    }

    private function requireBulkAjaxCapability(): void
    {
        AjaxGuard::requireCapability('upload_files', self::BULK_BATCH_NONCE_ACTION);

        if (! $this->isCurrentSiteConnected()) {
            wp_send_json_error(['message' => $this->unconfiguredSiteMessage()], 403);
        }
    }

    private function isCurrentSiteConnected(): bool
    {
        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get(get_current_blog_id());

        return $networkSettings->hasBucketForSite($siteSettings);
    }

    private function unconfiguredSiteMessage(): string
    {
        return __('Network Media Offload is not configured for this site. Ask a network administrator to assign this site a bucket first.', 'network-media-offload');
    }
}
