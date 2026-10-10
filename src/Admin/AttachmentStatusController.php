<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\LocalCopyReconciler;
use NetworkMediaOffload\Support\OffloadStatusPresenter;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Phase 2 status display: a plain-language status column in the Media
 * Library list view, and the same status plus the "Push to bucket"
 * button in the Grid view attachment details popup and the single
 * attachment edit screen — both of those render through WordPress's
 * `attachment_fields_to_edit`, so one implementation covers both. See
 * plan/05-ADMIN-UI.md §4 and plan/07-OPEN-QUESTIONS.md #19.
 *
 * The button is hidden once an attachment is already offloaded — see
 * plan/07-OPEN-QUESTIONS.md #20.
 */
final class AttachmentStatusController
{
    private const COLUMN = 'network_media_offload_status';

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly LocalCopyReconciler $localCopyReconciler = new LocalCopyReconciler(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('manage_upload_columns', [$this, 'addColumn']);
        add_action('manage_media_custom_column', [$this, 'renderColumn'], 10, 2);
        add_filter('attachment_fields_to_edit', [$this, 'addStatusField'], 10, 2);
        add_filter('wp_prepare_attachment_for_js', [$this, 'addStatusToAttachmentJson'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueAssets']);
    }

    /**
     * The status pill also renders on the single attachment edit
     * screen (`post.php`), not just the Media Library (`upload.php`)
     * — both need this stylesheet, so `upload.php` alone isn't enough
     * to check for.
     */
    public function maybeEnqueueAssets(string $hookSuffix): void
    {
        if (! $this->isCurrentSiteConnected()) {
            return;
        }

        $screen = get_current_screen();
        $isAttachmentEditScreen = $screen !== null && $screen->post_type === 'attachment';

        if ($hookSuffix !== 'upload.php' && ! $isAttachmentEditScreen) {
            return;
        }

        wp_enqueue_style(
            'network-media-offload-media-library',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-media-library.css',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION
        );
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function addColumn(array $columns): array
    {
        if (! $this->isCurrentSiteConnected()) {
            return $columns;
        }

        $columns[self::COLUMN] = __('Offload status', 'network-media-offload');

        return $columns;
    }

    public function renderColumn(string $columnName, int $postId): void
    {
        if ($columnName !== self::COLUMN) {
            return;
        }

        $mediaObject = $this->objects->findByAttachment(get_current_blog_id(), $postId);

        echo OffloadStatusPresenter::pill($mediaObject);
    }

    /**
     * @param array<string, mixed> $formFields
     * @return array<string, mixed>
     */
    public function addStatusField(array $formFields, \WP_Post $post): array
    {
        if ($post->post_type !== 'attachment' || ! $this->isCurrentSiteConnected()) {
            return $formFields;
        }

        $mediaObject = $this->objects->findByAttachment(get_current_blog_id(), $post->ID);

        // The one place `has_local_copy` gets a real, live check — an
        // admin looking at one specific attachment is exactly the
        // case cheap enough to afford it, unlike every row in a list
        // table. See plan/07-OPEN-QUESTIONS.md #36.
        if ($mediaObject !== null) {
            $mediaObject = $this->localCopyReconciler->reconcile($mediaObject);
        }

        $html = OffloadStatusPresenter::pill($mediaObject);

        $alreadyOffloaded = $mediaObject !== null && $mediaObject->isOffloaded();

        if (! $alreadyOffloaded && current_user_can('upload_files')) {
            $html .= ' <a href="' . esc_url(PushAttachmentController::buildPushUrl($post->ID)) . '" class="button button-small">'
                . esc_html__('Push to bucket', 'network-media-offload')
                . '</a>';
        }

        $formFields[self::COLUMN] = [
            'label' => __('Offload status', 'network-media-offload'),
            'input' => 'html',
            'html' => $html,
            'show_in_edit' => true,
        ];

        return $formFields;
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    public function addStatusToAttachmentJson(array $response, \WP_Post $attachment): array
    {
        if ($attachment->post_type !== 'attachment' || ! $this->isCurrentSiteConnected()) {
            return $response;
        }

        $mediaObject = $this->objects->findByAttachment(get_current_blog_id(), $attachment->ID);
        $response['networkMediaOffloadStatus'] = OffloadStatusPresenter::data($mediaObject);

        return $response;
    }

    private function isCurrentSiteConnected(): bool
    {
        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get(get_current_blog_id());

        return $networkSettings->hasBucketForSite($siteSettings);
    }
}
