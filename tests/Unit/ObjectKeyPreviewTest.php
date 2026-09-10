<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\ObjectKeyPreview;
use PHPUnit\Framework\TestCase;

final class ObjectKeyPreviewTest extends TestCase
{
    public function test_shared_mode_uses_fixed_example_upload_path(): void
    {
        $this->assertSame('sites/7/uploads/2026/08/photo.jpg', ObjectKeyPreview::forSharedMode());
    }

    public function test_dedicated_mode_uses_fixed_example_upload_path(): void
    {
        $this->assertSame('uploads/2026/08/photo.jpg', ObjectKeyPreview::forDedicatedMode());
    }
}
