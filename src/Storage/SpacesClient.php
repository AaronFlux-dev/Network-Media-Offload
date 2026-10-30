<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Services\BucketOwnership;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Thin wrapper around the AWS S3 SDK, pointed at a DigitalOcean Spaces
 * endpoint. Business logic (what to push, when, retries) lives in
 * Services, not here — this class only knows how to talk to one
 * bucket.
 */
final class SpacesClient
{
    // A large or slow-to-reach upload would otherwise tie up a cron
    // batch slot for as long as PHP's own execution time allows, with
    // only the 15-minute stale-lock reclaim as a backstop — found
    // during a real-world usage audit. These bound each individual
    // HTTP request/part instead, not the whole file.
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const REQUEST_TIMEOUT_SECONDS = 60;

    private S3Client $client;
    private string $bucket;

    /**
     * @param ?WriteGuard $guard asked before every put, copy and delete
     *     (Safety Rule 13). `forBucket()` always passes the real one; only
     *     the ownership check's own marker client and unit tests build a
     *     client without it.
     */
    public function __construct(
        string $endpoint,
        string $region,
        string $accessKey,
        string $secretKey,
        string $bucket,
        array $sdkOptions = [],
        private readonly ?WriteGuard $guard = null
    ) {
        $this->bucket = $bucket;

        // `$sdkOptions` is only ever passed by unit tests (an SDK
        // `MockHandler` as `handler`), so they can check which bucket
        // calls a service makes without a real bucket.
        $this->client = new S3Client($sdkOptions + [
            'version' => 'latest',
            'region' => $region,
            'endpoint' => $endpoint,
            'credentials' => [
                'key' => $accessKey,
                'secret' => $secretKey,
            ],
            'http' => [
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'timeout' => self::REQUEST_TIMEOUT_SECONDS,
            ],
        ]);
    }

    /**
     * A client for one bucket using the saved network credentials — the
     * construction every service acting on stored settings needs, instead
     * of each one repeating the same five arguments. TestConnectionService
     * still builds its own, since it tests unsaved form values.
     */
    public static function forBucket(NetworkSettings $settings, string $bucket): self
    {
        return new self(
            SpacesEndpoint::forRegion($settings->region),
            $settings->region,
            $settings->accessKey,
            $settings->secretKey,
            $bucket,
            [],
            BucketOwnership::instance()
        );
    }

    /**
     * The ownership marker, raw. Not guarded: only `BucketOwnership`
     * reads and writes it, and it is what the guard itself relies on.
     * Null when there is no marker; a missing bucket throws (GetObject's
     * error body says which is missing, unlike a HEAD).
     */
    public function readOwnerMarker(): ?string
    {
        try {
            return (string) $this->client->getObject(['Bucket' => $this->bucket, 'Key' => OwnerMarker::KEY])['Body'];
        } catch (AwsException $exception) {
            if (self::isMissingObject($exception)) {
                return null;
            }

            throw $exception;
        }
    }

    public function writeOwnerMarker(string $json): void
    {
        $this->client->putObject([
            'Bucket' => $this->bucket,
            'Key' => OwnerMarker::KEY,
            'Body' => $json,
            'ContentType' => 'application/json',
            'ACL' => 'private',
        ]);
    }

    public function testConnection(): ConnectionTestResult
    {
        if ($this->bucket === '') {
            return ConnectionTestResult::failure(
                __('No bucket name has been entered yet.', 'network-media-offload')
            );
        }

        try {
            $this->client->headBucket(['Bucket' => $this->bucket]);

            return ConnectionTestResult::success(
                sprintf(
                    /* translators: %s: bucket name */
                    __('Connected successfully. The bucket "%s" exists and is reachable with these credentials.', 'network-media-offload'),
                    $this->bucket
                )
            );
        } catch (AwsException $exception) {
            return ConnectionTestResult::failure($this->describeFailure($exception));
        }
    }

