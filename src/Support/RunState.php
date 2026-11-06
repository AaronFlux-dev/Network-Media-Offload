<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where a running batch, audit, restore or backup keeps its progress
 * between requests: a network option with its own expiry, read and
 * written like a site transient.
 *
 * Not a transient, because with a persistent object cache (Redis on
 * most managed hosts) a transient lives only in that cache, and many
 * plugins flush the whole cache (a page-cache purge, reordering posts,
 * saving redirects). Every flush used to lose the progress mid-run: the
 * popup then reported "No audit is currently running" and failed, and a
 * restore lost track of how far it had got. Options are cached too, but
 * are read back from the database after a flush.
 */
final class RunState
{
    public const OPTION_PREFIX = 'network_media_offload_run_';
    private const PLUGIN_PREFIX = 'network_media_offload_';

    /**
     * @return mixed false when missing or expired, like get_site_transient()
     */
    public static function get(string $key): mixed
    {
        $stored = get_network_option(null, self::option($key), false);

        if (! is_array($stored) || ! array_key_exists('value', $stored)) {
            return false;
        }

        if ((int) ($stored['expires'] ?? 0) < time()) {
            self::delete($key);

            return false;
        }

        return $stored['value'];
    }

    public static function set(string $key, mixed $value, int $ttlSeconds): void
    {
        update_network_option(null, self::option($key), ['value' => $value, 'expires' => time() + $ttlSeconds]);
    }

    public static function delete(string $key): void
    {
        delete_network_option(null, self::option($key));
    }

    private static function option(string $key): string
    {
        return self::OPTION_PREFIX . (str_starts_with($key, self::PLUGIN_PREFIX) ? substr($key, strlen(self::PLUGIN_PREFIX)) : $key);
    }
}
