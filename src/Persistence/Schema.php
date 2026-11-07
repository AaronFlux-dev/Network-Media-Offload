<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

use NetworkMediaOffload\Support\AttachmentFiles;
use NetworkMediaOffload\Support\OffloadLocationMeta;
use NetworkMediaOffload\Support\Secrets;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Creates and upgrades the plugin's database tables.
 */
final class Schema
{
    // 1.9.1: network_media_backup_runs.status widened to VARCHAR(30) —
    // 'completed_with_errors' (21 characters) was being silently
    // truncated, found by tests/Integration/backup-restore-e2e.php.
    // 1.9.2: network_media_backup_runs.backup_bucket_name — a run's
    // archive copies are in the backup bucket it ran against, so only
    // runs made with the current backup bucket are offered for restore.
    // See plan/12-STAGING-AND-DISASTER-RECOVERY.md A5.
    // 1.10.0: network_media_network_settings.owner_fingerprint and the
    // network_media_bucket_state table — Phase 8, only the owning install
    // changes a bucket. See plan/12-STAGING-AND-DISASTER-RECOVERY.md B2.
    public const DB_VERSION = '1.10.0';
    // Public: uninstall.php needs this to clean up the option when the
    // network admin has opted in to removing all plugin data.
    public const DB_VERSION_OPTION = 'network_media_offload_db_version';

    public static function migrate(): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        self::dedupeNetworkSettingsRows();

        dbDelta(self::networkSettingsSql($charset_collate));
        dbDelta(self::siteSettingsSql($charset_collate));
        dbDelta(self::objectsSql($charset_collate));
        dbDelta(self::objectFilesSql($charset_collate));
        dbDelta(self::jobsSql($charset_collate));
        dbDelta(self::backupRunsSql($charset_collate));
        dbDelta(self::bucketStateSql($charset_collate));

        self::backfillBucketNamesForExistingFiles();
        self::migrateCredentialsFromSodiumToOpenssl();
        self::backfillOffloadLocationPostmeta();
        self::backfillHasLocalCopy();
        self::backfillBackupRunBuckets();

        update_network_option(null, self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Runs from before 1.9.2 don't record their backup bucket. They were
     * made with the bucket configured now, unless it has been changed
     * since, which can't be known; this assumes it hasn't. A run wrongly
     * attributed this way is only offered if its archive copies are
     * still where a restore would look, and a restore never deletes a
     * file without archiving it first.
     */
    private static function backfillBackupRunBuckets(): void
    {
        global $wpdb;

        $backupBucket = (new NetworkSettingsRepository())->get()->backupBucketName;

        if ($backupBucket === '') {
            return;
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . Tables::backupRuns() . " SET backup_bucket_name = %s WHERE backup_bucket_name = ''",
            $backupBucket
        ));
    }

    /**
     * One-time cleanup ahead of the 1.7.0 migration adding a real
     * `UNIQUE KEY singleton` to `network_media_network_settings` (see
     * plan/07-OPEN-QUESTIONS.md #38 — this table previously had no
     * uniqueness constraint at all, and `NetworkSettingsRepository::save()`
     * was a non-atomic look-then-insert-or-update, so two near-
     * simultaneous first-time saves could each create their own row).
     * Must run before `dbDelta()` adds that constraint, or the
     * `ALTER TABLE` fails outright if more than one row already exists.
     * Keeps the most recently updated row (the one a real admin would
     * expect their latest save to have won) and discards the rest —
     * a no-op for the overwhelmingly common case of exactly one row.
     */
    private static function dedupeNetworkSettingsRows(): void
    {
        global $wpdb;

        $table = Tables::networkSettings();

        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") === null) {
            return; // First-ever install: table doesn't exist yet, nothing to dedupe.
        }

        $ids = $wpdb->get_col("SELECT id FROM {$table} ORDER BY updated_at DESC, id DESC");

        if (count($ids) <= 1) {
            return;
        }

