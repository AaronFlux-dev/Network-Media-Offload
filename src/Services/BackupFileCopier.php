<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFile;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Support\ObjectKeyGenerator;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The per-file bucket operations Phase 7 is built from, shared by the
 * backup sweep, the restore and the audit so none has its own copy of
 * "how to move a file in or out of the backup bucket." Every copy is
 * server-side (`SpacesClient::copy()`) and is only trusted once the new
 * object's ETag matches the MD5 this plugin recorded when it first
 * verified the file — the same check a push uses (Safety Rule 1). See
 * plan/07-OPEN-QUESTIONS.md #53.
 *
 * Nothing here deletes or overwrites an object without first checking it
 * is the file the row describes (Safety Rule 12): a row can be out of
 * date after a database restore, or the bucket changed outside the
 * plugin. See plan/12-STAGING-AND-DISASTER-RECOVERY.md A5.
 *
 * Each method returns false instead of throwing: a file that fails is
 * left exactly as it was, and the next sweep (or a re-run restore)
 * simply finds it again.
 */
final class BackupFileCopier
{
    public const RECOVER_DONE = 'recovered';
    public const RECOVER_NO_COPY = 'no_copy';
    public const RECOVER_OCCUPIED = 'occupied';
    public const RECOVER_ERROR = 'error';

    /** @var array<string, SpacesClient> */
    private array $clients = [];

    /** @var array<string, array<int, string>> dated archive folders per source bucket, newest first */
    private array $archiveDates = [];

    /** @var array<string, bool> backup buckets confirmed to exist this request */
    private array $reachable = [];

    /**
     * @param (\Closure(NetworkSettings, string): SpacesClient)|null $clientFactory
     *     only passed by unit tests; defaults to `SpacesClient::forBucket()`
     */
    public function __construct(
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly ?\Closure $clientFactory = null
    ) {
    }

    /**
     * Copies a verified, live file into `<source>/current/` and records
     * `backed_up_at`, so the sweep never copies it again.
     *
     * The live object is checked first: a copy overwrites whatever
     * `current/` held for this key, so copying a file that doesn't match
     * the row (gone, or replaced outside the plugin) would replace a good
     * backup with the wrong bytes before the ETag check could catch it.
     * Such a row is left for the audit, and retried by the next backup.
     */
    public function mirror(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        try {
            $live = $this->client($settings, $file->bucketName)->head($file->objectKey);

            if ($live === null || ! self::copyMatches($live['etag'], $file)) {
                error_log(sprintf(
                    '[network-media-offload] Backup mirror skipped for file %d (%s/%s): the live object is %s. Run the audit for this site.',
                    $file->id,
                    $file->bucketName,
                    $file->objectKey,
                    $live === null ? 'missing' : 'a different file'
                ));

                return false;
            }

            $etag = $this->client($settings, $settings->backupBucketName)->copy(
                $file->bucketName,
                $file->objectKey,
                ObjectKeyGenerator::backupCurrent($file->bucketName, $file->objectKey)
            );
        } catch (\Throwable $exception) {
            return self::failed('mirror', $file, $exception);
        }

        if (! self::copyMatches($etag, $file)) {
            return false;
        }

        $this->objectFiles->markBackedUp($file->id);

        return true;
    }

