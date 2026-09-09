<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one substitution rule behind every object key, real or example —
 * shared so the settings-screen preview (Support\ObjectKeyPreview) and
 * real key generation (Support\ObjectKeyGenerator) can never drift
 * apart. Fixed placeholders only, per plan/03-MULTISITE-AND-STORAGE.md
 * §4 — not a user-editable arbitrary template.
 */
final class ObjectKeyPattern
{
    public static function render(string $pattern, string $year, string $month, string $filename, ?int $blogId): string
    {
        $replacements = [
            '{year}' => $year,
            '{month}' => $month,
            '{filename}' => $filename,
        ];

        if ($blogId !== null) {
            $replacements['{blog_id}'] = (string) $blogId;
        }

        return str_replace(array_keys($replacements), array_values($replacements), $pattern);
    }
}
