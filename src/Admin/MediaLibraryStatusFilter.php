<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Support\OffloadStatusFilter;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A "Filter by offload status" dropdown in the Media Library — the
 * List view gets a native filter dropdown next to the existing
 * mime-type/date ones (`restrict_manage_posts` + `pre_get_posts`,
 * exactly how WordPress's own filters work); the Grid view gets the
 * same filter added to the attachments-browser toolbar via JS, since
 * WordPress's Grid view has no PHP hook to add one — its queries run
 * through `wp_ajax_query_attachments()` instead of a page-load
 * `WP_Query`. Both read from the same `OffloadStatusFilter` option
 * list so the wording and query key never drift apart. See
 * plan/07-OPEN-QUESTIONS.md #35.
 */
final class MediaLibraryStatusFilter
{
    private static bool $listFilterRendered = false;

    public function __construct(
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_action('restrict_manage_posts', [$this, 'renderListFilter'], 10, 2);
        add_action('pre_get_posts', [$this, 'filterListQuery']);
        add_filter('ajax_query_attachments_args', [$this, 'filterGridQuery']);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueGridFilter']);
    }

    public function renderListFilter(string $postType, string $which): void
    {
        if ($postType !== 'attachment' || self::$listFilterRendered || ! $this->isCurrentSiteConnected()) {
            return;
        }

        self::$listFilterRendered = true;
        $current = isset($_GET[OffloadStatusFilter::QUERY_KEY])
            ? sanitize_key(wp_unslash($_GET[OffloadStatusFilter::QUERY_KEY]))
            : '';
        ?>
        <label for="<?php echo esc_attr(OffloadStatusFilter::QUERY_KEY); ?>" class="screen-reader-text">
            <?php esc_html_e('Filter by offload status', 'network-media-offload'); ?>
        </label>
        <select name="<?php echo esc_attr(OffloadStatusFilter::QUERY_KEY); ?>" id="<?php echo esc_attr(OffloadStatusFilter::QUERY_KEY); ?>">
            <option value=""<?php selected($current, ''); ?>>
                <?php esc_html_e('All offload statuses', 'network-media-offload'); ?>
            </option>
            <?php foreach (OffloadStatusFilter::options() as $value => $label) : ?>
                <option value="<?php echo esc_attr($value); ?>"<?php selected($current, $value); ?>>
                    <?php echo esc_html($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    public function filterListQuery(\WP_Query $query): void
    {
        if (
            ! is_admin()
            || ($GLOBALS['pagenow'] ?? '') !== 'upload.php'
            || ! $query->is_main_query()
            || $query->get('post_type') !== 'attachment'
            || ! $this->isCurrentSiteConnected()
        ) {
            return;
        }

        $status = isset($_GET[OffloadStatusFilter::QUERY_KEY])
            ? sanitize_key(wp_unslash($_GET[OffloadStatusFilter::QUERY_KEY]))
            : '';

        if ($status === '' || ! OffloadStatusFilter::isValid($status)) {
            return;
        }

        $ids = $this->objects->findAttachmentIdsForStatusFilter(get_current_blog_id(), $status);

        // An empty match must still constrain the query to nothing —
        // WP_Query ignores an empty post__in array entirely (falls
        // back to "no filter"), so a real, guaranteed-absent ID is
        // used instead of just leaving the array empty.
        $query->set('post__in', $ids === [] ? [0] : $ids);
    }

    /**
     * `wp_ajax_query_attachments()` only pulls a fixed whitelist of
     * keys from `$_REQUEST['query']` into the `$query` array this
     * filter receives — our custom key isn't on that list, so it's
     * read directly from the superglobal instead. This is the
     * standard, necessary workaround for adding any custom Grid view
     * filter; it's not bypassing a security check (the whitelist
     * exists to control which WP_Query args are settable at all, and
     * `post__in` — what we actually set — is already on it).
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function filterGridQuery(array $query): array
    {
        if (! $this->isCurrentSiteConnected()) {
            return $query;
        }

        $requestedQuery = $_REQUEST['query'] ?? [];
        $status = is_array($requestedQuery) && isset($requestedQuery[OffloadStatusFilter::QUERY_KEY])
            ? sanitize_key(wp_unslash($requestedQuery[OffloadStatusFilter::QUERY_KEY]))
            : '';

        if ($status === '' || ! OffloadStatusFilter::isValid($status)) {
            return $query;
        }

        $ids = $this->objects->findAttachmentIdsForStatusFilter(get_current_blog_id(), $status);
        $query['post__in'] = $ids === [] ? [0] : $ids;

        return $query;
    }

    public function maybeEnqueueGridFilter(string $hookSuffix): void
    {
        if ($hookSuffix !== 'upload.php' || ! $this->isCurrentSiteConnected()) {
            return;
        }

        wp_enqueue_script(
            'network-media-offload-grid-filter',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-media-grid-status-filter.js',
            ['media-views'],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );

        wp_localize_script('network-media-offload-grid-filter', 'networkMediaOffloadGridFilter', [
            'queryKey' => OffloadStatusFilter::QUERY_KEY,
            'allLabel' => __('All offload statuses', 'network-media-offload'),
            'options' => OffloadStatusFilter::options(),
        ]);
    }

    private function isCurrentSiteConnected(): bool
    {
        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get(get_current_blog_id());

        return $networkSettings->hasBucketForSite($siteSettings);
    }
}
