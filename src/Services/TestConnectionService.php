<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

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
        ?array $dedicatedBucketNames = null
    ): ConnectionTestResult {
        $stored = $this->networkSettings->get();

        $region = $this->coalesce($region, $stored->region);
        $accessKey = $this->coalesce($accessKey, $stored->accessKey);
        $secretKey = $this->coalesce($secretKey, $stored->secretKey);
        $bucketMode = $bucketMode === 'dedicated' ? 'dedicated' : ($bucketMode === 'shared' ? 'shared' : $stored->bucketMode);
        $sharedBucketName = $this->coalesce($sharedBucketName, $stored->sharedBucketName);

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

        $client = new SpacesClient(SpacesEndpoint::forRegion($region), $region, $accessKey, $secretKey, $sharedBucketName);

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
            $client = new SpacesClient(SpacesEndpoint::forRegion($region), $region, $accessKey, $secretKey, $bucketName);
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
