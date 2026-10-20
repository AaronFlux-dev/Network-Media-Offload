<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Wires WordPress's own `delete_attachment` action to
 * `delete_remote_on_attachment_delete` (off by default), per
 * plan/04-UPLOAD-AND-QUEUE-FLOW.md §6. WordPress's own deletion is
 * never blocked on the bucket call either way — this enqueues a
 * `delete_remote_files` job rather than calling the bucket directly
 * from inside the hook, so a slow or failing remote delete never ties
 * up the admin request that triggered it, and gets the same
 * attempt-limited retry every other job type already has. The job
 * itself (`DeleteRemoteFilesService`, run by `JobDispatcher`) needs
 * neither a local file nor a live WordPress post — it only acts on
 * object keys already stored in `network_media_object_files` — so it
 * runs correctly however long after this hook it's actually claimed.
 * See plan/07-OPEN-QUESTIONS.md #46.
 *
 * Also cancels any other job still `pending` for this media object —
 * found live: a leftover auto-queued `push_attachment` job (created on
 * upload, never consumed because a manual push happened first) has no
 * revision mismatch to catch it as stale, so nothing stopped it from
 * running after the attachment was deleted and overwriting the
 * just-set `deleted_locally` status back to `failed`, corrupting the
 * "Needs attention" row (wrong label, a dead "Retry" link to a push
 * action for a post that no longer exists) in place of the correct
 * "Retry delete." See plan/07-OPEN-QUESTIONS.md #51.
 */
final class DeleteAttachmentSubscriber
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    public function register(): void
    {
        add_action('delete_attachment', [$this, 'handle']);
    }

    public function handle(int $attachmentId): void
    {
        $blogId = get_current_blog_id();
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null) {
            return;
        }

        // Must run before create() below, not after — otherwise the
        // delete job this method is about to create would itself still
        // be `pending` and get cancelled by its own cleanup call.
        $this->jobs->deletePendingForMediaObjects([$mediaObject->id]);

        if ($this->networkSettings->get()->deleteRemoteOnAttachmentDelete) {
            $this->jobs->create($blogId, $mediaObject->id, $mediaObject->currentRevision, 'delete_remote_files');
        }

        // Marked regardless of the setting — the WordPress attachment
        // is gone either way; this just means the rows still know
        // those bucket files exist and belong to something (off), or
        // that a job has just been queued to remove them (on, handled
        // above).
        $this->objects->markDeletedLocally($mediaObject->id);
    }
}
