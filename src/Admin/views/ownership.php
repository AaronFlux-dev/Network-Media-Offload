<?php
/**
 * Network screen: "This install" (Phase 8). Included by network-settings.php.
 *
 * @var array<string, mixed> $ownership see OwnershipController::viewData()
 */

use NetworkMediaOffload\Services\BucketOwnership;

if (! defined('ABSPATH')) {
    exit;
}

$nmoStateLabels = [
    BucketOwnership::CURRENT => __('Owned by this install, up to date', 'network-media-offload'),
    BucketOwnership::BEHIND => __('This database is older than the bucket', 'network-media-offload'),
    BucketOwnership::CONFLICT => __('Owned by another install', 'network-media-offload'),
    BucketOwnership::UNREACHABLE => __('Could not be reached', 'network-media-offload'),
    BucketOwnership::COPY => __('Read only (this is a copy)', 'network-media-offload'),
    BucketOwnership::UNCLAIMED => __('Not claimed yet', 'network-media-offload'),
];
?>
<div class="nmo-ownership" id="nmo-ownership">
    <h2><?php esc_html_e('This install', 'network-media-offload'); ?></h2>

    <?php if ($ownership['message'] !== null) : ?>
        <div class="notice <?php echo $ownership['message']['error'] ? 'notice-error' : 'notice-success'; ?> inline">
            <p><?php echo esc_html($ownership['message']['text']); ?></p>
        </div>
    <?php endif; ?>

    <p>
        <?php
        printf(
            /* translators: 1: short install ID, 2: domain and server name */
            esc_html__('Install ID: %1$s, on %2$s.', 'network-media-offload'),
            '<code id="nmo-install-id">' . esc_html($ownership['installShortId']) . '</code>',
            esc_html($ownership['label'])
        );
        ?>
    </p>
    <p class="description">
        <?php esc_html_e('Only one install, the live site, may change this network\'s buckets. A copy of its database (a staging site, a local copy, a backup restored on another server) gets a different install ID from its own server\'s settings, shows media from the buckets, and never changes them.', 'network-media-offload'); ?>
    </p>

    <?php if (! $ownership['installIdSet']) : ?>
        <p class="description" id="nmo-install-id-hint">
            <?php
            printf(
                /* translators: %s: a line of PHP to add to wp-config.php */
                esc_html__('Recommended on the live site: add %s to its wp-config.php. It keeps the install ID apart from a staging server with an identical setup. Adding it changes this ID once, so afterwards use "Make this the live install" here, once.', 'network-media-offload'),
                '<code>define(\'' . esc_html($ownership['installIdConstant']) . '\', \'live\');</code>'
            );
            ?>
        </p>
    <?php endif; ?>

    <?php if ($ownership['install'] === BucketOwnership::UNCLAIMED) : ?>
        <div class="notice notice-warning inline">
            <p><?php esc_html_e('No install has claimed these buckets yet, so nothing is uploaded or deleted. Claim them on the live site only, never on staging or a local copy.', 'network-media-offload'); ?></p>
        </div>
        <form method="post" action="<?php echo esc_url($ownership['actionUrl']); ?>" class="nmo-ownership-form" id="nmo-claim-form"
            data-confirm="<?php echo esc_attr(sprintf(
                /* translators: 1: domain and server, 2: bucket names */
                __("Claim these buckets for %1\$s?\n\nBuckets: %2\$s\n\nDo this only on the live site. A staging site or local copy that claims them blocks the live site from changing them.", 'network-media-offload'),
                $ownership['label'],
                implode(', ', array_column($ownership['buckets'], 'name'))
            )); ?>">
            <?php wp_nonce_field($ownership['nonceAction']); ?>
            <input type="hidden" name="operation" value="claim">
            <?php submit_button(__('Claim these buckets for this install', 'network-media-offload'), 'primary', 'nmo-claim', false); ?>
        </form>
    <?php endif; ?>

    <?php if ($ownership['install'] === BucketOwnership::COPY || $ownership['hasConflict']) : ?>
        <div class="notice notice-warning inline">
            <p>
                <?php if ($ownership['install'] === BucketOwnership::COPY) : ?>
                    <?php
                    printf(
                        /* translators: %s: the owner's short install ID */
                        esc_html__('This is a copy of the live database. The buckets belong to install %s, so nothing here changes them, and these settings are read only.', 'network-media-offload'),
                        '<code>' . esc_html($ownership['ownerShortId']) . '</code>'
                    );
                    ?>
                <?php else : ?>
                    <?php esc_html_e('Another install has taken over at least one of these buckets, so this one changes nothing in it.', 'network-media-offload'); ?>
                <?php endif; ?>
            </p>
            <p><?php esc_html_e('If this is now the live site (it moved to a new server or host), make it the live install. The other install then stops changing the buckets.', 'network-media-offload'); ?></p>
        </div>
        <form method="post" action="<?php echo esc_url($ownership['actionUrl']); ?>" class="nmo-ownership-form" id="nmo-take-over-form"
            data-confirm="<?php echo esc_attr(__('Make this the live install? Do this only on the site that is now live.', 'network-media-offload')); ?>">
            <?php wp_nonce_field($ownership['nonceAction']); ?>
            <input type="hidden" name="operation" value="take_over">
            <?php if ($ownership['recentOtherLabel'] !== null) : ?>
                <p>
                    <label for="nmo-confirm-domain">
                        <?php
                        printf(
                            /* translators: 1: the other install's domain and server, 2: time, 3: this network's domain */
                            esc_html__('%1$s wrote to these buckets at %2$s UTC, so it is probably still running. Type %3$s to confirm:', 'network-media-offload'),
                            esc_html($ownership['recentOtherLabel']),
                            esc_html((string) $ownership['recentOtherWrittenAt']),
                            '<code>' . esc_html($ownership['networkDomain']) . '</code>'
                        );
                        ?>
                    </label>
                    <input type="text" id="nmo-confirm-domain" name="confirm_domain" class="regular-text" autocomplete="off">
                </p>
            <?php endif; ?>
            <?php submit_button(__('Make this the live install', 'network-media-offload'), 'secondary', 'nmo-take-over', false); ?>
        </form>
    <?php endif; ?>

    <?php if ($ownership['install'] === BucketOwnership::OWNER && $ownership['buckets'] !== []) : ?>
        <table class="widefat nmo-ownership-table">
            <thead>
                <tr>
                    <th><?php esc_html_e('Bucket', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('State', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('Action', 'network-media-offload'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ownership['buckets'] as $bucket) : ?>
                    <tr data-bucket="<?php echo esc_attr($bucket['name']); ?>" data-state="<?php echo esc_attr($bucket['state']); ?>">
                        <td><?php echo esc_html($bucket['name']); ?></td>
                        <td>
                            <?php echo esc_html($nmoStateLabels[$bucket['state']] ?? $bucket['state']); ?>
                            <?php if ($bucket['state'] === BucketOwnership::CONFLICT && $bucket['conflictLabel'] !== null) : ?>
                                (<?php echo esc_html($bucket['conflictLabel']); ?>)
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($bucket['state'] === BucketOwnership::BEHIND) : ?>
                                <?php if ($bucket['canMarkCurrent']) : ?>
                                    <form method="post" action="<?php echo esc_url($ownership['actionUrl']); ?>" class="nmo-ownership-form"
                                        data-confirm="<?php echo esc_attr(__('The audit has finished. Mark this database as current for this bucket? Deletes, backups and restores resume.', 'network-media-offload')); ?>">
                                        <?php wp_nonce_field($ownership['nonceAction']); ?>
                                        <input type="hidden" name="operation" value="mark_current">
                                        <input type="hidden" name="bucket" value="<?php echo esc_attr($bucket['name']); ?>">
                                        <button type="submit" class="button button-small nmo-mark-current"><?php esc_html_e('Mark this database as current', 'network-media-offload'); ?></button>
                                    </form>
                                <?php else : ?>
                                    <?php esc_html_e('Run "Audit all sites using this bucket" below. When it has finished without failures, this database can be marked as current.', 'network-media-offload'); ?>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
