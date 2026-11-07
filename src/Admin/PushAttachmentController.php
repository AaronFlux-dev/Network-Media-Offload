<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\BulkPushService;
use NetworkMediaOffload\Services\PushAttachmentService;
use NetworkMediaOffload\Support\RequestIds;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The Media Library manual triggers: a "Push to bucket" row action
 * (still a simple synchronous single-file redirect — nothing to queue
 * for one file) and a "Push to bucket" Bulk Actions entry. The Bulk
 * Actions entry used to loop `PushAttachmentService::push()`
 * synchronously in one request — a real timeout risk on a large
 * selection, previously just warned about above a threshold
 * (plan/07-OPEN-QUESTIONS.md #18). It now opens the same review-table
 * + progress popup as "push existing media" and enqueues the
 * selection through the real queue via `BulkPushService`, removing
 * that risk instead of warning about it — see
 * plan/07-OPEN-QUESTIONS.md #33.
 *
 * The row action is hidden once an attachment is already offloaded
 * (nothing to trigger) or `missing` (Phase 6's audit found nothing on
 * either side, so there's no local file to push either — see
 * `MediaObject::canBePushed()`), but the service itself still
 * recognizes and safely no-ops/fails a push for either case anyway —
 * reachable via the Bulk Actions entry on a mixed selection. See
 * plan/07-OPEN-QUESTIONS.md #20 and #47.
 */
final class PushAttachmentController
{
    private const ACTION = 'network_media_offload_push_attachment';
    private const NONCE_ACTION = 'network_media_offload_push_attachment';
    private const BULK_ACTION = 'network_media_offload_bulk_push';
    private const BULK_BATCH_NONCE_ACTION = 'network_media_offload_bulk_push_batch';

    public function __construct(
        private readonly PushAttachmentService $pushAttachmentService = new PushAttachmentService(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly BulkPushService $bulkPushService = new BulkPushService(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('media_row_actions', [$this, 'addRowAction'], 10, 2);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_notices', [$this, 'renderResultNotice']);

        add_filter('bulk_actions-upload', [$this, 'addBulkAction']);
        add_action('wp_ajax_network_media_offload_bulk_push_candidates', [$this, 'handleBulkCandidates']);
        add_action('wp_ajax_network_media_offload_start_bulk_push', [$this, 'handleBulkStart']);
        add_action('wp_ajax_network_media_offload_tick_bulk_push', [$this, 'handleBulkTick']);
        add_action('wp_ajax_network_media_offload_stop_bulk_push', [$this, 'handleBulkStop']);
        add_filter('network_media_offload_bulk_actions', [$this, 'registerBulkActionConfig']);
    }

    /**
     * Contributes this action's config to the shared Media Library
     * bulk-action popup script — see `Plugin::registerBulkActionsScript()`
     * for why this is filter-based rather than each controller calling
     * its own `wp_localize_script()` (which would clobber the others'
     * data under the same object name).
     *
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
            'candidatesAction' => 'network_media_offload_bulk_push_candidates',
            'startAction' => 'network_media_offload_start_bulk_push',
            'tickAction' => 'network_media_offload_tick_bulk_push',
            'stopAction' => 'network_media_offload_stop_bulk_push',
            'doneField' => 'offloaded',
            'title' => __('Push to bucket', 'network-media-offload'),
            'columns' => [
                __('File', 'network-media-offload'),
                __('File type', 'network-media-offload'),
                '',
            ],
            'i18n' => [
                'reviewIntro' => __(
                    'Uncheck anything you want to skip. Once started, this keeps working through the queue in the background even if you close this window — press Stop to actually cancel it.',
                    'network-media-offload'
                ),
                'reviewIntroWithSkipped' => __(
                    '%d of your selection are already offloaded and are not shown below — nothing left to do for them. Uncheck anything else you want to skip. Once started, this keeps working through the queue in the background even if you close this window — press Stop to actually cancel it.',
                    'network-media-offload'
                ),
                'allSkipped' => __('Every file you selected is already offloaded — nothing to push.', 'network-media-offload'),
                'nothingToDo' => __('Nothing to push.', 'network-media-offload'),
                'startButton' => __('Start', 'network-media-offload'),
                'cancelButton' => __('Cancel', 'network-media-offload'),
                'closeButton' => __('Close', 'network-media-offload'),
                'stopButton' => __('Stop', 'network-media-offload'),
                'starting' => __('Starting…', 'network-media-offload'),
                'stopping' => __('Stopping…', 'network-media-offload'),
                'progress' => __('%1$d of %2$d done (%3$d failed)', 'network-media-offload'),
                'done' => __('Finished.', 'network-media-offload'),
                'stopped' => __('Stopped. Remaining files were not pushed.', 'network-media-offload'),
                'error' => __('Something went wrong. Try reloading this page.', 'network-media-offload'),
                'retrying' => __('The connection dropped. Trying again…', 'network-media-offload'),
            ],
        ];

        return $actions;
    }

    /**
     * Shared by the row action, the bulk action redirect, and the
     * Grid popup/edit screen button (`AttachmentStatusController`) so
     * there's exactly one place that builds this URL.
     */
    public static function buildPushUrl(int $attachmentId): string
    {
        return wp_nonce_url(
            add_query_arg(
                ['action' => self::ACTION, 'attachment_id' => $attachmentId],
                admin_url('admin-post.php')
            ),
            self::nonceAction($attachmentId)
        );
    }

    /**
     * Bound to the attachment, so a push link can't be reused for a
     * different one (plan/07-OPEN-QUESTIONS.md #56, L2).
     */
    private static function nonceAction(int $attachmentId): string
    {
        return self::NONCE_ACTION . '_' . $attachmentId;
    }

    /**
     * @param array<string, string> $actions
     */
    public function addRowAction(array $actions, \WP_Post $post): array
    {
        if ($post->post_type !== 'attachment' || ! current_user_can('upload_files') || ! $this->isCurrentSiteConnected()) {
            return $actions;
        }

        $mediaObject = $this->objects->findByAttachment(get_current_blog_id(), $post->ID);

        if ($mediaObject !== null && ! $mediaObject->canBePushed()) {
            return $actions;
        }

        $actions['network_media_offload_push'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(self::buildPushUrl($post->ID)),
            esc_html__('Push to bucket', 'network-media-offload')
        );

        return $actions;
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

        $actions[self::BULK_ACTION] = __('Push to bucket', 'network-media-offload');

        return $actions;
    }

    public function handleBulkCandidates(): void
    {
        $this->requireBulkAjaxCapability();

        $attachmentIds = RequestIds::fromPost('ids');
        $blogId = get_current_blog_id();

        wp_send_json_success($this->bulkPushService->candidates($blogId, $attachmentIds));
    }

    public function handleBulkStart(): void
    {
        $this->requireBulkAjaxCapability();

        $attachmentIds = RequestIds::fromPost('ids');
        $blogId = get_current_blog_id();
        AjaxGuard::requireBucketWritesForSite($blogId);

        // The candidates screen already excluded already-offloaded
        // attachments, but re-filter here too rather than trust the
        // client's posted list — JobDispatcher::processJob() would
        // also no-op an already-offloaded one safely, this just avoids
        // creating pointless job rows for it in the first place.
        $candidates = $this->bulkPushService->candidates($blogId, $attachmentIds);
        $toPush = array_column($candidates['candidates'], 'id');

        wp_send_json_success($this->bulkPushService->start($blogId, $toPush));
    }

    public function handleBulkTick(): void
    {
        $this->requireBulkAjaxCapability();

        BatchAjaxResponses::tick(
            $this->bulkPushService->tick(get_current_blog_id()),
            __('No push is currently running.', 'network-media-offload')
        );
    }

    public function handleBulkStop(): void
    {
        $this->requireBulkAjaxCapability();

        wp_send_json_success($this->bulkPushService->stop(get_current_blog_id()));
    }

    private function requireBulkAjaxCapability(): void
    {
        AjaxGuard::requireCapability('upload_files', self::BULK_BATCH_NONCE_ACTION);

        if (! $this->isCurrentSiteConnected()) {
            wp_send_json_error(['message' => $this->unconfiguredSiteMessage()], 403);
        }
    }

    public function handle(): void
    {
        if (! current_user_can('upload_files')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        $attachmentId = isset($_GET['attachment_id']) ? absint($_GET['attachment_id']) : 0;

        check_admin_referer(self::nonceAction($attachmentId));

        if (! $this->isCurrentSiteConnected()) {
            $this->redirectWithResult(false, $this->unconfiguredSiteMessage());
        }

        if ($attachmentId <= 0 || get_post_type($attachmentId) !== 'attachment') {
            wp_die(esc_html__('Invalid attachment.', 'network-media-offload'));
        }

        $result = $this->pushAttachmentService->push(get_current_blog_id(), $attachmentId);

        $this->redirectWithResult($result->success, $result->message);
    }

    /**
     * The message is kept for this user for one page load, not put in
     * the URL, so a crafted link can't make the notice say anything
     * (plan/07-OPEN-QUESTIONS.md #56, L1).
     */
    private function redirectWithResult(bool $success, string $message): void
    {
        set_transient(self::resultMessageKey(), $message, MINUTE_IN_SECONDS * 5);

        $redirectUrl = add_query_arg(
            ['network_media_offload_result' => $success ? 'success' : 'failure'],
            wp_get_referer() ?: admin_url('upload.php')
        );

        wp_safe_redirect($redirectUrl);
        exit;
    }

    /**
     * Only the single-attachment row action still redirects with a
     * query-string result — the Bulk Actions entry shows its own
     * outcome inside the popup itself (`assets/admin-media-library-bulk-actions.js`),
     * since it never reaches a real page redirect at all now.
     */
    public function renderResultNotice(): void
    {
        if (! isset($_GET['network_media_offload_result'])) {
            return;
        }

        $message = get_transient(self::resultMessageKey());
        delete_transient(self::resultMessageKey());

        if (! is_string($message) || $message === '') {
            return;
        }

        $isSuccess = $_GET['network_media_offload_result'] === 'success';

        printf(
            '<div class="notice %s is-dismissible"><p>%s</p></div>',
            $isSuccess ? 'notice-success' : 'notice-error',
            esc_html($message)
        );
    }

    private static function resultMessageKey(): string
    {
        return 'network_media_offload_push_result_' . get_current_user_id();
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
