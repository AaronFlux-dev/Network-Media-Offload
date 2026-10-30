<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Support\OffloadStatusPresenter;
use PHPUnit\Framework\TestCase;

final class OffloadStatusPresenterTest extends TestCase
{
    public function test_no_media_object_means_not_yet_pushed(): void
    {
        $this->assertSame('Not yet pushed', OffloadStatusPresenter::label(null));
    }

    public function test_local_only_status_means_not_yet_pushed(): void
    {
        $mediaObject = $this->mediaObject('local_only');

        $this->assertSame('Not yet pushed', OffloadStatusPresenter::label($mediaObject));
    }

    public function test_offloaded_status_with_no_local_copy_is_labelled_plainly(): void
    {
        $mediaObject = $this->mediaObject('offloaded', hasLocalCopy: false);

        $this->assertSame('Offloaded', OffloadStatusPresenter::label($mediaObject));
    }

    public function test_offloaded_status_with_local_copy_intact_says_so(): void
    {
        $mediaObject = $this->mediaObject('offloaded', hasLocalCopy: true);

        $this->assertSame('Offloaded, local copy intact', OffloadStatusPresenter::label($mediaObject));
    }

    public function test_failed_status_includes_the_stored_error_message(): void
    {
        $mediaObject = $this->mediaObject('failed', 'The upload to the bucket failed.');

        $this->assertSame(
            'Failed: The upload to the bucket failed.',
            OffloadStatusPresenter::label($mediaObject)
        );
    }

    public function test_failed_status_without_a_stored_message_falls_back_to_a_generic_reason(): void
    {
        $mediaObject = $this->mediaObject('failed', null);

        $this->assertSame('Failed: unknown error', OffloadStatusPresenter::label($mediaObject));
    }

    public function test_offloaded_status_notes_when_the_local_copy_could_not_be_removed(): void
    {
        // A genuine local_delete_failed always implies the file is
        // still there — hasLocalCopy: true is what makes this branch
        // reachable at all, not just the error code on its own. See
        // OffloadStatusPresenter::offloadedLabel()'s own docblock.
        $mediaObject = $this->mediaObject('offloaded', null, 'local_delete_failed', hasLocalCopy: true);

        $this->assertSame(
            'Offloaded (local copy could not be removed — still on disk)',
            OffloadStatusPresenter::label($mediaObject)
        );
    }

    public function test_a_stale_local_delete_failed_flag_is_ignored_once_the_file_is_actually_gone(): void
    {
        // The error code is still set (never explicitly cleared), but
        // hasLocalCopy: false means the file is confirmed gone by some
        // other means — the stale message must not keep claiming
        // otherwise forever.
        $mediaObject = $this->mediaObject('offloaded', null, 'local_delete_failed', hasLocalCopy: false);

        $this->assertSame('Offloaded', OffloadStatusPresenter::label($mediaObject));
    }

    public function test_status_data_contains_the_same_slug_and_label_used_by_ui_surfaces(): void
    {
        $mediaObject = $this->mediaObject('queued');

        $this->assertSame([
            'slug' => 'queued',
            'label' => 'Queued',
        ], OffloadStatusPresenter::data($mediaObject));
    }

    public function test_missing_status_names_both_the_local_and_bucket_copy_as_gone(): void
    {
        // Phase 6's audit sets this when neither side has the file —
        // see plan/07-OPEN-QUESTIONS.md #47.
        $mediaObject = $this->mediaObject('missing');

        $this->assertSame(
            'Missing (a file could not be found or recovered; see the audit results)',
            OffloadStatusPresenter::label($mediaObject)
        );
        $this->assertSame('missing', OffloadStatusPresenter::statusSlug($mediaObject));
    }

    private function mediaObject(
        string $status,
        ?string $lastErrorMessage = null,
        ?string $lastErrorCode = null,
        ?bool $hasLocalCopy = null
    ): MediaObject {
        return new MediaObject(
            id: 1,
            blogId: 1,
            attachmentId: 42,
            currentRevision: 1,
            status: $status,
            lastErrorCode: $lastErrorCode,
            lastErrorMessage: $lastErrorMessage,
            hasLocalCopy: $hasLocalCopy
        );
    }
}
