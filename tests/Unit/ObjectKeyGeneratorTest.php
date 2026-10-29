<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\ObjectKeyGenerator;
use PHPUnit\Framework\TestCase;

final class ObjectKeyGeneratorTest extends TestCase
{
    public function test_shared_mode_keeps_same_basename_files_distinct(): void
    {
        $this->assertSame(
            'sites/7/uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::generate('shared', 7, '2025/09/Icon-2.svg')
        );
        $this->assertSame(
            'sites/7/uploads/2025/10/Icon-2.svg',
            ObjectKeyGenerator::generate('shared', 7, '2025/10/Icon-2.svg')
        );
    }

    public function test_dedicated_mode_uses_uploads_relative_path(): void
    {
        $this->assertSame(
            'uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::generate('dedicated', 7, '2025/09/Icon-2.svg')
        );
    }

    public function test_backup_keys_are_namespaced_by_source_bucket(): void
    {
        $this->assertSame(
            'site-bucket/current/uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::backupCurrent('site-bucket', 'uploads/2025/09/Icon-2.svg')
        );
        $this->assertSame(
            'site-bucket/archive/2026-10-28/42/uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::backupArchive('site-bucket', '2026-10-28 03:15:42', 42, 'uploads/2025/09/Icon-2.svg')
        );
        $this->assertSame('site-bucket/archive/', ObjectKeyGenerator::backupArchivePrefix('site-bucket'));
    }

    public function test_relative_path_is_normalized(): void
    {
        $this->assertSame(
            'uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::generate('dedicated', 7, '\2025\09\Icon-2.svg')
        );
    }
}