    /**
     * Archive, then delete — never the reverse (Safety Rule 3). The live
     * copy is only deleted once an archive copy is confirmed and
     * `archived_at` is recorded.
     *
     * A row that already has `archived_at` is only trusted if that
     * archive object is still there and still matches: it may have been
     * pruned, belong to a backup bucket that has since been changed, or
     * be left over from before the file was re-pushed. Otherwise the file
     * is archived again.
     *
     * If another row still uses the same bucket and key as a live file,
     * the live object is that row's, not this one's, so it is left alone
     * and this row is just retired. See plan/07-OPEN-QUESTIONS.md #53.
     *
     * The live object is checked before copying and again before deleting
     * (Safety Rule 12): only this row's own file is ever archived or
     * deleted. One that is gone or replaced is retired from its backup
     * copy, and nothing at the key is touched.
     */
    public function archive(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        if ($this->objectFiles->hasOtherLiveRowForKey($file->bucketName, $file->objectKey, $file->id)) {
            $this->objectFiles->markDeleted($file->id);

            return true;
        }

        $backup = $this->client($settings, $settings->backupBucketName);
        $live = $this->client($settings, $file->bucketName);

        try {
            $ownFileIsLive = $this->ownFileIsLive($live, $file);

            if ($ownFileIsLive === null) {
                return false;
            }

            if ($this->archiveCopyIsGood($backup, $file)) {
                if ($ownFileIsLive) {
                    $live->delete($file->objectKey);
                }

                $this->objectFiles->markDeleted($file->id);

                return $this->dropMirrorCopy($backup, $file);
            }

            if (! $ownFileIsLive) {
                return $this->retireAlreadyGone($settings, $file);
            }

            $archivedAt = current_time('mysql');

            try {
                $etag = $backup->copy(
                    $file->bucketName,
                    $file->objectKey,
                    ObjectKeyGenerator::backupArchive($file->bucketName, $archivedAt, $file->id, $file->objectKey)
                );
            } catch (\Throwable $exception) {
                // Deleted between the check above and the copy.
                if (SpacesClient::isMissingObject($exception)) {
                    return $this->retireAlreadyGone($settings, $file);
                }

                throw $exception;
            }

            // Not recorded means a restore could never find this copy,
            // so the live file must not be deleted.
            if (! self::copyMatches($etag, $file) || ! $this->objectFiles->markArchived($file->id, $archivedAt)) {
                return false;
            }

            $ownFileIsLive = $this->ownFileIsLive($live, $file);

            if ($ownFileIsLive === null) {
                return false;
            }

            if ($ownFileIsLive) {
                $live->delete($file->objectKey);
            }

            $this->objectFiles->markDeleted($file->id);
        } catch (\Throwable $exception) {
            return self::failed('archive', $file, $exception);
        }

        return $this->dropMirrorCopy($backup, $file);
    }

    /**
     * Whether the live object at this row's key is this row's own file:
     * false if it's gone or a different file, null if that can't be told
     * because the bucket itself can't be found (a HEAD 404 can't tell the
     * two apart, Safety Rule 12). Other failures throw.
     */
    private function ownFileIsLive(SpacesClient $live, MediaObjectFile $file): ?bool
    {
        $existing = $live->head($file->objectKey);

        if ($existing !== null) {
            return self::copyMatches($existing['etag'], $file);
        }

        return $live->bucketExists() ? false : null;
    }

    /**
     * `current/` mirrors what's live; an archived file no longer is.
     * Best effort: a restore only ever reads `archive/`, so a leftover
     * mirror copy loses nothing.
     */
    private function dropMirrorCopy(SpacesClient $backup, MediaObjectFile $file): bool
    {
        if ($file->backedUpAt !== null) {
            try {
                $backup->delete(ObjectKeyGenerator::backupCurrent($file->bucketName, $file->objectKey));
            } catch (\Throwable) {
            }
        }

        return true;
    }

