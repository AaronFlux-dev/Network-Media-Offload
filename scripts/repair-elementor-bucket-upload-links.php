<?php

use NetworkMediaOffload\Persistence\Tables;
use NetworkMediaOffload\Storage\DeliveryUrl;

if (! defined('ABSPATH')) {
    fwrite(STDERR, "Run this through WP-CLI: wp eval-file scripts/repair-elementor-bucket-upload-links.php\n");
    exit(1);
}

if (! defined('WP_CLI') || ! WP_CLI) {
    wp_die('Run this script through WP-CLI.');
}

if (! class_exists(Tables::class)) {
    WP_CLI::error('Network Media Offload classes are not loaded. Make sure the plugin is active.');
}

$scriptArgs = isset($args) && is_array($args) ? $args : [];
$options = [
    'execute' => false,
    'blog-id' => null,
    'post-id' => null,
];

foreach ($scriptArgs as $arg) {
    if ($arg === '--execute' || $arg === 'execute') {
        $options['execute'] = true;
        continue;
    }

    foreach (['blog-id', 'post-id'] as $key) {
        foreach (['--' . $key . '=', $key . '='] as $prefix) {
            if (str_starts_with($arg, $prefix)) {
                $options[$key] = substr($arg, strlen($prefix));
                continue 3;
            }
        }
    }

    WP_CLI::error("Unknown argument: {$arg}");
}

$blogId = $options['blog-id'] !== null ? (int) $options['blog-id'] : get_current_blog_id();
$postId = $options['post-id'] !== null ? (int) $options['post-id'] : null;
$switched = false;

if (is_multisite() && get_current_blog_id() !== $blogId) {
    switch_to_blog($blogId);
    $switched = true;
}

try {
    global $wpdb;

    $uploadPath = wp_parse_url(wp_get_upload_dir()['baseurl'], PHP_URL_PATH);
    $uploadsBase = trailingslashit($uploadPath !== null && $uploadPath !== false ? $uploadPath : '/wp-content/uploads');

    $fileRows = $wpdb->get_results($wpdb->prepare(
        'SELECT f.relative_local_path, f.object_key, f.bucket_name, f.delivery_domain
         FROM ' . Tables::objectFiles() . ' f
         JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id AND o.current_revision = f.revision
         WHERE o.blog_id = %d
           AND o.status = 'offloaded'
           AND f.status = 'verified'",
        $blogId
    ), ARRAY_A);

    $networkSettings = (new NetworkMediaOffload\Persistence\NetworkSettingsRepository())->get();
    $replacements = [];

    foreach ($fileRows as $row) {
        $relativeLocalPath = ltrim(str_replace('\\', '/', (string) $row['relative_local_path']), '/');
        $localUrl = $uploadsBase . $relativeLocalPath;
        $deliveryDomain = $row['delivery_domain'] !== null ? (string) $row['delivery_domain'] : null;
        $remoteUrls = [
            DeliveryUrl::build((string) $row['bucket_name'], $networkSettings->region, $deliveryDomain, (string) $row['object_key']),
        ];

        if ($deliveryDomain !== null && $deliveryDomain !== '') {
            $remoteUrls[] = DeliveryUrl::build((string) $row['bucket_name'], $networkSettings->region, null, (string) $row['object_key']);
        }

        foreach (array_unique($remoteUrls) as $remoteUrl) {
            $replacements[$remoteUrl] = $localUrl;
            $replacements[str_replace('/', '\/', $remoteUrl)] = str_replace('/', '\/', $localUrl);
        }
    }

    if ($replacements === []) {
        WP_CLI::warning("No verified offloaded files found for blog {$blogId}.");
        return;
    }

    $metaSql = "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s";
    $metaArgs = ['_elementor_data'];

    if ($postId !== null) {
        $metaSql .= ' AND post_id = %d';
        $metaArgs[] = $postId;
    }

    $metaRows = $wpdb->get_results($wpdb->prepare($metaSql, ...$metaArgs), ARRAY_A);
    $changedPosts = 0;
    $changedUrls = 0;

    foreach ($metaRows as $row) {
        $original = (string) $row['meta_value'];
        $updated = strtr($original, $replacements);

        if ($updated === $original) {
            continue;
        }

        $postChangedUrls = 0;

        foreach ($replacements as $remoteUrl => $localUrl) {
            $postChangedUrls += substr_count($original, $remoteUrl);
        }

        $changedPosts++;
        $changedUrls += $postChangedUrls;

        if (! $options['execute']) {
            WP_CLI::log("Would repair post {$row['post_id']} ({$postChangedUrls} URL occurrence(s)).");
            continue;
        }

        $updatedRow = $wpdb->update(
            $wpdb->postmeta,
            ['meta_value' => $updated],
            [
                'post_id' => (int) $row['post_id'],
                'meta_key' => '_elementor_data',
            ],
            ['%s'],
            ['%d', '%s']
        );

        if ($updatedRow === false) {
            WP_CLI::error("Failed to update Elementor data for post {$row['post_id']}.");
        }

        clean_post_cache((int) $row['post_id']);
        WP_CLI::log("Repaired post {$row['post_id']} ({$postChangedUrls} URL occurrence(s)).");
    }

    if ($changedPosts === 0) {
        WP_CLI::success('No Elementor bucket URLs needed repair.');
        return;
    }

    if (! $options['execute']) {
        WP_CLI::warning("Dry run only. {$changedPosts} post(s), {$changedUrls} URL occurrence(s) would be repaired. Re-run with --execute to update _elementor_data.");
        return;
    }

    WP_CLI::success("Repaired {$changedPosts} post(s), {$changedUrls} URL occurrence(s).");
} finally {
    if ($switched) {
        restore_current_blog();
    }
}
