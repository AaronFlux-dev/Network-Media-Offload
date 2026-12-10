<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObject;
use PHPUnit\Framework\TestCase;

final class MediaObjectTest extends TestCase
{
    /**
     * @dataProvider pushableStatusProvider
     */
    public function test_can_be_pushed_matches_whether_a_manual_push_trigger_makes_sense(string $status, bool $expected): void
    {
        $mediaObject = new MediaObject(
            id: 1,
            blogId: 1,
            attachmentId: 42,
            currentRevision: 1,
            status: $status
        );

        $this->assertSame($expected, $mediaObject->canBePushed());
    }

    /**
     * A cleanup that kept files with no verified bucket copy says "push
     * this attachment again"; the button must exist for that
     * (plan/07-OPEN-QUESTIONS.md #60, #64).
     */
    public function test_an_offloaded_attachment_with_kept_files_can_be_pushed(): void
    {
        $note = static fn (?string $code): MediaObject => new MediaObject(
            id: 1,
            blogId: 1,
            attachmentId: 42,
            currentRevision: 1,
            status: 'offloaded',
            lastErrorCode: $code
        );

        $this->assertTrue($note('local_delete_failed')->canBePushed());
        $this->assertFalse($note(null)->canBePushed());
        $this->assertFalse($note('remote_delete_failed')->canBePushed());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function pushableStatusProvider(): array
    {
        return [
            'local_only can be pushed' => ['local_only', true],
            'queued can be pushed' => ['queued', true],
            'pushing can be pushed' => ['pushing', true],
            'failed can be pushed (that is the recovery path)' => ['failed', true],
            'deleted_locally can be pushed (defensive — unreachable via the UI, which already excludes it)' => ['deleted_locally', true],
            // Phase 6: plan/07-OPEN-QUESTIONS.md #47 — nothing on either
            // side to push, so the button that always failed with "no
            // local file to push" is hidden the same way "offloaded" is.
            'offloaded cannot be pushed — nothing left to do' => ['offloaded', false],
            'missing cannot be pushed — nothing local to push either' => ['missing', false],
        ];
    }
}
