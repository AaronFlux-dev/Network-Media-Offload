<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

use NetworkMediaOffload\Support\Secrets;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads/writes the single network_media_network_settings row.
 * Encrypts access_key/secret_key on write, decrypts on read — callers
 * (the settings screen, the Test Connection service) never touch
 * Secrets directly.
 */
final class NetworkSettingsRepository
{
    use RepositoryWrites;

    public function get(): NetworkSettings
    {
        $row = $this->row();

        if ($row === null) {
            return new NetworkSettings();
        }

        return new NetworkSettings(
            region: (string) $row['region'],
            accessKey: $this->decryptOrEmpty((string) ($row['access_key'] ?? '')),
            secretKey: $this->decryptOrEmpty((string) ($row['secret_key'] ?? '')),
            bucketMode: (string) $row['bucket_mode'],
            sharedBucketName: (string) $row['shared_bucket_name'],
            sharedDeliveryDomain: $row['shared_delivery_domain'] !== null ? (string) $row['shared_delivery_domain'] : null,
            deleteRemoteOnAttachmentDelete: (bool) $row['delete_remote_on_attachment_delete'],
            removeDataOnUninstall: (bool) $row['remove_data_on_uninstall'],
            backupBucketName: (string) $row['backup_bucket_name'],
            backupRetentionDays: (int) $row['backup_retention_days'],
            backupScheduledHour: $row['backup_scheduled_hour'] !== null ? (int) $row['backup_scheduled_hour'] : null,
            updatedAt: $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            ownerFingerprint: (string) ($row['owner_fingerprint'] ?? '')
        );
    }

    /**
     * Separate from `save()` on purpose: the settings form never posts
     * ownership, so a settings save can't change it, and changing it
     * doesn't count as a settings save (`updated_at` is left alone).
     */
    public function saveOwnerFingerprint(string $fingerprint): void
    {
        $this->upsertOnUniqueKey(Tables::networkSettings(), ['singleton' => 1, 'owner_fingerprint' => $fingerprint], ['%d', '%s']);
    }

    /**
     * $newAccessKey/$newSecretKey are null when the admin left the
     * (masked) credential field untouched — meaning "keep whatever is
     * already stored," not "clear it." The stored ciphertext is kept
     * byte for byte rather than decrypted and re-encrypted: if it can't
     * be decrypted (for example the encryption key option was lost),
     * re-encrypting what `get()` returned would overwrite the real
     * credentials with empty ones (plan/07-OPEN-QUESTIONS.md #56, H1).
     *
     * Returns false if the database rejected the write.
     */
    public function save(
        string $region,
        ?string $newAccessKey,
        ?string $newSecretKey,
        string $bucketMode,
        string $sharedBucketName,
        ?string $sharedDeliveryDomain,
        bool $deleteRemoteOnAttachmentDelete,
        bool $removeDataOnUninstall,
        string $backupBucketName,
        int $backupRetentionDays,
        ?int $backupScheduledHour
    ): bool {
        $row = $this->row();

        $data = [
            'singleton' => 1,
            'provider' => 'digitalocean_spaces',
            'region' => $region,
            'access_key' => $newAccessKey !== null ? Secrets::encrypt($newAccessKey) : (string) ($row['access_key'] ?? ''),
            'secret_key' => $newSecretKey !== null ? Secrets::encrypt($newSecretKey) : (string) ($row['secret_key'] ?? ''),
            'bucket_mode' => $bucketMode,
            'shared_bucket_name' => $sharedBucketName,
            'shared_delivery_domain' => $sharedDeliveryDomain,
            'delete_remote_on_attachment_delete' => $deleteRemoteOnAttachmentDelete ? 1 : 0,
            'remove_data_on_uninstall' => $removeDataOnUninstall ? 1 : 0,
            'backup_bucket_name' => $backupBucketName,
            'backup_retention_days' => $backupRetentionDays,
            'backup_scheduled_hour' => $backupScheduledHour,
            'updated_at' => current_time('mysql'),
        ];

        $formats = ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s'];

        // `singleton` is always `1`, backed by a real `UNIQUE KEY`
        // (added in DB version 1.7.0), so a concurrent second save()
        // collides on that constraint and updates instead of creating
        // a second row — replacing the previous SELECT-then-insert-
        // or-update race. See plan/07-OPEN-QUESTIONS.md #38.
        return $this->upsertOnUniqueKey(Tables::networkSettings(), $data, $formats);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(): ?array
    {
        global $wpdb;

        return $wpdb->get_row('SELECT * FROM ' . Tables::networkSettings() . ' LIMIT 1', ARRAY_A);
    }

    private function decryptOrEmpty(string $encrypted): string
    {
        if ($encrypted === '' || ! Secrets::isAvailable()) {
            return '';
        }

        return Secrets::decrypt($encrypted) ?? '';
    }
}
