<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Wires WordPress's `wp_delete_site` action — found missing during a
 * real-world usage audit: with nothing listening for this, a deleted
 * site's rows in this plugin's network-wide tables lived forever, and
 * any job still pending for it kept having JobDispatcher call
 * switch_to_blog() on a site that no longer exists, erroring
 * repeatedly until it finally exhausted its retry attempts with
 * nothing to show an admin why.
 *
 * Cancels queued work and removes this plugin's own tracking rows for
 * the deleted site. Never touches the bucket itself — consistent with
 * every other destructive action in this plugin defaulting to off; a
 * deleted site's bucket files, if any, are left in place with no
 * built-in cleanup tool, same as an attachment delete with "also
 * delete from the bucket" turned off.
 */
final class SiteDeletedSubscriber
{
    public function __construct(
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_action('wp_delete_site', [$this, 'handle']);
    }

    public function handle(\WP_Site $oldSite): void
    {
        $blogId = (int) $oldSite->blog_id;

        $this->jobs->deleteAllForSite($blogId);
        $this->objectFiles->deleteForMediaObjects($this->objects->idsForSite($blogId));
        $this->objects->deleteAllForSite($blogId);
        $this->siteSettings->delete($blogId);
    }
}
