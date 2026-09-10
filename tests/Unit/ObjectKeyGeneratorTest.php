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

    public function test_relative_path_is_normalized(): void
    {
        $this->assertSame(
            'uploads/2025/09/Icon-2.svg',
            ObjectKeyGenerator::generate('dedicated', 7, '\2025\09\Icon-2.svg')
        );
    }
}
