<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Table names for the plugin's global (network-wide) tables.
 *
 * These use $wpdb->base_prefix, not $wpdb->prefix: every table here
 * stores blog_id as a column and exists exactly once for the whole
 * network, not once per site.
 */
final class Tables
{
    public static function networkSettings(): string
    {
        return self::prefix() . 'network_media_network_settings';
    }

    public static function siteSettings(): string
    {
        return self::prefix() . 'network_media_site_settings';
    }

    public static function objects(): string
    {
        return self::prefix() . 'network_media_objects';
    }

    public static function objectFiles(): string
    {
        return self::prefix() . 'network_media_object_files';
    }

    public static function jobs(): string
    {
        return self::prefix() . 'network_media_jobs';
    }

    public static function backupRuns(): string
    {
        return self::prefix() . 'network_media_backup_runs';
    }

    public static function bucketState(): string
    {
        return self::prefix() . 'network_media_bucket_state';
    }

    private static function prefix(): string
    {
        global $wpdb;

        return $wpdb->base_prefix;
    }
}
