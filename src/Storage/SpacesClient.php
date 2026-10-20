<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Thin wrapper around the AWS S3 SDK, pointed at a DigitalOcean Spaces
 * endpoint. Business logic (what to push, when, retries) lives in
 * Services, not here — this class only knows how to talk to one
 * bucket.
 *
 * put()/head()/delete() aren't called anywhere yet in Phase 1 — only
 * testConnection() is, from the network settings screen. They're built
 * now, per plan/06-ROADMAP.md's Phase 1 scope, because Phase 2's
 * PushAttachmentService is the thing that will call them next.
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

    public function __construct(
        string $endpoint,
        string $region,
        string $accessKey,
        string $secretKey,
        string $bucket
    ) {
        $this->bucket = $bucket;

        $this->client = new S3Client([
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
