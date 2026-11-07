<?php
/**
 * Site Admin -> Network Media Offload.
 *
 * @var \NetworkMediaOffload\Persistence\NetworkSettings $networkSettings
 * @var \NetworkMediaOffload\Persistence\SiteSettings $siteSettings
 * @var array{local_only: int, queued: int, pushing: int, offloaded: int, failed: int, missing: int} $statusCounts
 * @var array<int, \NetworkMediaOffload\Persistence\MediaObject> $failed
 * @var array<int, \NetworkMediaOffload\Persistence\MediaObject> $missing
 * @var array<int, array{id: int, label: string, detail: string}> $retryCandidates
 * @var array{count: int, totalBytes: int} $preview
 * @var array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null $existingPushInProgress
 * @var array{total: int, offloaded: int, failed: int, remaining: int, done: bool}|null $retryInProgress
 * @var array{total: int, removed: int, failed: int, remaining: int, done: bool}|null $cleanupInProgress
 * @var array{total: int, audited: int, failed: int, remaining: int, done: bool}|null $auditInProgress
 * @var array{total: int, pulled: int, failed: int, remaining: int, done: bool}|null $pullInProgress
 * @var array{total: int, regenerated: int, failed: int, remaining: int, done: bool}|null $regenerateInProgress
 * @var int $cleanupCandidateCount
 * @var string $pageSlug
 * @var string $saveNonceAction
 * @var bool $justUpdated
 * @var bool $saveFailed
 */

use NetworkMediaOffload\Admin\PushAttachmentController;
use NetworkMediaOffload\Admin\SiteSettingsController;
use NetworkMediaOffload\Services\AttachmentAuditor;

if (! defined('ABSPATH')) {
    exit;
}

$bucketName = $networkSettings->bucketMode === 'dedicated'
    ? $siteSettings->dedicatedBucketName
    : $networkSettings->sharedBucketName;

$customDeliveryDomain = $networkSettings->bucketMode === 'dedicated'
    ? $siteSettings->dedicatedDeliveryDomain
    : $networkSettings->sharedDeliveryDomain;
