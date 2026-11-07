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
 *
 * The region goes straight into a hostname, so only a plain region code
 * (letters then a digit or two, like "nyc3") is accepted. See
 * plan/07-OPEN-QUESTIONS.md #56 (M7).
 */
final class SpacesEndpoint
{
    public static function isValidRegion(string $region): bool
    {
        return (bool) preg_match('/^[a-z]{2,6}[0-9]{1,2}$/', $region);
    }

    /**
     * @throws \InvalidArgumentException for anything but a plain region
     *     code. An empty region (not configured yet) is left to the
     *     callers' own "not configured" checks.
     */
    public static function forRegion(string $region): string
    {
        if ($region !== '' && ! self::isValidRegion($region)) {
            throw new \InvalidArgumentException('Invalid DigitalOcean Spaces region.');
        }

        return "https://{$region}.digitaloceanspaces.com";
    }
}
