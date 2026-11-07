<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Storage\ConnectionTestResult;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The actual logic behind the "Test Connection" button. The AJAX
 * handler that calls this is deliberately thin: capability/nonce
 * check, call this, return JSON.
 */
final class TestConnectionService
{
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    /**
     * Every parameter falls back to the already-saved setting when
     * null or blank: the same "blank means unchanged" convention
     * NetworkSettingsRepository::save() uses for the masked secret
     * fields.
     *
     * @param array<int, string>|null $dedicatedBucketNames
     */
    public function run(
        ?string $region = null,
        ?string $accessKey = null,
        ?string $secretKey = null,
        ?string $bucketMode = null,
        ?string $sharedBucketName = null,
        ?array $dedicatedBucketNames = null,
        ?string $backupBucketName = null
    ): ConnectionTestResult {
        $stored = $this->networkSettings->get();

        $region = $this->coalesce($region, $stored->region);
        $accessKey = $this->coalesce($accessKey, $stored->accessKey);
        $secretKey = $this->coalesce($secretKey, $stored->secretKey);
        $bucketMode = $bucketMode === 'dedicated' ? 'dedicated' : ($bucketMode === 'shared' ? 'shared' : $stored->bucketMode);
        $sharedBucketName = $this->coalesce($sharedBucketName, $stored->sharedBucketName);

        $result = $this->testLiveBuckets($region, $accessKey, $secretKey, $bucketMode, $sharedBucketName, $dedicatedBucketNames);

        // A blank backup field means "backup off", not "use the saved
        // one", so it's never coalesced with the stored value.
        if (! $result->success || $backupBucketName === null || $backupBucketName === '') {
            return $result;
        }

        $backup = $this->checkBackupBucket(
            $region,
            $accessKey,
            $secretKey,
            $backupBucketName,
            $bucketMode === 'dedicated' ? $this->dedicatedBuckets($dedicatedBucketNames) : [$sharedBucketName]
        );

        return $backup->success
            ? ConnectionTestResult::success($result->message . ' ' . $backup->message)
            : ConnectionTestResult::failure($backup->message);
    }

    /**
     * The same check against what's saved — run right after the
     * settings form is saved, so a backup bucket that can't be reached
     * is reported then, not discovered later as a run of failed copies.
     */
    public function checkSavedBackupBucket(): ?ConnectionTestResult
    {
        $stored = $this->networkSettings->get();

        if (! $stored->hasBackup()) {
            return null;
        }

        return $this->checkBackupBucket(
            $stored->region,
            $stored->accessKey,
            $stored->secretKey,
            $stored->backupBucketName,
            $stored->bucketMode === 'dedicated' ? $this->dedicatedBuckets(null) : [$stored->sharedBucketName]
        );
    }

    /**
     * Phase 7's backup bucket has to be reachable with the same
     * credentials, in the same region — DigitalOcean only copies
     * server-side between buckets in one region (confirmed against the
     * real API: a copy into another region's bucket is refused with
     * NoSuchBucket, whichever endpoint sends it). It also can't be one
     * of the live buckets. See plan/07-OPEN-QUESTIONS.md #53.
     *
     * @param array<int, string> $liveBuckets
     */
    private function checkBackupBucket(string $region, string $accessKey, string $secretKey, string $backupBucketName, array $liveBuckets): ConnectionTestResult
    {
        $conflict = self::liveBucketConflictMessage($backupBucketName, $liveBuckets);

        if ($conflict !== null) {
            return ConnectionTestResult::failure($conflict);
        }

        $result = $this->clientFor($region, $accessKey, $secretKey, $backupBucketName)->testConnection();

        if ($result->success) {
            return ConnectionTestResult::success(sprintf(
                /* translators: %s: bucket name */
                __('The backup bucket "%s" is reachable too.', 'network-media-offload'),
                $backupBucketName
            ));
        }

        return ConnectionTestResult::failure(sprintf(
            /* translators: 1: why the bucket couldn't be reached, 2: region code */
            __('Backup bucket: %1$s It must be in the same region as your other buckets (%2$s), since DigitalOcean can only copy files between buckets in one region.', 'network-media-offload'),
            $result->message,
            $region
        ));
    }

    /**
     * Shared by Test Connection and the settings save, so both reject a
     * malformed region with the same words.
     */
    public static function invalidRegionMessage(): string
    {
        return __('The region should be a DigitalOcean region code such as "nyc3" or "sfo3": lowercase letters followed by a number.', 'network-media-offload');
    }

