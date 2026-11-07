<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\AttachmentAuditor;
use NetworkMediaOffload\Services\DerivativeRegenerationService;
use NetworkMediaOffload\Services\ExistingMediaPushService;
use NetworkMediaOffload\Services\LocalCleanupService;
use NetworkMediaOffload\Services\PullMediaService;
use NetworkMediaOffload\Services\RetryFailedService;
use NetworkMediaOffload\Services\SiteAuditService;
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
    private const RETRY_DELETE_ACTION = 'network_media_offload_retry_delete';
    private const RETRY_DELETE_NONCE_ACTION = 'network_media_offload_retry_delete';
    private const REMOVE_MISSING_ACTION = 'network_media_offload_remove_missing';
    private const REMOVE_MISSING_NONCE_ACTION = 'network_media_offload_remove_missing';
    private const RESTORE_FROM_BACKUP_ACTION = 'network_media_offload_restore_from_backup';
    private const RESTORE_FROM_BACKUP_NONCE_ACTION = 'network_media_offload_restore_from_backup';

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
        private readonly LocalCleanupService $localCleanupService = new LocalCleanupService(),
        private readonly SiteAuditService $siteAuditService = new SiteAuditService(),
        private readonly PullMediaService $pullMediaService = new PullMediaService(),
        private readonly DerivativeRegenerationService $derivativeRegenerationService = new DerivativeRegenerationService(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly AttachmentAuditor $attachmentAuditor = new AttachmentAuditor()
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_post_network_media_offload_save_site_settings', [$this, 'handleSaveSettings']);
        add_action('admin_post_' . self::RETRY_DELETE_ACTION, [$this, 'handleRetryDelete']);
        add_action('admin_post_' . self::REMOVE_MISSING_ACTION, [$this, 'handleRemoveMissing']);
        add_action('admin_post_' . self::RESTORE_FROM_BACKUP_ACTION, [$this, 'handleRestoreFromBackup']);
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
        add_action('wp_ajax_network_media_offload_audit_candidates', [$this, 'handleAuditCandidates']);
        add_action('wp_ajax_network_media_offload_start_audit', [$this, 'handleStartAudit']);
        add_action('wp_ajax_network_media_offload_tick_audit', [$this, 'handleTickAudit']);
        add_action('wp_ajax_network_media_offload_stop_audit', [$this, 'handleStopAudit']);
        add_action('wp_ajax_network_media_offload_pull_candidates', [$this, 'handlePullCandidates']);
        add_action('wp_ajax_network_media_offload_start_pull', [$this, 'handleStartPull']);
        add_action('wp_ajax_network_media_offload_tick_pull', [$this, 'handleTickPull']);
        add_action('wp_ajax_network_media_offload_stop_pull', [$this, 'handleStopPull']);
        add_action('wp_ajax_network_media_offload_regenerate_candidates', [$this, 'handleRegenerateCandidates']);
        add_action('wp_ajax_network_media_offload_start_regenerate', [$this, 'handleStartRegenerate']);
        add_action('wp_ajax_network_media_offload_tick_regenerate', [$this, 'handleTickRegenerate']);
        add_action('wp_ajax_network_media_offload_stop_regenerate', [$this, 'handleStopRegenerate']);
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
                'retrying' => __('The connection dropped. Trying again…', 'network-media-offload'),
                'auditTitle' => __('Audit this site', 'network-media-offload'),
                'auditReviewIntro' => __(
                    'Checks every file of every offloaded attachment (and any found missing before) against both this server and the bucket. A file missing from the bucket is copied back from the backup bucket when it has one. Nothing is ever overwritten, and anything that needs a real action (pushing again, restoring a replaced file, or removing an attachment with nothing left anywhere) shows up afterward with its own button. Uncheck anything you want to skip.',
                    'network-media-offload'
                ),
                'auditProgress' => __('%1$d of %2$d checked (%3$d could not be checked)', 'network-media-offload'),
                'pullTitle' => __('Pull media back to server', 'network-media-offload'),
                'pullReviewIntro' => __(
                    'Downloads any file that is safely in the bucket but missing from this server, back to where it was. The bucket copy is never touched. Uncheck anything you want to skip.',
                    'network-media-offload'
                ),
                'pullProgress' => __('%1$d of %2$d done (%3$d failed)', 'network-media-offload'),
                'colMissing' => __('Missing locally', 'network-media-offload'),
                'regenerateTitle' => __('Regenerate missing derivatives', 'network-media-offload'),
                'regenerateReviewIntro' => __(
                    'For attachments whose original file is still on this server, restores any missing size from the bucket if a verified copy exists there, or regenerates it from the original otherwise. Uncheck anything you want to skip.',
                    'network-media-offload'
                ),
                'regenerateProgress' => __('%1$d of %2$d done (%3$d failed)', 'network-media-offload'),
                'colSizesMissing' => __('Sizes missing locally', 'network-media-offload'),
                'confirmRemoveMissing' => __(
                    'This attachment has files that are not on this server, in the bucket, or in the backup — there is nothing left anywhere to recover them from. Remove it from the Media Library? This cannot be undone.',
                    'network-media-offload'
                ),
                'confirmRestoreFromBackup' => __(
                    'The bucket now holds a different file where this attachment\'s file should be. It may belong to another attachment, for example after a database restore. Replace it with this attachment\'s copy from the backup? The file being replaced is not backed up by this action.',
                    'network-media-offload'
                ),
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
        $missing = $this->objects->findMissingForSite($blogId);

        $view = [
            'networkSettings' => $this->networkSettings->get(),
            'siteSettings' => $this->siteSettings->get($blogId),
            'statusCounts' => $this->objects->statusCountsForSite($blogId),
            'failed' => $failed,
            'missing' => $missing,
            'retryCandidates' => $this->retryFailedService->candidates($blogId),
            'preview' => $this->existingMediaPush->preview($blogId, isset($_GET['recalculate'])),
            'existingPushInProgress' => $this->existingMediaPush->progress($blogId),
            'retryInProgress' => $this->retryFailedService->progress($blogId),
            'cleanupInProgress' => $this->localCleanupService->progress($blogId),
            'auditInProgress' => $this->siteAuditService->progress($blogId),
            'pullInProgress' => $this->pullMediaService->progress($blogId),
            'regenerateInProgress' => $this->derivativeRegenerationService->progress($blogId),
            // Cheap now that has_local_copy is a stored column — indexed
            // queries, not the filesystem scan the actual candidates()
            // list needs (see LocalCleanupService).
            'cleanupCandidateCount' => count($this->localCleanupService->eligibleAttachmentIds($blogId)),
            'pageSlug' => self::PAGE_SLUG,
            'saveNonceAction' => self::SAVE_NONCE_ACTION,
            'justUpdated' => isset($_GET['updated']),
            'saveFailed' => isset($_GET['save_failed']),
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

        // A failed write must never read as "Settings saved"
        // (plan/07-OPEN-QUESTIONS.md #56, M3).
        $saved = $this->siteSettings->saveSiteAdminSettings($blogId, $retentionPolicy, $enabled, $rewriteEmbeddedUploadUrls);

        // A submenu of a real WP core admin file (registerMenu() below
        // uses 'upload.php', not a plugin-owned top-level slug) is
        // served through that file directly, not admin.php — the
        // redirect has to match wherever the menu actually lives.
        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, $saved ? 'updated' : 'save_failed' => '1'],
            admin_url('upload.php')
        ));
        exit;
    }

    /**
     * Shared by the "Needs attention" table's per-row **Retry delete**
     * link — the `deleted_locally` counterpart to
     * `PushAttachmentController::buildPushUrl()` for an ordinary failed
     * push. There's no attachment left to push for this row, only
     * bucket files to try removing again, so this re-enqueues a
     * `delete_remote_files` job instead. See
     * plan/07-OPEN-QUESTIONS.md #46.
     */
    public static function buildRetryDeleteUrl(int $mediaObjectId): string
    {
        return wp_nonce_url(
            add_query_arg(
                ['action' => self::RETRY_DELETE_ACTION, 'media_object_id' => $mediaObjectId],
                admin_url('admin-post.php')
            ),
            self::RETRY_DELETE_NONCE_ACTION
        );
    }

    public function handleRetryDelete(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::RETRY_DELETE_NONCE_ACTION);

        $mediaObjectId = isset($_GET['media_object_id']) ? absint($_GET['media_object_id']) : 0;
        $mediaObject = $mediaObjectId > 0 ? $this->objects->findById($mediaObjectId) : null;

        // Only a row this site actually owns, still in the exact state
        // this action is meant for — a stale link (the row already
        // retried successfully, or belongs to a different site) is a
        // no-op redirect rather than queuing a pointless job.
        if ($mediaObject !== null
            && $mediaObject->blogId === get_current_blog_id()
            && $mediaObject->status === 'deleted_locally'
        ) {
            $this->jobs->create($mediaObject->blogId, $mediaObject->id, $mediaObject->currentRevision, 'delete_remote_files');
        }

        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, 'updated' => '1'],
            admin_url('upload.php')
        ));
        exit;
    }

    /**
     * The "Missing" section's per-row **Remove attachment** link. Gated
     * client-side by a plain `confirm()` (see `confirmRemoveMissing` in
     * `maybeEnqueueAssets()`) rather than the heavier
     * review-table/`ConfirmableToggle` machinery used elsewhere — the
     * same proportion WordPress core itself uses for a single "Delete
     * Permanently" row action, not a setting that changes ongoing
     * behavior. See plan/07-OPEN-QUESTIONS.md #47.
     */
    public static function buildRemoveMissingUrl(int $attachmentId): string
    {
        return wp_nonce_url(
            add_query_arg(
                ['action' => self::REMOVE_MISSING_ACTION, 'attachment_id' => $attachmentId],
                admin_url('admin-post.php')
            ),
            self::REMOVE_MISSING_NONCE_ACTION
        );
    }

    public function handleRemoveMissing(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::REMOVE_MISSING_NONCE_ACTION);

        $attachmentId = isset($_GET['attachment_id']) ? absint($_GET['attachment_id']) : 0;
        $mediaObject = $attachmentId > 0 ? $this->objects->findByAttachment(get_current_blog_id(), $attachmentId) : null;

        // Only ever acts on a row genuinely still `missing` — a stale
        // link (already removed, or no longer missing because a pull
        // or push since fixed it) is a no-op redirect, never a
        // surprise deletion of something that's since become real
        // again.
        if ($mediaObject !== null && self::canRemoveMissing($mediaObject)) {
            // Force-deletes rather than trashing: a trashed attachment
            // with no file anywhere, on either side, isn't something
            // restoring from the trash could ever bring back correctly.
            // This fires DeleteAttachmentSubscriber the normal way, but
            // there's nothing left in the bucket for it to find.
            wp_delete_attachment($attachmentId, true);
        }

        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, 'updated' => '1'],
            admin_url('upload.php')
        ));
        exit;
    }

    /**
     * "Remove attachment" is only for an attachment whose original is gone
     * everywhere. With only some sizes lost the rest is still served, and
     * a different file can still be restored from the backup.
     */
    public static function canRemoveMissing(MediaObject $mediaObject): bool
    {
        return $mediaObject->status === 'missing' && ! in_array(
            $mediaObject->lastErrorCode,
            [AttachmentAuditor::REASON_SIZES_LOST, AttachmentAuditor::REASON_DIFFERENT_FILE],
            true
        );
    }

    /**
     * The "Missing" section's **Restore from backup** link, offered only
     * where the audit found a different file at one of the attachment's
     * keys. The one place the plugin overwrites an object whose content
     * doesn't match its record, so it needs the admin's confirmation
     * (`confirmRestoreFromBackup`). See
     * plan/12-STAGING-AND-DISASTER-RECOVERY.md A2.
     */
    public static function buildRestoreFromBackupUrl(int $attachmentId): string
    {
        return wp_nonce_url(
            add_query_arg(
                ['action' => self::RESTORE_FROM_BACKUP_ACTION, 'attachment_id' => $attachmentId],
                admin_url('admin-post.php')
            ),
            self::RESTORE_FROM_BACKUP_NONCE_ACTION
        );
    }

    public function handleRestoreFromBackup(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::RESTORE_FROM_BACKUP_NONCE_ACTION);

        $blogId = get_current_blog_id();
        $attachmentId = isset($_GET['attachment_id']) ? absint($_GET['attachment_id']) : 0;
        $mediaObject = $attachmentId > 0 ? $this->objects->findByAttachment($blogId, $attachmentId) : null;

        // Only for the exact finding this was offered for; a stale link
        // does nothing.
        if ($mediaObject !== null && $mediaObject->status === 'missing' && $mediaObject->lastErrorCode === AttachmentAuditor::REASON_DIFFERENT_FILE) {
            $this->attachmentAuditor->restoreFromBackup($blogId, $attachmentId);
        }

        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, 'updated' => '1'],
            admin_url('upload.php')
        ));
        exit;
    }

    public function handleAuditCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->siteAuditService->candidates(get_current_blog_id())]);
    }

    public function handleStartAudit(): void
    {
        $this->requireAjaxCapability();
        AjaxGuard::requireBucketWritesForSite(get_current_blog_id());

        wp_send_json_success($this->siteAuditService->start(get_current_blog_id(), RequestIds::fromPost('ids')));
    }

    public function handleTickAudit(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->siteAuditService->tick(get_current_blog_id()),
            __('No audit is currently running.', 'network-media-offload')
        );
    }

    public function handleStopAudit(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->siteAuditService->stop(get_current_blog_id()));
    }

    public function handlePullCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->pullMediaService->candidates(get_current_blog_id())]);
    }

    public function handleStartPull(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->pullMediaService->start(get_current_blog_id(), RequestIds::fromPost('ids')));
    }

    public function handleTickPull(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->pullMediaService->tick(get_current_blog_id()),
            __('No pull is currently running.', 'network-media-offload')
        );
    }

    public function handleStopPull(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->pullMediaService->stop(get_current_blog_id()));
    }

    public function handleRegenerateCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->derivativeRegenerationService->candidates(get_current_blog_id())]);
    }

    public function handleStartRegenerate(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->derivativeRegenerationService->start(get_current_blog_id(), RequestIds::fromPost('ids')));
    }

    public function handleTickRegenerate(): void
    {
        $this->requireAjaxCapability();

        BatchAjaxResponses::tick(
            $this->derivativeRegenerationService->tick(get_current_blog_id()),
            __('No regeneration run is currently in progress.', 'network-media-offload')
        );
    }

    public function handleStopRegenerate(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success($this->derivativeRegenerationService->stop(get_current_blog_id()));
    }

    public function handleExistingPushCandidates(): void
    {
        $this->requireAjaxCapability();

        wp_send_json_success(['candidates' => $this->existingMediaPush->candidates(get_current_blog_id())]);
    }

    public function handleStart(): void
    {
        $this->requireAjaxCapability();
        AjaxGuard::requireBucketWritesForSite(get_current_blog_id());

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
        AjaxGuard::requireBucketWritesForSite(get_current_blog_id());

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
