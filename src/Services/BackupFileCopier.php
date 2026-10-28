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
        } catch (\Throwable) {
            return false;
        }

        if (! self::copyMatches($etag, $file)) {
            return false;
        }

        $this->objectFiles->markBackedUp($file->id);

        return true;
    }

    /**
     * Archive, then delete — never the reverse (Safety Rule 3). The live
     * copy is only deleted once the archive copy is confirmed and
     * `archived_at` recorded. A row that already has `archived_at` got
     * that far on an earlier attempt and then failed to delete, so its
     * confirmed archive copy is reused instead of copying a second time.
     */
    public function archive(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        $backup = $this->client($settings, $settings->backupBucketName);

        try {
            if ($file->archivedAt === null) {
                $archivedAt = current_time('mysql');
                $etag = $backup->copy(
                    $file->bucketName,
                    $file->objectKey,
                    ObjectKeyGenerator::backupArchive($file->bucketName, $archivedAt, $file->objectKey)
                );

                if (! self::copyMatches($etag, $file)) {
                    return false;
                }

                $this->objectFiles->markArchived($file->id, $archivedAt);
            }

            $this->client($settings, $file->bucketName)->delete($file->objectKey);
            $this->objectFiles->markDeleted($file->id);
        } catch (\Throwable) {
            return false;
        }

        if ($file->backedUpAt !== null) {
            // `current/` mirrors what's live; this file no longer is.
            // Best effort: a leftover mirror copy is never read by a
            // restore (only `archive/` is), so failing here loses nothing.
            try {
                $backup->delete(ObjectKeyGenerator::backupCurrent($file->bucketName, $file->objectKey));
            } catch (\Throwable) {
            }
        }

        return true;
    }

    /**
     * Copies an archived file back to its original key in the live
     * bucket, public again, and marks the row live.
     */
    public function bringBack(NetworkSettings $settings, MediaObjectFile $file): bool
    {
        if ($file->archivedAt === null) {
            return false;
        }

        try {
            $etag = $this->client($settings, $file->bucketName)->copy(
                $settings->backupBucketName,
                ObjectKeyGenerator::backupArchive($file->bucketName, $file->archivedAt, $file->objectKey),
                $file->objectKey,
                true
            );
        } catch (\Throwable) {
            return false;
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

    private function client(NetworkSettings $settings, string $bucketName): SpacesClient
    {
        return $this->clients[$bucketName] ??= $this->clientFactory !== null
            ? ($this->clientFactory)($settings, $bucketName)
            : SpacesClient::forBucket($settings, $bucketName);
    }
}
