<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Wires WordPress's own `add_attachment` action to the queue —
 * plan/04-UPLOAD-AND-QUEUE-FLOW.md §2's automatic path. Fires once
 * per genuinely new attachment; by the time a cron tick claims the
 * resulting job, WordPress has always already finished writing
 * attachment metadata, so there's no ordering concern with enqueuing
 * this early.
 */
final class NewAttachmentSubscriber
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    public function register(): void
    {
        add_action('add_attachment', [$this, 'handle']);
    }

    public function handle(int $attachmentId): void
    {
        $blogId = get_current_blog_id();

        // Marked regardless of whether a job actually gets created
        // below — either way, this attachment's own metadata is about
        // to be written (possibly more than once) later in this same
        // request as part of finishing this same upload, and
        // AttachmentEditedSubscriber needs to know that's not a later
        // edit. See its docblock for why this exists.
        AttachmentEditedSubscriber::markCreatedThisRequest($blogId, $attachmentId);

        $siteSettings = $this->siteSettings->get($blogId);

        if (! $siteSettings->enabled) {
            return;
        }

        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials() || ! $networkSettings->hasBucketForSite($siteSettings)) {
            return;
        }

        $mediaObject = $this->objects->findOrCreate($blogId, $attachmentId);
        $this->jobs->create($blogId, $mediaObject->id, $mediaObject->currentRevision);
        $this->objects->markQueued($mediaObject->id);
    }
}
