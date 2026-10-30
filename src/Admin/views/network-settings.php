<?php
/**
 * Network Admin -> Settings -> Network Media Offload.
 *
 * @var \NetworkMediaOffload\Persistence\NetworkSettings $settings
 * @var array<int, \NetworkMediaOffload\Persistence\SiteSettings> $siteSettings
 * @var string $pageSlug
 * @var string $saveNonceAction
 * @var string $testNonce
 * @var string $sharedPreview
 * @var string $dedicatedPreview
 * @var string $accessKeyMasked
 * @var string $secretKeyMasked
 * @var array<int, \NetworkMediaOffload\Persistence\BackupRun> $restorableRuns
 * @var array<int, string> $restorableBuckets
 * @var array<int, string> $auditableBuckets
 * @var bool $justUpdated
 * @var string|null $backupCheckError
 * @var array<string, mixed> $ownership
 * @var bool $settingsReadOnly
 * @var array<int, string> $domainWarnings
 */

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap nmo-settings">
    <h1><?php esc_html_e('Network Media Offload', 'network-media-offload'); ?></h1>
    <p><?php esc_html_e('Pushes Media Library files on every site in this network to DigitalOcean Spaces.', 'network-media-offload'); ?></p>

    <?php if ($justUpdated) : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e('Settings saved.', 'network-media-offload'); ?></p>
        </div>
    <?php endif; ?>

    <?php if ($backupCheckError !== null) : ?>
        <div class="notice notice-error">
            <p>
                <?php echo esc_html($backupCheckError); ?>
            </p>
        </div>
    <?php endif; ?>

    <?php foreach ($domainWarnings as $domainWarning) : ?>
        <div class="notice notice-warning">
            <p><?php echo esc_html($domainWarning); ?></p>
        </div>
    <?php endforeach; ?>

    <?php require __DIR__ . '/ownership.php'; ?>

    <form method="post" action="<?php echo esc_url(network_admin_url('edit.php?action=' . $pageSlug)); ?>" id="nmo-settings-form">
        <input type="hidden" name="action" value="<?php echo esc_attr($pageSlug); ?>">
        <?php wp_nonce_field($saveNonceAction); ?>
        <fieldset class="nmo-settings-fields" <?php disabled($settingsReadOnly); ?>>

        <h2><?php esc_html_e('DigitalOcean Spaces connection', 'network-media-offload'); ?></h2>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="nmo-region"><?php esc_html_e('Region', 'network-media-offload'); ?></label></th>
                <td>
                    <input type="text" id="nmo-region" name="region" class="regular-text"
                        value="<?php echo esc_attr($settings->region); ?>" placeholder="nyc3">
                    <p class="description"><?php esc_html_e('The short region code shown next to your Space in the DigitalOcean dashboard, e.g. "nyc3" or "sfo3".', 'network-media-offload'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="nmo-access-key"><?php esc_html_e('Access key', 'network-media-offload'); ?></label></th>
                <td>
                    <?php if ($accessKeyMasked !== '') : ?>
                        <span class="nmo-masked-value" id="nmo-access-key-masked"><?php echo esc_html($accessKeyMasked); ?></span>
                        <button type="button" class="button nmo-replace-secret" data-target="nmo-access-key-field"><?php esc_html_e('Replace', 'network-media-offload'); ?></button>
                        <span class="nmo-secret-field" id="nmo-access-key-field" hidden>
                            <input type="text" name="access_key" class="regular-text" autocomplete="off" value="">
                        </span>
                    <?php else : ?>
                        <input type="text" id="nmo-access-key" name="access_key" class="regular-text" autocomplete="off" value="">
                    <?php endif; ?>
                    <p class="description"><?php esc_html_e('Generated from "API > Spaces Keys" in your DigitalOcean dashboard.', 'network-media-offload'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="nmo-secret-key"><?php esc_html_e('Secret key', 'network-media-offload'); ?></label></th>
                <td>
                    <?php if ($secretKeyMasked !== '') : ?>
                        <span class="nmo-masked-value" id="nmo-secret-key-masked"><?php echo esc_html($secretKeyMasked); ?></span>
                        <button type="button" class="button nmo-replace-secret" data-target="nmo-secret-key-field"><?php esc_html_e('Replace', 'network-media-offload'); ?></button>
                        <span class="nmo-secret-field" id="nmo-secret-key-field" hidden>
                            <input type="password" name="secret_key" class="regular-text" autocomplete="off" value="">
                        </span>
                    <?php else : ?>
                        <input type="password" id="nmo-secret-key" name="secret_key" class="regular-text" autocomplete="off" value="">
                    <?php endif; ?>
                    <p class="description"><?php esc_html_e('Shown once when the access key is generated. Stored encrypted; you will only ever see a masked value here again.', 'network-media-offload'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Test Connection', 'network-media-offload'); ?></th>
                <td>
                    <button type="button" class="button button-secondary" id="nmo-test-connection">
                        <?php esc_html_e('Test Connection', 'network-media-offload'); ?>
                    </button>
                    <span id="nmo-test-connection-result" role="status"></span>
                    <p class="description"><?php esc_html_e('Checks that these credentials can actually reach the bucket named below — tests whatever is currently in this form, whether or not it has been saved yet.', 'network-media-offload'); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e('Where files go', 'network-media-offload'); ?></h2>

        <fieldset class="nmo-mode-cards">
            <legend class="screen-reader-text"><?php esc_html_e('Bucket mode', 'network-media-offload'); ?></legend>

            <label class="nmo-mode-card">
                <input type="radio" name="bucket_mode" value="shared" data-mode-radio
                    <?php checked($settings->bucketMode, 'shared'); ?>>
                <strong><?php esc_html_e('Shared bucket', 'network-media-offload'); ?></strong>
                <p><?php esc_html_e('Every site in the network stores its files in one DigitalOcean Space, each under its own folder.', 'network-media-offload'); ?></p>
                <code class="nmo-example-path"><?php echo esc_html($sharedPreview); ?></code>
            </label>

            <label class="nmo-mode-card">
                <input type="radio" name="bucket_mode" value="dedicated" data-mode-radio
                    <?php checked($settings->bucketMode, 'dedicated'); ?>>
                <strong><?php esc_html_e('Dedicated bucket per site', 'network-media-offload'); ?></strong>
                <p><?php esc_html_e('Each site gets its own separate DigitalOcean Space, using the same account and credentials.', 'network-media-offload'); ?></p>
                <code class="nmo-example-path"><?php echo esc_html($dedicatedPreview); ?></code>
            </label>
        </fieldset>

        <p class="description nmo-mode-warning">
            <?php esc_html_e('Changing bucket mode or a bucket name does not move any files that are already offloaded. It only affects new pushes from now on.', 'network-media-offload'); ?>
        </p>

        <div class="nmo-mode-panel" data-mode-panel="shared">
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="nmo-shared-bucket"><?php esc_html_e('Bucket name', 'network-media-offload'); ?></label></th>
                    <td>
                        <input type="text" id="nmo-shared-bucket" name="shared_bucket_name" class="regular-text"
                            value="<?php echo esc_attr($settings->sharedBucketName); ?>">
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="nmo-shared-domain"><?php esc_html_e('Delivery domain', 'network-media-offload'); ?></label></th>
                    <td>
                        <input type="text" id="nmo-shared-domain" name="shared_delivery_domain" class="regular-text"
                            value="<?php echo esc_attr((string) $settings->sharedDeliveryDomain); ?>"
                            placeholder="<?php esc_attr_e('Leave blank to use the DigitalOcean-provided domain', 'network-media-offload'); ?>">
                        <p class="description"><?php esc_html_e('This is the web address used to serve your files. By default it is the one DigitalOcean gives your bucket. You can switch to a custom domain later without affecting any files already pushed to the bucket.', 'network-media-offload'); ?></p>
                        <p class="description"><?php esc_html_e('Example file URL:', 'network-media-offload'); ?> <code id="nmo-shared-url-preview"></code></p>
                    </td>
                </tr>
            </table>
        </div>

        <div class="nmo-mode-panel" data-mode-panel="dedicated">
            <table class="widefat nmo-dedicated-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Site', 'network-media-offload'); ?></th>
                        <th><?php esc_html_e('Bucket name', 'network-media-offload'); ?></th>
                        <th><?php esc_html_e('Delivery domain', 'network-media-offload'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($siteSettings as $blogId => $site) : ?>
                        <tr>
                            <td><?php echo esc_html(get_blog_details($blogId)?->blogname ?? ('#' . $blogId)); ?></td>
                            <td>
                                <input type="text" name="dedicated_bucket[<?php echo esc_attr((string) $blogId); ?>]"
                                    class="regular-text" value="<?php echo esc_attr($site->dedicatedBucketName); ?>">
                            </td>
                            <td>
                                <input type="text" name="dedicated_delivery_domain[<?php echo esc_attr((string) $blogId); ?>]"
                                    class="regular-text" value="<?php echo esc_attr((string) $site->dedicatedDeliveryDomain); ?>"
                                    placeholder="<?php esc_attr_e('Use the DigitalOcean-provided domain', 'network-media-offload'); ?>">
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($siteSettings === []) : ?>
                        <tr><td colspan="3"><?php esc_html_e('No sites found on this network yet.', 'network-media-offload'); ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <p class="description"><?php esc_html_e('A blank bucket name means offloading stays off for that site until one is set here.', 'network-media-offload'); ?></p>
        </div>

        <h2><?php esc_html_e('When a media file is deleted in WordPress', 'network-media-offload'); ?></h2>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Also delete from the bucket', 'network-media-offload'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" id="nmo-delete-on-delete" name="delete_remote_on_attachment_delete" value="1"
                            data-was-enabled="<?php echo esc_attr($settings->deleteRemoteOnAttachmentDelete ? '1' : '0'); ?>"
                            <?php checked($settings->deleteRemoteOnAttachmentDelete); ?>>
                        <?php esc_html_e('Also delete it from the bucket.', 'network-media-offload'); ?>
                    </label>
                    <input type="hidden" name="delete_remote_on_attachment_delete_confirmed" id="nmo-delete-on-delete-confirmed" value="0">
                    <p class="description">
                        <?php esc_html_e('Off (default): deleted files\' bucket copies stick around with no built-in cleanup tool in this version of the plugin.', 'network-media-offload'); ?>
                        <?php esc_html_e('On: deleting a file in WordPress permanently deletes it from the bucket too, network-wide, with no undo.', 'network-media-offload'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e('Backup', 'network-media-offload'); ?></h2>
        <p class="description nmo-section-intro">
            <?php esc_html_e('Keeps a second copy of every offloaded file in a separate bucket, so the bucket can be put back to an earlier day the same way a site backup can. New files are copied to the backup bucket. A file that is replaced or deleted stays in the live bucket until the next backup has archived it, and only then is removed. Nothing leaves the live bucket without a backup copy.', 'network-media-offload'); ?>
        </p>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="nmo-backup-bucket"><?php esc_html_e('Backup bucket name', 'network-media-offload'); ?></label></th>
                <td>
                    <input type="text" id="nmo-backup-bucket" name="backup_bucket_name" class="regular-text"
                        value="<?php echo esc_attr($settings->backupBucketName); ?>">
                    <p class="description"><?php esc_html_e('A separate, empty DigitalOcean Space used only for backups. It must be in the same region as your other buckets: DigitalOcean can only copy files between buckets in one region. Leave blank to turn backup off. Files from every site are kept in this one bucket, in a folder per source bucket. Test Connection checks it too.', 'network-media-offload'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="nmo-backup-retention"><?php esc_html_e('Keep archived files for', 'network-media-offload'); ?></label></th>
                <td>
                    <input type="number" id="nmo-backup-retention" name="backup_retention_days" class="small-text" min="1" step="1"
                        value="<?php echo esc_attr((string) $settings->backupRetentionDays); ?>">
                    <?php esc_html_e('days', 'network-media-offload'); ?>
                    <p class="description"><?php esc_html_e('How far back you can restore. Replaced and deleted files older than this are removed from the backup bucket.', 'network-media-offload'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="nmo-backup-hour"><?php esc_html_e('Run a backup every day at', 'network-media-offload'); ?></label></th>
                <td>
                    <select id="nmo-backup-hour" name="backup_scheduled_hour">
                        <option value="" <?php selected($settings->backupScheduledHour, null); ?>><?php esc_html_e('No schedule (back up manually)', 'network-media-offload'); ?></option>
                        <?php for ($hour = 0; $hour <= 23; $hour++) : ?>
                            <option value="<?php echo esc_attr((string) $hour); ?>" <?php selected($settings->backupScheduledHour, $hour); ?>>
                                <?php echo esc_html(sprintf('%02d:00', $hour)); ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                    <p class="description"><?php esc_html_e('In this network\'s timezone. With no schedule, backups only happen when you press "Back up now" below, and replaced or deleted files stay in the live bucket until you do.', 'network-media-offload'); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e('When this plugin is deleted', 'network-media-offload'); ?></h2>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Remove all plugin data', 'network-media-offload'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" id="nmo-remove-data-on-uninstall" name="remove_data_on_uninstall" value="1"
                            data-was-enabled="<?php echo esc_attr($settings->removeDataOnUninstall ? '1' : '0'); ?>"
                            <?php checked($settings->removeDataOnUninstall); ?>>
                        <?php esc_html_e('Remove all plugin data if this plugin is deleted.', 'network-media-offload'); ?>
                    </label>
                    <input type="hidden" name="remove_data_on_uninstall_confirmed" id="nmo-remove-data-on-uninstall-confirmed" value="0">
                    <p class="description">
                        <?php esc_html_e('Off (default): deleting this plugin through wp-admin leaves every setting and offload record in place, in case it is reinstalled later.', 'network-media-offload'); ?>
                        <?php esc_html_e('On: deleting the plugin permanently erases its settings and offload history network-wide.', 'network-media-offload'); ?>
                        <?php esc_html_e('Either way, nothing already in the bucket itself is ever touched by uninstalling — only this plugin\'s own local records.', 'network-media-offload'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Changes', 'network-media-offload')); ?>
        </fieldset>
    </form>

    <h2><?php esc_html_e('Queue', 'network-media-offload'); ?></h2>
    <p class="description">
        <?php esc_html_e('New uploads and retries wait for the next automatic check, which runs on whichever site\'s WordPress cron happens to fire next — on a quiet network, that can take a while. This runs it right now instead of waiting, and keeps going until the queue is empty or you stop it.', 'network-media-offload'); ?>
    </p>
    <button type="button" class="button button-secondary" id="nmo-process-queue-now">
        <?php esc_html_e('Process queue now', 'network-media-offload'); ?>
    </button>

    <?php if ($auditableBuckets !== []) : ?>
        <h2><?php esc_html_e('Audit all sites using a bucket', 'network-media-offload'); ?></h2>
        <p class="description">
            <?php esc_html_e('Runs "Audit this site" for every site with files in one bucket. Use it after files were deleted from the bucket outside WordPress (in the DigitalOcean dashboard, by a script, or with a leaked key), or after re-creating a lost bucket with the same name. Every file missing from the bucket is copied back from the backup bucket when it holds one; nothing in the bucket is ever overwritten. It keeps running in the background if you close this window.', 'network-media-offload'); ?>
        </p>
        <p>
            <label for="nmo-network-audit-bucket"><?php esc_html_e('Bucket:', 'network-media-offload'); ?></label>
            <select id="nmo-network-audit-bucket">
                <?php foreach ($auditableBuckets as $bucketName) : ?>
                    <option value="<?php echo esc_attr($bucketName); ?>"><?php echo esc_html($bucketName); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="button button-secondary" id="nmo-network-audit-start">
                <?php esc_html_e('Audit all sites using this bucket', 'network-media-offload'); ?>
            </button>
        </p>
    <?php endif; ?>

    <?php if ($settings->hasBackup()) : ?>
        <?php if ($settings->backupScheduledHour === null) : ?>
            <h2><?php esc_html_e('Back up now', 'network-media-offload'); ?></h2>
            <p class="description">
                <?php esc_html_e('No daily schedule is set, so backups only happen when you run one here. It keeps going until everything is backed up, even if you close this window.', 'network-media-offload'); ?>
            </p>
            <p class="nmo-backup-now">
                <input type="text" id="nmo-backup-name" class="regular-text" placeholder="<?php esc_attr_e('Name (optional)', 'network-media-offload'); ?>">
                <input type="text" id="nmo-backup-note" class="regular-text" placeholder="<?php esc_attr_e('Note (optional), e.g. "before redesign"', 'network-media-offload'); ?>">
                <button type="button" class="button button-secondary" id="nmo-backup-now">
                    <?php esc_html_e('Back up now', 'network-media-offload'); ?>
                </button>
            </p>
        <?php endif; ?>

        <h2><?php esc_html_e('Restore from backup', 'network-media-offload'); ?></h2>
        <p class="description nmo-section-intro">
            <?php esc_html_e('Puts one bucket back to how it was when a past backup finished. This restores the bucket only. To restore a whole site to that point, run this first, then restore your site\'s own database backup for the same time.', 'network-media-offload'); ?>
        </p>

        <?php if ($restorableRuns === [] || $restorableBuckets === []) : ?>
            <p><?php esc_html_e('There is nothing to restore yet. Restore points appear here once a backup has finished.', 'network-media-offload'); ?></p>
        <?php else : ?>
            <p>
                <label for="nmo-restore-bucket"><?php esc_html_e('Bucket to restore:', 'network-media-offload'); ?></label>
                <select id="nmo-restore-bucket">
                    <?php foreach ($restorableBuckets as $bucketName) : ?>
                        <option value="<?php echo esc_attr($bucketName); ?>"><?php echo esc_html($bucketName); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <table class="widefat striped nmo-restore-runs">
                <thead>
                    <tr>
                        <td class="check-column"></td>
                        <th><?php esc_html_e('Finished', 'network-media-offload'); ?></th>
                        <th><?php esc_html_e('Name', 'network-media-offload'); ?></th>
                        <th><?php esc_html_e('Note', 'network-media-offload'); ?></th>
                        <th><?php esc_html_e('Files', 'network-media-offload'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($restorableRuns as $run) : ?>
                        <tr>
                            <th scope="row" class="check-column">
                                <input type="radio" name="nmo_restore_run" value="<?php echo esc_attr((string) $run->id); ?>"
                                    data-restore-point="<?php echo esc_attr((string) $run->completedAt); ?>"
                                    id="nmo-restore-run-<?php echo esc_attr((string) $run->id); ?>">
                            </th>
                            <td><label for="nmo-restore-run-<?php echo esc_attr((string) $run->id); ?>"><?php echo esc_html((string) $run->completedAt); ?></label></td>
                            <td><?php echo esc_html($run->name); ?></td>
                            <td><?php echo esc_html((string) $run->note); ?></td>
                            <td>
                                <?php
                                echo esc_html(sprintf(
                                    /* translators: 1: new files copied, 2: removed files archived, 3: failed copies */
                                    __('%1$d new, %2$d archived, %3$d failed', 'network-media-offload'),
                                    $run->filesMirrored,
                                    $run->filesArchived,
                                    $run->filesFailed
                                ));
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p>
                <button type="button" class="button button-secondary" id="nmo-restore-start">
                    <?php esc_html_e('Restore this bucket…', 'network-media-offload'); ?>
                </button>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
