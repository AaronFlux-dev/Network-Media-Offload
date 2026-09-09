<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Real object-key generation. {year}/{month} come from the
 * attachment's own post_date, not from parsing WordPress's actual
 * upload folder — that folder only exists when the site's "organize
 * uploads into month- and year-based folders" setting is on, which
 * this plugin doesn't control. See plan/07-OPEN-QUESTIONS.md #13.
 */
final class ObjectKeyGenerator
{
    public static function generate(string $pattern, string $bucketMode, int $blogId, int $attachmentId, string $filename): string
    {
        $postDate = get_post($attachmentId)?->post_date ?: current_time('mysql');
        $year = substr($postDate, 0, 4);
        $month = substr($postDate, 5, 2);

        $blogIdForPattern = $bucketMode === 'dedicated' ? null : $blogId;

        return ObjectKeyPattern::render($pattern, $year, $month, $filename, $blogIdForPattern);
    }
}
