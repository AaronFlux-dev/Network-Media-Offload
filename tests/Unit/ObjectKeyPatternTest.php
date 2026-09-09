<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\ObjectKeyPattern;
use PHPUnit\Framework\TestCase;

final class ObjectKeyPatternTest extends TestCase
{
    public function test_substitutes_year_month_filename_and_blog_id(): void
    {
        $key = ObjectKeyPattern::render(
            'sites/{blog_id}/uploads/{year}/{month}/{filename}',
            '2026',
            '08',
            'photo.jpg',
            7
        );

        $this->assertSame('sites/7/uploads/2026/08/photo.jpg', $key);
    }

    public function test_omits_blog_id_substitution_when_null(): void
    {
        $key = ObjectKeyPattern::render(
            'uploads/{year}/{month}/{filename}',
            '2026',
            '08',
            'photo.jpg',
            null
        );

        $this->assertSame('uploads/2026/08/photo.jpg', $key);
    }

    public function test_leaves_a_blog_id_placeholder_untouched_when_blog_id_is_null(): void
    {
        $key = ObjectKeyPattern::render('{blog_id}/{filename}', '2026', '08', 'photo.jpg', null);

        $this->assertSame('{blog_id}/photo.jpg', $key);
    }
}