    /**
     * Copies an archived file back to its original key in the live
     * bucket, public again, and marks the row live. Left alone if another
     * live row now owns that key: bringing this one back would overwrite
     * a file that is in use.
     */
    public function bringBack(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        if ($file->archivedAt === null || $this->objectFiles->hasOtherLiveRowForKey($file->bucketName, $file->objectKey, $file->id)) {
            return false;
        }

        try {
            // A file already at this key is either this one (an earlier
            // attempt copied it but didn't record it) or something this
            // database doesn't know about, which is never overwritten.
            $live = $this->client($settings, $file->bucketName)->head($file->objectKey);

            if ($live !== null) {
                if (! self::copyMatches($live['etag'], $file)) {
                    error_log(sprintf(
                        '[network-media-offload] Restore left %s/%s alone: a different file is already there.',
                        $file->bucketName,
                        $file->objectKey
                    ));

                    return false;
                }

                $this->objectFiles->markRestored($file->id);

                return true;
            }

                $etag = $this->client($settings, $file->bucketName)->copy(
                $settings->backupBucketName,
                ObjectKeyGenerator::backupArchive($file->bucketName, $file->archivedAt, $file->id, $file->objectKey),
                $file->objectKey,
                true
            );
        } catch (\Throwable $exception) {
            return self::failed('bring back', $file, $exception);
        }

        if (! self::copyMatches($etag, $file)) {
            return false;
        }

        $this->objectFiles->markRestored($file->id);

        return true;
    }

    /**
     * Copies a file the live bucket has lost back from the backup, public
     * again, for the audit. Only into an empty key unless `$overwrite`
     * (the admin's confirmed "Restore from backup"): a different file at
     * the key may belong to an attachment this database doesn't know
     * about. See plan/12-STAGING-AND-DISASTER-RECOVERY.md A2/A3.
     *
     * @return string one of the RECOVER_* constants
     */
    public function recover(NetworkSettings $settings, MediaObjectFile $file, bool $overwrite = false): string
    {
        if (! $settings->hasBackup()) {
            return self::RECOVER_NO_COPY;
        }

        $live = $this->client($settings, $file->bucketName);

        try {
            $existing = $live->head($file->objectKey);

            if ($existing !== null && self::copyMatches($existing['etag'], $file)) {
                $this->objectFiles->markFound($file->id, $file->backedUpAt !== null);

                return self::RECOVER_DONE;
            }

            if ($existing !== null && ! $overwrite) {
                return self::RECOVER_OCCUPIED;
            }

            $source = $this->findBackupCopy($settings, $file);

            if ($source === null) {
                return self::RECOVER_NO_COPY;
            }

            $etag = $live->copy($settings->backupBucketName, $source['key'], $file->objectKey, true);
        } catch (\Throwable $exception) {
            self::failed('recovery', $file, $exception);

            return self::RECOVER_ERROR;
        }

        if (! self::copyMatches($etag, $file)) {
            return self::RECOVER_ERROR;
        }

        $this->objectFiles->markFound($file->id, $source['date'] === null);

        return self::RECOVER_DONE;
    }

    /**
     * Where the backup bucket holds this exact file, checked by ETag: the
     * `current/` mirror first, then this row's own archive folders,
     * newest first. The archive is searched by folder rather than by the
     * row's `archived_at`, because after a database restore that column
     * no longer records archives made since. Throws if the backup bucket
     * can't be read.
     *
     * @return array{key: string, date: ?string}|null `date` is the archive
     *     folder's date, or null for the `current/` mirror
     */
    public function findBackupCopy(NetworkSettings $settings, MediaObjectFile $file): ?array
    {
        $backup = $this->client($settings, $settings->backupBucketName);

        // A missing backup bucket would otherwise read as "no copy" and
        // get a recoverable file marked missing.
        if (! ($this->reachable[$settings->backupBucketName] ??= $backup->bucketExists())) {
            throw new \RuntimeException(sprintf('The backup bucket "%s" could not be found.', $settings->backupBucketName));
        }

        $currentKey = ObjectKeyGenerator::backupCurrent($file->bucketName, $file->objectKey);
        $current = $backup->head($currentKey);

        if ($current !== null && self::copyMatches($current['etag'], $file)) {
            return ['key' => $currentKey, 'date' => null];
        }

        foreach ($this->archiveDates($backup, $file->bucketName) as $date) {
            $archiveKey = ObjectKeyGenerator::backupArchive($file->bucketName, $date, $file->id, $file->objectKey);
            $archived = $backup->head($archiveKey);

            if ($archived !== null && self::copyMatches($archived['etag'], $file)) {
                return ['key' => $archiveKey, 'date' => $date];
            }
        }

        return null;
    }