        array_shift($ids); // Keep the newest row; delete the rest.
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})", ...$ids));
    }

    /**
     * One-time backfill for the WordPress-side recovery marker added
     * in 1.5.0 (see plan/07-OPEN-QUESTIONS.md #34): unlike the S3
     * object metadata added alongside it, this one is cheap to backfill
     * — it's a read from our own tables plus a postmeta write, not a
     * re-upload of every historical file — so every already-offloaded
     * attachment gets it too, not just future pushes. Only ever fills
     * in a missing marker; never overwrites one a normal push already
     * set correctly.
     */
    private static function backfillOffloadLocationPostmeta(): void
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            'SELECT o.blog_id, o.attachment_id, f.object_key, f.bucket_name, f.delivery_domain
             FROM ' . Tables::objectFiles() . ' f
             JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id
             WHERE o.status = 'offloaded'
               AND f.revision = o.current_revision
               AND f.file_role = 'original'
               AND f.status = 'verified'",
            ARRAY_A
        );

        if ($rows === []) {
            return;
        }

        $rowsByBlog = [];

        foreach ($rows as $row) {
            $rowsByBlog[(int) $row['blog_id']][] = $row;
        }

        foreach ($rowsByBlog as $blogId => $blogRows) {
            switch_to_blog($blogId);

            try {
                foreach ($blogRows as $row) {
                    $attachmentId = (int) $row['attachment_id'];

                    if (OffloadLocationMeta::get($attachmentId) !== null) {
                        continue;
                    }

                    OffloadLocationMeta::set(
                        $attachmentId,
                        (string) $row['bucket_name'],
                        (string) $row['object_key'],
                        $row['delivery_domain'] !== null ? (string) $row['delivery_domain'] : null
                    );
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * One-time backfill for the `has_local_copy` column added in
     * 1.6.0 (see plan/07-OPEN-QUESTIONS.md #36): every already-
     * offloaded attachment needs a real, one-time `file_exists()`
     * check to know whether its local original is still there —
     * there's no other record of this to read from. After this,
     * the column is kept accurate going forward by
     * `PushAttachmentService` (push/cleanup time) and
     * `LocalCopyReconciler` (viewing the attachment individually),
     * never by re-scanning the filesystem on every page load.
     */
    private static function backfillHasLocalCopy(): void
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            'SELECT id, blog_id, attachment_id FROM ' . Tables::objects() . " WHERE status = 'offloaded' AND has_local_copy IS NULL",
            ARRAY_A
        );

        if ($rows === []) {
            return;
        }

        $rowsByBlog = [];

        foreach ($rows as $row) {
            $rowsByBlog[(int) $row['blog_id']][] = $row;
        }

        foreach ($rowsByBlog as $blogId => $blogRows) {
            switch_to_blog($blogId);

            try {
                foreach ($blogRows as $row) {
                    $hasLocalCopy = AttachmentFiles::originalExists((int) $row['attachment_id']);

                    $wpdb->update(
                        Tables::objects(),
                        ['has_local_copy' => $hasLocalCopy ? 1 : 0],
                        ['id' => (int) $row['id']],
                        ['%d'],
                        ['%d']
                    );
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * One-time migration for the sodium -> OpenSSL switch (see
     * plan/07-OPEN-QUESTIONS.md #29): access_key/secret_key were
     * previously encrypted with sodium_crypto_secretbox, using the
     * same stored key option Secrets:: still uses (same byte length,
     * so no new key was needed). Decrypts with the old scheme — only
     * possible if sodium is still present on this server — and
     * re-encrypts with the new one. A row that can't be decrypted with
     * the old scheme is left untouched, whether that's because it's
     * already been migrated or because it was already unreadable;
     * this must never make either case worse.
     */
    private static function migrateCredentialsFromSodiumToOpenssl(): void
    {
        if (! function_exists('sodium_crypto_secretbox_open')) {
            return;
        }

        global $wpdb;

        $row = $wpdb->get_row('SELECT id, access_key, secret_key FROM ' . Tables::networkSettings() . ' LIMIT 1', ARRAY_A);

        if ($row === null) {
            return;
        }

        $accessKey = self::legacySodiumDecrypt((string) ($row['access_key'] ?? ''));
        $secretKey = self::legacySodiumDecrypt((string) ($row['secret_key'] ?? ''));

        $data = [];
        $formats = [];

        if ($accessKey !== null) {
            $data['access_key'] = Secrets::encrypt($accessKey);
            $formats[] = '%s';
        }

        if ($secretKey !== null) {
            $data['secret_key'] = Secrets::encrypt($secretKey);
            $formats[] = '%s';
        }

        if ($data === []) {
            return;
        }

        $wpdb->update(Tables::networkSettings(), $data, ['id' => (int) $row['id']], $formats, ['%d']);
    }

    private static function legacySodiumDecrypt(string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }

        $raw = base64_decode($stored, true);

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $storedKey = get_network_option(null, Secrets::KEY_OPTION, '');
        $key = is_string($storedKey) ? base64_decode($storedKey, true) : false;

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return null;
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = @sodium_crypto_secretbox_open($ciphertext, $nonce, $key);

        return $plaintext === false ? null : $plaintext;
    }

    /**
     * `bucket_name`/`delivery_domain` are new as of 1.3.0 — dbDelta
     * only adds the column, it doesn't populate it for rows that
     * already existed. Best available guess for those older rows is
     * today's network/site settings, which is exactly what
     * AttachmentUrlResolver used to (incorrectly) recompute live on
     * every request before this version — so this is never a
     * regression for them, only a one-time snapshot of the same
     * assumption. Anything pushed from now on gets the real value
     * pinned at push time instead. See plan/07-OPEN-QUESTIONS.md #24.
     */
    private static function backfillBucketNamesForExistingFiles(): void
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            'SELECT f.id, o.blog_id FROM ' . Tables::objectFiles() . ' f
             JOIN ' . Tables::objects() . " o ON o.id = f.media_object_id
             WHERE f.bucket_name = ''",
            ARRAY_A
        );

        if ($rows === []) {
            return;
        }

        $networkSettings = (new NetworkSettingsRepository())->get();
        $siteSettings = new SiteSettingsRepository();
        $siteCache = [];

        foreach ($rows as $row) {
            $blogId = (int) $row['blog_id'];
            $siteCache[$blogId] ??= $siteSettings->get($blogId);

            if ($networkSettings->bucketMode === 'dedicated') {
                $bucketName = $siteCache[$blogId]->dedicatedBucketName;
                $deliveryDomain = $siteCache[$blogId]->dedicatedDeliveryDomain;
            } else {
                $bucketName = $networkSettings->sharedBucketName;
                $deliveryDomain = $networkSettings->sharedDeliveryDomain;
            }

            $wpdb->update(
                Tables::objectFiles(),
                ['bucket_name' => $bucketName, 'delivery_domain' => $deliveryDomain],
                ['id' => (int) $row['id']],
                ['%s', '%s'],
                ['%d']
            );
        }
    }

    public static function maybeMigrate(): void
    {
        if (get_network_option(null, self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::migrate();
        }
    }

    private static function networkSettingsSql(string $charset_collate): string
    {
        $table = Tables::networkSettings();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            singleton TINYINT UNSIGNED NOT NULL DEFAULT 1,
            provider VARCHAR(50) NOT NULL DEFAULT 'digitalocean_spaces',
            region VARCHAR(100) NOT NULL DEFAULT '',
            access_key TEXT NULL,
            secret_key TEXT NULL,
            bucket_mode VARCHAR(20) NOT NULL DEFAULT 'shared',
            shared_bucket_name VARCHAR(255) NOT NULL DEFAULT '',
            shared_delivery_domain VARCHAR(255) NULL,
            delete_remote_on_attachment_delete TINYINT(1) NOT NULL DEFAULT 0,
            remove_data_on_uninstall TINYINT(1) NOT NULL DEFAULT 0,
            backup_bucket_name VARCHAR(255) NOT NULL DEFAULT '',
            backup_retention_days INT UNSIGNED NOT NULL DEFAULT 30,
            backup_scheduled_hour TINYINT UNSIGNED NULL,
            owner_fingerprint VARCHAR(64) NOT NULL DEFAULT '',
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY singleton (singleton)
        ) {$charset_collate};";
    }

    private static function siteSettingsSql(string $charset_collate): string
    {
        $table = Tables::siteSettings();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            blog_id BIGINT UNSIGNED NOT NULL,
            dedicated_bucket_name VARCHAR(255) NOT NULL DEFAULT '',
            dedicated_delivery_domain VARCHAR(255) NULL,
            retention_policy VARCHAR(30) NOT NULL DEFAULT 'keep_permanently',
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            rewrite_embedded_upload_urls TINYINT(1) NOT NULL DEFAULT 1,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY blog_id (blog_id)
        ) {$charset_collate};";
    }

    private static function objectsSql(string $charset_collate): string
    {
        $table = Tables::objects();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            blog_id BIGINT UNSIGNED NOT NULL,
            attachment_id BIGINT UNSIGNED NOT NULL,
            current_revision INT UNSIGNED NOT NULL DEFAULT 1,
            status VARCHAR(20) NOT NULL DEFAULT 'local_only',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            offloaded_at DATETIME NULL,
            verified_at DATETIME NULL,
            last_error_code VARCHAR(100) NULL,
            last_error_message TEXT NULL,
            has_local_copy TINYINT(1) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY blog_attachment (blog_id, attachment_id)
        ) {$charset_collate};";
    }

    private static function objectFilesSql(string $charset_collate): string
    {
        $table = Tables::objectFiles();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            media_object_id BIGINT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            relative_local_path VARCHAR(500) NOT NULL,
            object_key VARCHAR(500) NOT NULL,
            bucket_name VARCHAR(255) NOT NULL DEFAULT '',
            delivery_domain VARCHAR(255) NULL,
            file_role VARCHAR(20) NOT NULL DEFAULT 'original',
            mime_type VARCHAR(150) NOT NULL DEFAULT '',
            expected_size BIGINT UNSIGNED NULL,
            remote_size BIGINT UNSIGNED NULL,
            etag VARCHAR(255) NULL,
            checksum VARCHAR(255) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            verified_at DATETIME NULL,
            backed_up_at DATETIME NULL,
            archived_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY media_object_id (media_object_id),
            KEY status (status)
        ) {$charset_collate};";
    }

    /**
     * One row per backup sweep (Phase 7). `active` is 1 while a run is
     * in progress and NULL once it finishes — its UNIQUE KEY is what
     * enforces "at most one run at a time" at the database level, since
     * MySQL allows any number of NULLs in a unique column. See
     * plan/07-OPEN-QUESTIONS.md #53.
     */
    private static function backupRunsSql(string $charset_collate): string
    {
        $table = Tables::backupRuns();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            started_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            triggered_by VARCHAR(20) NOT NULL DEFAULT 'manual',
            name VARCHAR(255) NOT NULL DEFAULT '',
            note TEXT NULL,
            files_mirrored INT UNSIGNED NOT NULL DEFAULT 0,
            files_archived INT UNSIGNED NOT NULL DEFAULT 0,
            files_failed INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'running',
            backup_bucket_name VARCHAR(63) NOT NULL DEFAULT '',
            active TINYINT UNSIGNED NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY active (active),
            KEY started_at (started_at)
        ) {$charset_collate};";
    }

    /**
     * One row per bucket this database has written to (Phase 8):
     * `sequence` is the last ownership-marker sequence this database
     * wrote, `behind_since` when the bucket's marker was found ahead of
     * it, `audit_started_at` when the reconciliation audit for that was
     * started. `conflict_label` and `marker_written_at` are what the
     * marker said when last read, kept for the screen and notices so they
     * never need a bucket call. See
     * plan/12-STAGING-AND-DISASTER-RECOVERY.md B2/B3.
     */
    private static function bucketStateSql(string $charset_collate): string
    {
        $table = Tables::bucketState();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            bucket_name VARCHAR(63) NOT NULL,
            sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
            behind_since DATETIME NULL,
            audit_started_at DATETIME NULL,
            conflict_label VARCHAR(255) NULL,
            marker_written_at DATETIME NULL,
            marker_lost_at DATETIME NULL,
            checked_at DATETIME NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY bucket_name (bucket_name)
        ) {$charset_collate};";
    }

    private static function jobsSql(string $charset_collate): string
    {
        $table = Tables::jobs();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_type VARCHAR(30) NOT NULL DEFAULT 'push_attachment',
            blog_id BIGINT UNSIGNED NOT NULL,
            media_object_id BIGINT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            available_at DATETIME NOT NULL,
            locked_at DATETIME NULL,
            lock_token VARCHAR(64) NULL,
            last_error_code VARCHAR(100) NULL,
            last_error_message TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY status_available (status, available_at)
        ) {$charset_collate};";
    }
}