    /**
     * A backup bucket that is also a live bucket would back nothing up
     * (its own files are excluded as a source) while still holding
     * superseded files back from deletion, so it is never accepted.
     *
     * @param array<int, string> $liveBuckets
     */
    public static function liveBucketConflictMessage(string $backupBucketName, array $liveBuckets): ?string
    {
        if ($backupBucketName === '' || ! in_array($backupBucketName, $liveBuckets, true)) {
            return null;
        }

        return sprintf(
            /* translators: %s: bucket name */
            __('Backup bucket: "%s" is also used for live files. Backups need their own, separate bucket.', 'network-media-offload'),
            $backupBucketName
        );
    }

    /**
     * Built from explicit values, not the saved settings, since Test
     * Connection tests whatever is in the form before it is saved. Goes
     * through `SpacesClient::forBucket()` like every other caller.
     */
    private function clientFor(string $region, string $accessKey, string $secretKey, string $bucketName): SpacesClient
    {
        return SpacesClient::forBucket(
            new NetworkSettings(region: $region, accessKey: $accessKey, secretKey: $secretKey),
            $bucketName
        );
    }

    /**
     * @param array<int, string>|null $dedicatedBucketNames
     */
    private function testLiveBuckets(
        string $region,
        string $accessKey,
        string $secretKey,
        string $bucketMode,
        string $sharedBucketName,
        ?array $dedicatedBucketNames
    ): ConnectionTestResult {

        if ($accessKey === '' || $secretKey === '') {
            return ConnectionTestResult::failure(
                __('Enter an access key and secret key first.', 'network-media-offload')
            );
        }

        if ($region === '') {
            return ConnectionTestResult::failure(
                __('Enter a region first.', 'network-media-offload')
            );
        }

        if (! SpacesEndpoint::isValidRegion($region)) {
            return ConnectionTestResult::failure(self::invalidRegionMessage());
        }

        if ($bucketMode === 'dedicated') {
            return $this->testDedicatedBuckets(
                $region,
                $accessKey,
                $secretKey,
                $this->dedicatedBuckets($dedicatedBucketNames)
            );
        }

        if ($sharedBucketName === '') {
            return ConnectionTestResult::failure(
                __('Enter a bucket name first.', 'network-media-offload')
            );
        }

        $client = $this->clientFor($region, $accessKey, $secretKey, $sharedBucketName);

        return $client->testConnection();
    }

    private function coalesce(?string $value, string $fallback): string
    {
        return $value !== null && $value !== '' ? $value : $fallback;
    }

    /**
     * @param array<int, string>|null $submittedBuckets
     * @return array<int, string>
     */
    private function dedicatedBuckets(?array $submittedBuckets): array
    {
        if ($submittedBuckets !== null) {
            return $this->nonEmptyUniqueBuckets($submittedBuckets);
        }

        $storedBuckets = [];

        foreach ($this->siteSettings->getAllForNetwork() as $site) {
            $storedBuckets[$site->blogId] = $site->dedicatedBucketName;
        }

        return $this->nonEmptyUniqueBuckets($storedBuckets);
    }

    /**
     * @param array<int, string> $bucketNames
     * @return array<int, string>
     */
    private function nonEmptyUniqueBuckets(array $bucketNames): array
    {
        $result = [];

        foreach ($bucketNames as $bucketName) {
            if ($bucketName !== '' && ! in_array($bucketName, $result, true)) {
                $result[] = $bucketName;
            }
        }

        return $result;
    }

    /**
     * @param array<int, string> $bucketNames
     */
    private function testDedicatedBuckets(string $region, string $accessKey, string $secretKey, array $bucketNames): ConnectionTestResult
    {
        if ($bucketNames === []) {
            return ConnectionTestResult::failure(
                __('Enter at least one site\'s bucket name first.', 'network-media-offload')
            );
        }

        $failures = [];

        foreach ($bucketNames as $bucketName) {
            $client = $this->clientFor($region, $accessKey, $secretKey, $bucketName);
            $result = $client->testConnection();

            if (! $result->success) {
                $failures[] = sprintf('%s: %s', $bucketName, $result->message);
            }
        }

        if ($failures !== []) {
            return ConnectionTestResult::failure(sprintf(
                /* translators: 1: failed bucket count, 2: tested bucket count, 3: bucket failure messages. */
                __('Could not connect to %1$d of %2$d dedicated bucket(s): %3$s', 'network-media-offload'),
                count($failures),
                count($bucketNames),
                implode('; ', $failures)
            ));
        }

        return ConnectionTestResult::success(sprintf(
            /* translators: %d: tested bucket count. */
            __('Connected to %d dedicated bucket(s).', 'network-media-offload'),
            count($bucketNames)
        ));
    }
}