    /**
     * An `obsolete` row whose live object no longer exists: deleted
     * outside the plugin, or this database is older than the bucket and
     * the file was archived since. Without this, the sweep would fail on
     * it every run forever. A backup copy found for it becomes its
     * archive record (the restore can still bring it back); with none
     * anywhere it is marked `missing` and logged.
     */
    private function retireAlreadyGone(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        $backup = $this->client($settings, $settings->backupBucketName);
        $source = $this->findBackupCopy($settings, $file);

        if ($source === null) {
            $this->objectFiles->markMissing($file->id);
            error_log(sprintf(
                '[network-media-offload] Backup: file %d (%s/%s) was already gone from the live bucket, with no backup copy anywhere.',
                $file->id,
                $file->bucketName,
                $file->objectKey
            ));

            return false;
        }

        if ($source['date'] !== null) {
            // An archive made under a database that no longer records
            // it. Its time of day is unknown, so the end of that day is
            // used: a restore to a point that day then brings the file
            // back rather than leave it missing.
            $archivedAt = $source['date'] . ' 23:59:59';
        } else {
            $archivedAt = current_time('mysql');
            $etag = $backup->copy(
                $settings->backupBucketName,
                $source['key'],
                ObjectKeyGenerator::backupArchive($file->bucketName, $archivedAt, $file->id, $file->objectKey)
            );

            if (! self::copyMatches($etag, $file)) {
                return false;
            }
        }

        if (! $this->objectFiles->markArchived($file->id, $archivedAt)) {
            return false;
        }

        $this->objectFiles->markDeleted($file->id);

        return true;
    }

    /**
     * @return array<int, string> `Y-m-d` folder names under this source
     *     bucket's `archive/`, newest first; listed once per request
     */
    private function archiveDates(SpacesClient $backup, string $sourceBucket): array
    {
        if (! isset($this->archiveDates[$sourceBucket])) {
            $dates = array_values(array_filter(
                $backup->listFolders(ObjectKeyGenerator::backupArchivePrefix($sourceBucket)),
                static fn (string $folder) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $folder) === 1
            ));
            rsort($dates);
            $this->archiveDates[$sourceBucket] = $dates;
        }

        return $this->archiveDates[$sourceBucket];
    }

    /**
     * A copy only counts once its ETag equals the MD5 recorded when the
     * file was first verified — an empty or missing ETag on either side
     * is never a match.
     */
    public static function copyMatches(string $copiedEtag, MediaObjectFile $file): bool
    {
        return $copiedEtag !== '' && $file->etag !== null && $file->etag !== '' && $copiedEtag === $file->etag;
    }

    private function archiveCopyIsGood(SpacesClient $backup, MediaObjectFile $file): bool
    {
        if ($file->archivedAt === null) {
            return false;
        }

        $existing = $backup->head(ObjectKeyGenerator::backupArchive($file->bucketName, $file->archivedAt, $file->id, $file->objectKey));

        return $existing !== null && self::copyMatches($existing['etag'], $file);
    }

    /**
     * A failed copy is retried by the next run, but the reason (wrong
     * region, permissions, a bad key) is only visible here.
     */
    private static function failed(string $step, MediaObjectFile $file, \Throwable $exception): bool
    {
        error_log(sprintf(
            '[network-media-offload] Backup %s failed for file %d (%s/%s): %s',
            $step,
            $file->id,
            $file->bucketName,
            $file->objectKey,
            $exception->getMessage()
        ));

        return false;
    }

    private function client(NetworkSettings $settings, string $bucketName): SpacesClient
    {
        return $this->clients[$bucketName] ??= $this->clientFactory !== null
            ? ($this->clientFactory)($settings, $bucketName)
            : SpacesClient::forBucket($settings, $bucketName);
    }
}
