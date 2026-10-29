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
 * The three per-file bucket operations Phase 7 is built from, shared by
 * the backup sweep and the restore so neither has its own copy of "how
 * to move a file in or out of the backup bucket." Every copy is
 * server-side (`SpacesClient::copy()`) and is only trusted once the new
 * object's ETag matches the MD5 this plugin recorded when it first
 * verified the file — the same check a push uses (Safety Rule 1). See
 * plan/07-OPEN-QUESTIONS.md #53.
 *
 * Each method returns false instead of throwing: a file that fails is
 * left exactly as it was, and the next sweep (or a re-run restore)
 * simply finds it again.
 */
final class BackupFileCopier
{
    /** @var array<string, SpacesClient> */
    private array $clients = [];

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
     */
    public function mirror(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        try {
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
     */
    public function archive(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        if ($this->objectFiles->hasOtherLiveRowForKey($file->bucketName, $file->objectKey, $file->id)) {
            $this->objectFiles->markDeleted($file->id);

            return true;
        }

        $backup = $this->client($settings, $settings->backupBucketName);

        try {
            if (! $this->archiveCopyIsGood($backup, $file)) {
                $archivedAt = current_time('mysql');
                $etag = $backup->copy(
                    $file->bucketName,
                    $file->objectKey,
                    ObjectKeyGenerator::backupArchive($file->bucketName, $archivedAt, $file->id, $file->objectKey)
                );

                // Not recorded means a restore could never find this
                // copy, so the live file must not be deleted.
                if (! self::copyMatches($etag, $file) || ! $this->objectFiles->markArchived($file->id, $archivedAt)) {
                    return false;
                }
            }

            $this->client($settings, $file->bucketName)->delete($file->objectKey);
            $this->objectFiles->markDeleted($file->id);
        } catch (\Throwable $exception) {
            return self::failed('archive', $file, $exception);
        }

        if ($file->backedUpAt !== null) {
            // `current/` mirrors what's live; this file no longer is.
            // Best effort: a restore only ever reads `archive/`, so a
            // leftover mirror copy loses nothing.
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
