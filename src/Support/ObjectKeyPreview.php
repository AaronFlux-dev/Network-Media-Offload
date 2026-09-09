<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Builds the "here's what a real key would look like" example string
 * shown on the network settings screen, per
 * plan/03-MULTISITE-AND-STORAGE.md §4. Pure string formatting — no
 * relation to the real object-key generation Phase 2 will build for
 * actual pushes.
 */
final class ObjectKeyPreview
{
    private const EXAMPLE_BLOG_ID = 7;
    private const EXAMPLE_FILENAME = 'photo.jpg';

    public static function forSharedMode(string $pattern): string
    {
        return ObjectKeyPattern::render($pattern, gmdate('Y'), gmdate('m'), self::EXAMPLE_FILENAME, self::EXAMPLE_BLOG_ID);
    }

    public static function forDedicatedMode(string $pattern): string
    {
        return ObjectKeyPattern::render($pattern, gmdate('Y'), gmdate('m'), self::EXAMPLE_FILENAME, null);
    }
}
