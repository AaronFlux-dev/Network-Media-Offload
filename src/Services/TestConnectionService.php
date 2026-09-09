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
 * handler that calls this is deliberately thin — capability/nonce
 * check, call this, return JSON — per plan/01-ARCHITECTURE-AND-DATA.md
 * §2.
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
     * null or blank — the same "blank means unchanged" convention
     * NetworkSettingsRepository::save() uses for the masked secret
     * fields. This lets the admin test credentials/bucket names
     * they've just typed without having to Save first, while a
     * masked-and-untouched secret field still tests correctly against
     * what's already stored (the real value never round-trips through
     * the browser).
     */
    public function run(
        ?string $region = null,
        ?string $accessKey = null,
        ?string $secretKey = null,
        ?string $bucketMode = null,
        ?string $sharedBucketName = null,
        ?string $dedicatedBucketName = null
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

        $bucket = $bucketMode === 'dedicated'
            ? $this->coalesce($dedicatedBucketName, $this->firstConfiguredDedicatedBucket() ?? '')
            : $sharedBucketName;

        if ($bucket === '') {
            return ConnectionTestResult::failure(
                $bucketMode === 'dedicated'
                    ? __('Enter at least one site\'s bucket name first.', 'network-media-offload')
                    : __('Enter a bucket name first.', 'network-media-offload')
            );
        }

        $client = new SpacesClient(SpacesEndpoint::forRegion($region), $region, $accessKey, $secretKey, $bucket);

        return $client->testConnection();
    }

    private function coalesce(?string $value, string $fallback): string
    {
        return $value !== null && $value !== '' ? $value : $fallback;
    }

    /**
     * In dedicated mode there can be many sites, each with its own
     * bucket. Test Connection isn't a per-site action (see
     * plan/05-ADMIN-UI.md §2 — one button, tied to the credentials
     * form), so it validates against whichever site's bucket was
     * configured first. Documented as a default in
     * plan/07-OPEN-QUESTIONS.md #10.
     */
    private function firstConfiguredDedicatedBucket(): ?string
    {
        foreach ($this->siteSettings->getAllForNetwork() as $site) {
            if ($site->dedicatedBucketName !== '') {
                return $site->dedicatedBucketName;
            }
        }

        return null;
    }
}
