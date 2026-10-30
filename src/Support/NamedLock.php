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
    /**
     * @param int $waitSeconds 0 (the default) gives up at once if another
     *     request holds the lock
     */
    public static function acquire(string $name, int $waitSeconds = 0): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::scoped($name), $waitSeconds)) === 1;
    }

    public static function release(string $name): void
    {
        global $wpdb;

        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::scoped($name)));
    }

    /**
     * Scoped to this install (its fingerprint covers the database and
     * table prefix), so two networks, or live and a staging copy, sharing
     * one MySQL server never block each other
     * (plan/12-STAGING-AND-DISASTER-RECOVERY.md E1). MySQL limits names to
     * 64 characters, hence the hash.
     */
    private static function scoped(string $name): string
    {
        return 'nmo_' . substr(md5(InstallFingerprint::compute() . $name), 0, 24);
    }
}
