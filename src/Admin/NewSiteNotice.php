<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Found during a real-world usage audit: a new site defaults to
 * automatic offloading on (SiteSettings::$enabled defaults to true),
 * and the moment the network already has credentials configured, that
 * site's uploads start flowing to the bucket immediately — with no
 * notice anywhere explaining why. This tells a new site's own admin
 * once, the first time they're in wp-admin, and stays gone once
 * dismissed. Only ever shown on sites created after this existed —
 * wp_initialize_site doesn't fire retroactively for sites that
 * already existed.
 */
final class NewSiteNotice
{
    private const OPTION = 'network_media_offload_show_onboarding_notice';
    private const DISMISS_ACTION = 'network_media_offload_dismiss_onboarding_notice';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_action('wp_initialize_site', [$this, 'markNewSite']);
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_post_' . self::DISMISS_ACTION, [$this, 'dismiss']);
    }

    public function markNewSite(\WP_Site $newSite): void
    {
        switch_to_blog((int) $newSite->blog_id);
        update_option(self::OPTION, 1);
        restore_current_blog();
    }

    public function render(): void
    {
        if (! get_option(self::OPTION) || ! current_user_can('manage_options')) {
            return;
        }

        $networkSettings = $this->networkSettings->get();
        $siteSettings = $this->siteSettings->get(get_current_blog_id());

        if (! $networkSettings->hasCredentials() || ! $siteSettings->enabled || ! $networkSettings->hasBucketForSite($siteSettings)) {
            return;
        }

        $dismissUrl = wp_nonce_url(
            add_query_arg(['action' => self::DISMISS_ACTION], admin_url('admin-post.php')),
            self::DISMISS_ACTION
        );

        echo '<div class="notice notice-info"><p>' .
            esc_html__(
                'This network automatically pushes new Media Library uploads to DigitalOcean Spaces — new files on this site will be offloaded in the background, no action needed. See "Network Media Offload" in this site\'s admin menu for status and settings.',
                'network-media-offload'
            ) .
            ' <a href="' . esc_url($dismissUrl) . '">' . esc_html__('Dismiss', 'network-media-offload') . '</a></p></div>';
    }

    public function dismiss(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::DISMISS_ACTION);

        delete_option(self::OPTION);

        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }
}
