<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * DigitalOcean Spaces endpoints always follow one pattern — there's no
 * independent "endpoint" setting to enter or get out of sync with the
 * region. See plan/07-OPEN-QUESTIONS.md #11.
 */
final class SpacesEndpoint
{
    public static function forRegion(string $region): string
    {
        return "https://{$region}.digitaloceanspaces.com";
    }
}
