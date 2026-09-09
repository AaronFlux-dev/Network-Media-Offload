<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaJob;
use NetworkMediaOffload\Persistence\MediaObject;
use NetworkMediaOffload\Queue\JobDispatcher;
use PHPUnit\Framework\TestCase;

final class JobDispatcherStaleTest extends TestCase
{
    public function test_job_matching_the_current_revision_is_not_stale(): void
    {
        $job = $this->job(revision: 1);
        $mediaObject = $this->mediaObject(currentRevision: 1);

        $this->assertFalse(JobDispatcher::isStale($job, $mediaObject));
    }

    public function test_job_created_for_an_older_revision_is_stale(): void
    {
        $job = $this->job(revision: 1);
        $mediaObject = $this->mediaObject(currentRevision: 2);

        $this->assertTrue(JobDispatcher::isStale($job, $mediaObject));
    }

    private function job(int $revision): MediaJob
    {
        return new MediaJob(
            id: 1,
            jobType: 'push_attachment',
            blogId: 1,
            mediaObjectId: 1,
            revision: $revision,
            status: 'processing',
            attempts: 1
        );
    }

    private function mediaObject(int $currentRevision): MediaObject
    {
        return new MediaObject(
            id: 1,
            blogId: 1,
            attachmentId: 42,
            currentRevision: $currentRevision,
            status: 'queued'
        );
    }
}
