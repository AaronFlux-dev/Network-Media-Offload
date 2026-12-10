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
 * Wires WordPress's `wp_update_attachment_metadata` filter to Safety
 * Rule 7 ("stale jobs never win"). Found missing during Phase 5
 * hardening: `JobDispatcher::isStale()` has compared a job's revision
 * against the media object's `current_revision` since Phase 3, but
 * nothing anywhere ever incremented `current_revision` — the check
 * existed but could never actually fire. See
 * plan/07-OPEN-QUESTIONS.md #24.
 *
 * This filter fires on every metadata write — including several times
 * during a single brand-new upload. Real live testing against
 * WordPress's own upload path found this the hard way:
 * `wp_create_image_subsizes()` calls `wp_update_attachment_metadata()`
 * itself (once before sub-sizes exist, then again after), and the
 * caller's own final call makes a third. An earlier version of this
 * class tried to tell "still the initial upload" apart from "a later
 * edit" by checking whether metadata already existed in the database
 * — wrong, because that's also true by the second of those three
 * calls, so a single new upload bumped the revision twice and left
 * two of its own just-created jobs discarded as stale before they
 * ever ran.
 *
 * The reliable signal is request-scoped, not database-scoped:
 * `NewAttachmentSubscriber` already runs on `add_attachment`, in the
 * same request, before any of this metadata churn happens for a
 * genuinely new upload. It marks the attachment here; a real edit
 * happens in an entirely separate later request, where nothing has
 * marked it, so this correctly bumps.
 */
final class AttachmentEditedSubscriber
{
    /** @var array<string, true> */
    private static array $createdThisRequest = [];

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    public static function markCreatedThisRequest(int $blogId, int $attachmentId): void
    {
        self::$createdThisRequest[$blogId . ':' . $attachmentId] = true;
    }

    public function register(): void
    {
        add_filter('wp_update_attachment_metadata', [$this, 'handle'], 10, 2);
    }

    /**
     * @param mixed $data
     * @return mixed
     */
    public function handle($data, int $attachmentId)
    {
        $blogId = get_current_blog_id();

        if (isset(self::$createdThisRequest[$blogId . ':' . $attachmentId])) {
            return $data;
        }

        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null) {
            return $data;
        }

        // This filter fires on incidental metadata churn too, not only
        // genuine edits — and if retention already removed the local
        // files, there's nothing to compare against or re-push. Safety
        // Rule 11: confirm the job's own precondition (a local file to
        // push) before enqueuing one whose failure is permanent. Found
        // live: a metadata write on an attachment whose local copy had
        // already been removed created a job that failed with
        // `no_local_file` — a permanent error code — flipping a
        // correctly `offloaded` record to `Failed` with no bucket-side
        // problem at all. See plan/07-OPEN-QUESTIONS.md #38.
        //
        // The files are looked up from the metadata being saved, not the
        // stored copy: this filter runs before the save, and WordPress's
        // image editor has already written the edited file under a new
        // name (`-e<timestamp>`). Checking the stored metadata looked for
        // the pre-edit original, which retention had removed, so the edit
        // was never pushed and a later cleanup deleted its only copy
        // (plan/07-OPEN-QUESTIONS.md #58).
        if (AttachmentFiles::forAttachment($attachmentId, is_array($data) ? $data : null) === []) {
            return $data;
        }

        $newRevision = $this->objects->bumpRevision($mediaObject->id);

        $siteSettings = $this->siteSettings->get($blogId);
        $networkSettings = $this->networkSettings->get();

        $canEnqueue = $siteSettings->enabled
            && $networkSettings->hasCredentials()
            && $networkSettings->hasBucketForSite($siteSettings);

        if ($canEnqueue && $this->jobs->create($blogId, $mediaObject->id, $newRevision) !== null) {
            $this->objects->markQueued($mediaObject->id);
        } else {
            // No job means nothing will ever re-verify this — leaving
            // it at `offloaded` would claim the bucket copy matches
            // content that just changed (Safety Rule 1).
            $this->objects->markLocalOnly($mediaObject->id);
        }

        return $data;
    }
}
