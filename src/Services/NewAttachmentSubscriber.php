<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Support\AttachmentFiles;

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

        // Tracked from the moment the post row exists, regardless of
        // whether it can be auto-queued yet — a row defaulting to
        // `local_only` displays identically to "no row at all"
        // everywhere in this plugin (see
        // MediaObjectRepository::statusCountsForSite()'s "no row yet
        // counts as local_only" handling), but a *real* row is what
        // lets AttachmentEditedSubscriber's own precondition check
        // pick this attachment up correctly on a later genuine edit —
        // it only ever acts on an attachment it can already find.
        $mediaObject = $this->objects->findOrCreate($blogId, $attachmentId);

        $siteSettings = $this->siteSettings->get($blogId);

        if (! $siteSettings->enabled) {
            return;
        }

        $networkSettings = $this->networkSettings->get();

        if (! $networkSettings->hasCredentials() || ! $networkSettings->hasBucketForSite($siteSettings)) {
            return;
        }

        // Safety Rule 11: add_attachment fires as soon as the post row
        // is inserted, not necessarily after the binary file lands on
        // disk (deferred importers, remote-URL media imports, some
        // page-builder upload flows). RetryPolicy treats `no_local_file`
        // as a permanent, unretryable failure, so enqueuing a job here
        // before there's anything to push would flip a perfectly fine,
        // still-arriving upload to a false `Failed` with no way to
        // self-correct. Leaving it at `local_only` instead means the
        // Media Library correctly shows "Not yet pushed" until a real
        // trigger (a later edit, once the file actually exists, or
        // "push existing media") queues it. Same precondition
        // `AttachmentEditedSubscriber` already has for the same reason.
        if (AttachmentFiles::forAttachment($attachmentId) === []) {
            return;
        }

        if ($this->jobs->create($blogId, $mediaObject->id, $mediaObject->currentRevision) !== null) {
            $this->objects->markQueued($mediaObject->id);
        }
    }
}
