<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\ObjectKeyPreview;
use PHPUnit\Framework\TestCase;

final class ObjectKeyPreviewTest extends TestCase
{
    public function test_shared_mode_substitutes_blog_id_year_month_and_filename(): void
    {
        $preview = ObjectKeyPreview::forSharedMode('sites/{blog_id}/uploads/{year}/{month}/{filename}');

        $this->assertMatchesRegularExpression(
            '#^sites/7/uploads/\d{4}/\d{2}/photo\.jpg$#',
            $preview
        );
    }

    public function test_dedicated_mode_has_no_blog_id_placeholder_left_in_the_output(): void
    {
        $preview = ObjectKeyPreview::forDedicatedMode('uploads/{year}/{month}/{filename}');

        $this->assertMatchesRegularExpression(
            '#^uploads/\d{4}/\d{2}/photo\.jpg$#',
            $preview
        );
        $this->assertStringNotContainsString('{blog_id}', $preview);
    }

    public function test_dedicated_mode_ignores_a_blog_id_placeholder_if_present(): void
    {
        $preview = ObjectKeyPreview::forDedicatedMode('{blog_id}/uploads/{filename}');

        $this->assertSame('{blog_id}/uploads/photo.jpg', $preview);
    }
}
