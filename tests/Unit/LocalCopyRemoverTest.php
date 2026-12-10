<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Services\LocalCopyRemover;
use PHPUnit\Framework\TestCase;

/**
 * Freeing disk space may only delete a local file that is exactly the
 * copy verified in the bucket (plan/07-OPEN-QUESTIONS.md #60). Before,
 * it deleted every file the metadata listed, which lost an edited
 * image that was never pushed (#58) and nearly a re-uploaded PDF (#57).
 */
final class LocalCopyRemoverTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'nmo');
        file_put_contents($this->path, 'pushed bytes');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /**
     * @return array{relativeLocalPath: string, absoluteLocalPath: string, size: int}
     */
    private function file(): array
    {
        return ['relativeLocalPath' => '2026/10/head.jpg', 'absoluteLocalPath' => $this->path, 'size' => filesize($this->path)];
    }

    private function row(string $status = 'verified', ?string $checksum = 'default', ?int $size = null): MediaObjectFile
    {
        return new MediaObjectFile(
            id: 1,
            mediaObjectId: 9,
            revision: 2,
            relativeLocalPath: '2026/10/head.jpg',
            objectKey: 'uploads/2026/10/head.jpg',
            bucketName: 'nsd-motify',
            deliveryDomain: null,
            fileRole: 'original',
            mimeType: 'image/jpeg',
            expectedSize: $size ?? strlen('pushed bytes'),
            remoteSize: strlen('pushed bytes'),
            etag: md5('pushed bytes'),
            checksum: $checksum === 'default' ? md5('pushed bytes') : $checksum,
            status: $status
        );
    }

    public function test_the_verified_copy_may_be_removed(): void
    {
        $this->assertTrue(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row()));
    }

    public function test_a_file_with_no_verified_row_is_kept(): void
    {
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), null));
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row('pending')));
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row('failed')));
    }

    public function test_a_row_without_a_checksum_never_counts(): void
    {
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row('verified', null)));
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row('verified', '')));
    }

    public function test_different_bytes_under_a_verified_path_are_kept(): void
    {
        file_put_contents($this->path, 'other bytes!');

        $this->assertSame(strlen('pushed bytes'), strlen('other bytes!'), 'same size, so only the checksum can tell');
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row()));
    }

    public function test_a_size_mismatch_is_kept(): void
    {
        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($this->file(), $this->row('verified', 'default', 999)));
    }

    public function test_a_file_that_cannot_be_read_is_kept(): void
    {
        $file = $this->file();
        unlink($this->path);

        $this->assertFalse(LocalCopyRemover::matchesVerifiedCopy($file, $this->row()));
    }
}