?>
<div class="wrap nmo-site-settings">
    <h1><?php esc_html_e('Network Media Offload', 'network-media-offload'); ?></h1>

    <?php if ($justUpdated) : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e('Settings saved.', 'network-media-offload'); ?></p>
        </div>
    <?php endif; ?>

    <?php if ($saveFailed) : ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('The settings could not be saved: the database rejected the change, so the settings below are unchanged. Try again, and if it keeps failing, ask the network admin to check the PHP error log.', 'network-media-offload'); ?></p>
        </div>
    <?php endif; ?>

    <h2><?php esc_html_e('Where your files go', 'network-media-offload'); ?></h2>
    <p class="description">
        <?php if ($bucketName !== '') : ?>
            <?php
                printf(
                    /* translators: 1: bucket mode label, 2: bucket name */
                    esc_html__('%1$s: bucket "%2$s". Only the network admin can change this.', 'network-media-offload'),
                    $networkSettings->bucketMode === 'dedicated'
                        ? esc_html__('Dedicated bucket', 'network-media-offload')
                        : esc_html__('Shared bucket', 'network-media-offload'),
                    esc_html($bucketName)
                );
            ?>
        <?php else : ?>
            <?php esc_html_e('No bucket has been configured for this site yet — ask the network admin to set one up.', 'network-media-offload'); ?>
        <?php endif; ?>
    </p>
    <?php if ($bucketName !== '') : ?>
        <p class="description">
            <?php if ($customDeliveryDomain !== null && $customDeliveryDomain !== '') : ?>
                <?php
                    printf(
                        /* translators: %s: custom delivery domain */
                        esc_html__('Files are served from a custom domain: %s.', 'network-media-offload'),
                        esc_html($customDeliveryDomain)
                    );
                ?>
            <?php else : ?>
                <?php esc_html_e('Files are served from the default DigitalOcean-provided domain for this bucket.', 'network-media-offload'); ?>
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="network_media_offload_save_site_settings">
        <?php wp_nonce_field($saveNonceAction); ?>

        <h2><?php esc_html_e('Retention', 'network-media-offload'); ?></h2>
        <fieldset>
            <label>
                <input type="radio" name="retention_policy" value="keep_permanently" id="nmo-retention-keep"
                    <?php checked($siteSettings->retentionPolicy, 'keep_permanently'); ?>>
                <?php esc_html_e('Keep local files as a backup after pushing to the bucket', 'network-media-offload'); ?>
            </label><br>
            <label>
                <input type="radio" name="retention_policy" value="remove_after_verified" id="nmo-retention-remove"
                    data-was-remove="<?php echo esc_attr($siteSettings->retentionPolicy === 'remove_after_verified' ? '1' : '0'); ?>"
                    <?php checked($siteSettings->retentionPolicy, 'remove_after_verified'); ?>>
                <?php esc_html_e('Remove local files once they\'re confirmed safe in the bucket (saves server disk space)', 'network-media-offload'); ?>
            </label>
            <input type="hidden" name="retention_policy_confirmed" id="nmo-retention-confirmed" value="0">
        </fieldset>

        <h2><?php esc_html_e('Automatic offloading', 'network-media-offload'); ?></h2>
        <fieldset>
            <label>
                <input type="checkbox" name="enabled" value="1" <?php checked($siteSettings->enabled); ?>>
                <?php esc_html_e('Automatically push new uploads on this site', 'network-media-offload'); ?>
            </label>
            <p class="description"><?php esc_html_e('Turning this off does not affect files already offloaded — new uploads just won\'t be pushed automatically.', 'network-media-offload'); ?></p>
        </fieldset>

        <h2><?php esc_html_e('Serving', 'network-media-offload'); ?></h2>
        <fieldset>
            <label>
                <input type="checkbox" name="rewrite_embedded_upload_urls" value="1" <?php checked($siteSettings->rewriteEmbeddedUploadUrls); ?>>
                <?php esc_html_e('Rewrite embedded uploads links', 'network-media-offload'); ?>
            </label>
            <p class="description"><?php esc_html_e('Replace direct /wp-content/uploads/ links in rendered page content with verified bucket URLs after the local file has been removed.', 'network-media-offload'); ?></p>
            <p class="description"><?php esc_html_e('This only covers content WordPress renders. A direct visit to a raw uploads URL from somewhere this plugin never gets to rewrite — a link already sent in an old email, a bookmark, a hotlink — redirects to the bucket copy regardless of this setting, once the local file is gone.', 'network-media-offload'); ?></p>
        </fieldset>

        <?php submit_button(__('Save Changes', 'network-media-offload')); ?>
    </form>

    <h2><?php esc_html_e('Status', 'network-media-offload'); ?></h2>
    <ul class="nmo-status-summary">
        <li><?php esc_html_e('Local only', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['local_only']); ?></strong></li>
        <li><?php esc_html_e('Queued', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['queued']); ?></strong></li>
        <li><?php esc_html_e('Pushing', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['pushing']); ?></strong></li>
        <li><?php esc_html_e('Offloaded', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['offloaded']); ?></strong></li>
        <li><?php esc_html_e('Failed', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['failed']); ?></strong></li>
        <li><?php esc_html_e('Missing', 'network-media-offload'); ?>: <strong><?php echo esc_html((string) $statusCounts['missing']); ?></strong></li>
    </ul>

    <h2><?php esc_html_e('Push existing media', 'network-media-offload'); ?></h2>
    <p id="nmo-existing-push-summary">
        <?php if ($preview['count'] > 0) : ?>
            <?php
                printf(
                    /* translators: 1: number of files not yet offloaded, 2: human-readable size */
                    esc_html__('%1$d file(s) (%2$s) have not been pushed to the bucket yet.', 'network-media-offload'),
                    $preview['count'],
                    esc_html(size_format($preview['totalBytes']))
                );
            ?>
        <?php else : ?>
            <?php esc_html_e('Everything on this site has already been pushed to the bucket.', 'network-media-offload'); ?>
        <?php endif; ?>
        <a href="<?php echo esc_url(add_query_arg('recalculate', '1')); ?>"><?php esc_html_e('Recalculate', 'network-media-offload'); ?></a>
        <span class="description">— <?php esc_html_e('this count is cached for a few minutes for speed on large libraries.', 'network-media-offload'); ?></span>
    </p>
    <button type="button" class="button button-primary" id="nmo-start-existing-push"
        data-count="<?php echo esc_attr((string) $preview['count']); ?>"
        data-size="<?php echo esc_attr(size_format($preview['totalBytes'])); ?>"
        <?php disabled($preview['count'] === 0); ?>>
        <?php esc_html_e('Push existing media to bucket', 'network-media-offload'); ?>
    </button>

    <h2><?php esc_html_e('Local disk space', 'network-media-offload'); ?></h2>
    <p class="description">
        <?php
            if ($cleanupCandidateCount > 0) {
                printf(
                    /* translators: %d: number of offloaded files that still have a local copy */
                    esc_html__('%d file(s) are already safely offloaded but still have a local copy — for example, files pushed while "Keep local files as a backup" was selected.', 'network-media-offload'),
                    $cleanupCandidateCount
                );
            } else {
                esc_html_e('Nothing to clean up right now.', 'network-media-offload');
            }
        ?>
        <?php esc_html_e('Removing them here never touches the bucket copy.', 'network-media-offload'); ?>
        <?php if ($networkSettings->hasBackup()) : ?>
            <?php esc_html_e('Files not yet copied to the backup bucket keep their local copy until the next backup, so every file is always in two places.', 'network-media-offload'); ?>
        <?php endif; ?>
    </p>
    <button type="button" class="button" id="nmo-start-local-cleanup" <?php disabled($cleanupCandidateCount === 0); ?>>
        <?php esc_html_e('Free local disk space', 'network-media-offload'); ?>
    </button>

    <h2><?php esc_html_e('Reconciliation', 'network-media-offload'); ?></h2>
    <p class="description">
        <?php esc_html_e('These check (or repair) drift that can happen outside this plugin entirely — a file deleted directly from the bucket, or from this server, by something other than this plugin. The audit copies a file missing from the bucket back from the backup bucket when one is set up; beyond that, nothing is changed automatically except an out-of-date status, and anything that needs a real action gets its own button afterward.', 'network-media-offload'); ?>
    </p>
    <p>
        <button type="button" class="button" id="nmo-start-audit">
            <?php esc_html_e('Audit this site', 'network-media-offload'); ?>
        </button>
        <button type="button" class="button" id="nmo-start-pull">
            <?php esc_html_e('Pull media back to server', 'network-media-offload'); ?>
        </button>
        <button type="button" class="button" id="nmo-start-regenerate">
            <?php esc_html_e('Regenerate missing derivatives', 'network-media-offload'); ?>
        </button>
    </p>

    <?php if ($missing !== []) : ?>
        <h2><?php esc_html_e('Missing', 'network-media-offload'); ?></h2>
        <p class="description">
            <?php esc_html_e('Found by "Audit this site." Either a file is on neither this server, the bucket, nor the backup, or the bucket now holds a different file at its location, which is never overwritten without your confirmation. Every other file of these attachments is still served from the bucket. Running the audit again re-checks these.', 'network-media-offload'); ?>
        </p>
        <table class="widefat">
            <thead>
                <tr>
                    <th><?php esc_html_e('File', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('What the audit found', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('Action', 'network-media-offload'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($missing as $mediaObject) : ?>
                    <tr>
                        <td><?php echo esc_html(get_the_title($mediaObject->attachmentId) ?: ('#' . $mediaObject->attachmentId)); ?></td>
                        <td><?php echo esc_html((string) $mediaObject->lastErrorMessage); ?></td>
                        <td>
                            <?php if ($mediaObject->lastErrorCode === AttachmentAuditor::REASON_DIFFERENT_FILE) : ?>
                                <?php if ($networkSettings->hasBackup()) : ?>
                                    <a class="button button-small nmo-restore-from-backup-link"
                                        href="<?php echo esc_url(SiteSettingsController::buildRestoreFromBackupUrl($mediaObject->attachmentId)); ?>">
                                        <?php esc_html_e('Restore from backup', 'network-media-offload'); ?>
                                    </a>
                                <?php endif; ?>
                            <?php elseif (SiteSettingsController::canRemoveMissing($mediaObject)) : ?>
                                <a class="button button-small nmo-remove-missing-link"
                                    href="<?php echo esc_url(SiteSettingsController::buildRemoveMissingUrl($mediaObject->attachmentId)); ?>">
                                    <?php esc_html_e('Remove attachment', 'network-media-offload'); ?>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if ($failed !== []) : ?>
        <h2><?php esc_html_e('Needs attention', 'network-media-offload'); ?></h2>
        <table class="widefat">
            <thead>
                <tr>
                    <th><?php esc_html_e('File', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('Reason', 'network-media-offload'); ?></th>
                    <th><?php esc_html_e('Retry', 'network-media-offload'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($failed as $mediaObject) : ?>
                    <?php $isDeleted = $mediaObject->status === 'deleted_locally'; ?>
                    <tr>
                        <td>
                            <?php if ($isDeleted) : ?>
                                <?php
                                    printf(
                                        /* translators: %d: attachment ID */
                                        esc_html__('#%d (deleted)', 'network-media-offload'),
                                        $mediaObject->attachmentId
                                    );
                                ?>
                            <?php else : ?>
                                <?php echo esc_html(get_the_title($mediaObject->attachmentId) ?: ('#' . $mediaObject->attachmentId)); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html((string) $mediaObject->lastErrorMessage); ?></td>
                        <td>
                            <?php if ($isDeleted) : ?>
                                <a class="button button-small" href="<?php echo esc_url(SiteSettingsController::buildRetryDeleteUrl($mediaObject->id)); ?>">
                                    <?php esc_html_e('Retry delete', 'network-media-offload'); ?>
                                </a>
                            <?php else : ?>
                                <a class="button button-small" href="<?php echo esc_url(PushAttachmentController::buildPushUrl($mediaObject->attachmentId)); ?>">
                                    <?php esc_html_e('Retry', 'network-media-offload'); ?>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <button type="button" class="button" id="nmo-retry-all">
            <?php esc_html_e('Retry all', 'network-media-offload'); ?>
        </button>
    <?php endif; ?>
</div>
<script>
    window.networkMediaOffloadSiteData = <?php echo wp_json_encode([
        'existingPushInProgress' => $existingPushInProgress,
        'retryInProgress' => $retryInProgress,
        'retryCandidates' => $retryCandidates,
        'cleanupInProgress' => $cleanupInProgress,
        'auditInProgress' => $auditInProgress,
        'pullInProgress' => $pullInProgress,
        'regenerateInProgress' => $regenerateInProgress,
    ]); ?>;
</script>
