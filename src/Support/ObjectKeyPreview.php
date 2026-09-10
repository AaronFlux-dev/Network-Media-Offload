<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Builds the "here's what a real key would look like" example string
 * shown on the network settings screen, per
 * plan/03-MULTISITE-AND-STORAGE.md §4. Pure string formatting, using
 * the same fixed relative-path contract as real object-key generation.
 */
final class ObjectKeyPreview
{
    private const EXAMPLE_BLOG_ID = 7;
    private const EXAMPLE_RELATIVE_PATH = '2026/08/photo.jpg';

    public static function forSharedMode(): string
    {
        return ObjectKeyGenerator::generate('shared', self::EXAMPLE_BLOG_ID, self::EXAMPLE_RELATIVE_PATH);
    }

    public static function forDedicatedMode(): string
    {
        return ObjectKeyGenerator::generate('dedicated', self::EXAMPLE_BLOG_ID, self::EXAMPLE_RELATIVE_PATH);
    }
}
