<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A non-blocking, server-wide MySQL lock (`GET_LOCK(name, 0)`), used so
 * only one request at a time works a backup sweep or a restore. The lock
 * belongs to the database connection, so it is released automatically if
 * the request dies mid-batch — nothing is left stuck the way a
 * transient-based flag would be. See plan/07-OPEN-QUESTIONS.md #53.
 */
final class NamedLock
{
    public static function acquire(string $name): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::scoped($name))) === 1;
    }

    public static function release(string $name): void
    {
        global $wpdb;

        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::scoped($name)));
    }

    /**
     * Scoped to this install's table prefix, so two networks sharing one
     * MySQL server never block each other. MySQL limits names to 64
     * characters, hence the hash.
     */
    private static function scoped(string $name): string
    {
        global $wpdb;

        return 'nmo_' . substr(md5($wpdb->base_prefix . $name), 0, 24);
    }
}