    /**
     * Whether this bucket exists and is reachable. A HEAD on an object
     * has no response body, so its 404 can't say whether the object or
     * the whole bucket is missing — anything that treats a 404 as "this
     * file is gone" asks this first (Safety Rule 12). Any failure other
     * than a 404 throws, the same as `head()`.
     */
    public function bucketExists(): bool
    {
        try {
            $this->client->headBucket(['Bucket' => $this->bucket]);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /**
     * A `CopyObject` refused because the source object doesn't exist
     * (not the bucket, which reports `NoSuchBucket`). Copies return an
     * error body, so unlike a HEAD this can tell the two apart.
     */
    public static function isMissingObject(\Throwable $exception): bool
    {
        return $exception instanceof AwsException && $exception->getAwsErrorCode() === 'NoSuchKey';
    }

    /**
     * @param array<string, string> $metadata stored as `x-amz-meta-*`
     *     headers on the object itself — e.g. the attachment/blog ID
     *     this file belongs to, so the object is self-identifying from
     *     the bucket side alone. See plan/07-OPEN-QUESTIONS.md #34.
     * @return array{etag: string, size: int}
     */
    public function put(string $objectKey, string $localFilePath, string $contentType, array $metadata = []): array
    {
        // Deliberately always a single PutObject, never a real S3
        // multipart upload, even though the SDK's ObjectUploader would
        // do that automatically above 16MB: a multipart upload's ETag
        // is a hash of part-hashes, not the plain MD5 of the whole
        // file — plan/07-OPEN-QUESTIONS.md #14's "ETag equals MD5"
        // assumption only holds for a single-part upload, and
        // pushOneFile()'s checksum verification (Safety Rule 1) relies
        // on that holding every time. Switching to multipart would
        // make every file over that threshold fail verification
        // incorrectly, not more safely. The connect/request timeouts
        // configured on the client above are what actually bound how
        // long a slow upload can tie up a cron batch slot; that
        // doesn't need multipart to work.
        $this->guard?->beforeWrite($this->bucket);

        $params = [
            'Bucket' => $this->bucket,
            'Key' => $objectKey,
            'SourceFile' => $localFilePath,
            'ContentType' => $contentType,
            'ACL' => 'public-read',
        ];

        if ($metadata !== []) {
            $params['Metadata'] = $metadata;
        }

        $result = $this->client->putObject($params);

        return [
            'etag' => trim((string) $result['ETag'], '"'),
            'size' => (int) filesize($localFilePath),
        ];
    }

    /**
     * @return array{etag: string, size: int}|null null if the object doesn't exist.
     */
    public function head(string $objectKey): ?array
    {
        try {
            $result = $this->client->headObject([
                'Bucket' => $this->bucket,
                'Key' => $objectKey,
            ]);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return null;
            }

            throw $exception;
        }

        return [
            'etag' => trim((string) $result['ETag'], '"'),
            'size' => (int) $result['ContentLength'],
        ];
    }

    /**
     * Signature is `void`, not `bool`, on purpose — this only ever
     * succeeds or throws (the SDK's `AwsException` propagates
     * uncaught), never returns a `false`-for-failure outcome a caller
     * could check. Both call sites already wrap this in their own
     * `try`/`catch`, so a `bool` return type was misleading about a
     * possible outcome that never happens. See
     * plan/07-OPEN-QUESTIONS.md #38.
     */
    public function delete(string $objectKey): void
    {
        $this->guard?->beforeDelete($this->bucket);

        $this->client->deleteObject([
            'Bucket' => $this->bucket,
            'Key' => $objectKey,
        ]);
    }

    /**
     * Downloads one object straight to a local path — the one new piece
     * of infrastructure Phase 6's reconciliation/restoration work needs
     * (pulling a file back, and regenerate-missing-derivatives' preferred
     * repair path), per plan/07-OPEN-QUESTIONS.md #47/#48. `SaveAs`
     * writes directly to disk rather than loading the whole object into
     * memory first — the same reason uploads use `SourceFile` instead of
     * reading the local file into memory in `put()`. Same `void`-or-throw
     * shape as `delete()`: every call site wraps this in its own
     * `try`/`catch` and there's no partial-success outcome worth a `bool`.
     */
    public function get(string $objectKey, string $destinationPath): void
    {
        $this->client->getObject([
            'Bucket' => $this->bucket,
            'Key' => $objectKey,
            'SaveAs' => $destinationPath,
        ]);
    }

    /**
     * Server-side copy of one object from `$sourceBucket` into this
     * bucket — DigitalOcean moves the bytes itself, nothing passes
     * through the WordPress server. Phase 7's backup and restore are the
     * only callers (plan/07-OPEN-QUESTIONS.md #53).
     *
     * A single `CopyObject`, never the SDK's `copy()` helper, for the
     * same reason `put()` avoids multipart: the helper switches to a
     * multipart copy for large objects, whose ETag is no longer the
     * plain MD5 callers compare against to confirm the copy.
     *
     * @return string the new object's ETag
     */
    public function copy(string $sourceBucket, string $sourceKey, string $objectKey, bool $public = false): string
    {
        $this->guard?->beforeWrite($this->bucket);

        $result = $this->client->copyObject([
            'Bucket' => $this->bucket,
            'Key' => $objectKey,
            'CopySource' => $sourceBucket . '/' . rawurlencode($sourceKey),
            'MetadataDirective' => 'COPY',
            // ACLs aren't copied with the object: a restored live file
            // has to be made public again, a backup copy stays private.
            'ACL' => $public ? 'public-read' : 'private',
        ]);

        return trim((string) ($result['CopyObjectResult']['ETag'] ?? ''), '"');
    }

    /**
     * The "folder" names directly under `$prefix` (S3 common prefixes,
     * returned without `$prefix` or the trailing slash) — used by backup
     * retention to find dated `archive/<date>/` folders without listing
     * every object inside them.
     *
     * @return array<int, string>
     */
    public function listFolders(string $prefix): array
    {
        $folders = [];

        $pages = $this->client->getPaginator('ListObjectsV2', [
            'Bucket' => $this->bucket,
            'Prefix' => $prefix,
            'Delimiter' => '/',
        ]);

        foreach ($pages as $page) {
            foreach ($page['CommonPrefixes'] ?? [] as $commonPrefix) {
                $folders[] = rtrim(substr((string) $commonPrefix['Prefix'], strlen($prefix)), '/');
            }
        }

        return $folders;
    }

    /**
     * Deletes every object whose key starts with `$prefix`. Refuses an
     * empty prefix — that would mean the whole bucket.
     */
    public function deletePrefix(string $prefix): void
    {
        if ($prefix === '') {
            throw new \InvalidArgumentException('Refusing to delete with an empty prefix.');
        }

        $this->guard?->beforeDelete($this->bucket);

        $this->client->deleteMatchingObjects($this->bucket, $prefix);
    }

    /**
     * Maps an AWS exception to a plain-language message, per
     * plan/05-ADMIN-UI.md §1 (no jargon) and plan/02-SAFETY.md rule 9
     * (never let a secret reach an error message). The SDK never puts
     * the secret key on the wire or in exception text, but this stays
     * deliberately conservative about what it echoes back regardless.
     */
    private function describeFailure(AwsException $exception): string
    {
        $code = (string) $exception->getAwsErrorCode();

        return match ($code) {
            'InvalidAccessKeyId' => __('The access key was not recognized. Double-check it against your DigitalOcean Spaces dashboard.', 'network-media-offload'),
            'SignatureDoesNotMatch' => __('The secret key does not match this access key. Double-check both against your DigitalOcean Spaces dashboard.', 'network-media-offload'),
            'NoSuchBucket' => sprintf(
                /* translators: %s: bucket name */
                __('No bucket named "%s" was found in this region.', 'network-media-offload'),
                $this->bucket
            ),
            'AccessDenied' => __('The connection worked, but these credentials do not have permission to access this bucket.', 'network-media-offload'),
            default => __('Could not connect to DigitalOcean Spaces with these settings. Check the region and bucket name.', 'network-media-offload'),
        };
    }
}
