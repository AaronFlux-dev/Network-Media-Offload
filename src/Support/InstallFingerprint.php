<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Who this install is, from values a database copy or a staging push
 * never carries along: the database connection and table prefix come from
 * this server's `wp-config.php`, and the path from where WordPress runs.
 * A copied database runs under the target's `wp-config.php`, so it gets
 * that install's fingerprint, not the source's. Never the domain (a push
 * rewrites it) or the server hostname (load balancers change it between
 * requests). See plan/12-STAGING-AND-DISASTER-RECOVERY.md B1.
 *
 * `NETWORK_MEDIA_OFFLOAD_INSTALL_ID` is added to the hash, never used
 * instead of it, so a staging tool that copies `wp-config.php` constants
 * across still leaves the other values to tell the two apart.
 */
final class InstallFingerprint
{
    public const INSTALL_ID_CONSTANT = 'NETWORK_MEDIA_OFFLOAD_INSTALL_ID';

    public static function compute(): string
    {
        global $wpdb;

        // Filterable only so tests can act as another install; the
        // filter is not a setting.
        return (string) apply_filters('network_media_offload_install_fingerprint', self::hash(
            defined('DB_HOST') ? (string) DB_HOST : '',
            defined('DB_NAME') ? (string) DB_NAME : '',
            defined('DB_USER') ? (string) DB_USER : '',
            (string) ($wpdb->base_prefix ?? ''),
            defined('ABSPATH') ? (string) ABSPATH : '',
            self::installId()
        ));
    }

    public static function hash(string $dbHost, string $dbName, string $dbUser, string $tablePrefix, string $path, ?string $installId): string
    {
        return hash('sha256', implode("\n", [
            strtolower(trim($dbHost)),
            $dbName,
            $dbUser,
            $tablePrefix,
            rtrim(str_replace('\\', '/', $path), '/'),
            $installId ?? '',
        ]));
    }

    /**
     * The short form shown on the settings screen, so live and staging can
     * be compared side by side.
     */
    public static function shortId(string $fingerprint): string
    {
        return strtoupper(substr($fingerprint, 0, 4) . '-' . substr($fingerprint, 4, 4));
    }

    public static function installId(): ?string
    {
        return defined(self::INSTALL_ID_CONSTANT) && (string) constant(self::INSTALL_ID_CONSTANT) !== ''
            ? (string) constant(self::INSTALL_ID_CONSTANT)
            : null;
    }
}
