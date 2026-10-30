<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use Aws\MockHandler;
use NetworkMediaOffload\Persistence\BucketState;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Services\BucketOwnership as O;
use NetworkMediaOffload\Storage\BucketWriteRefused;
use NetworkMediaOffload\Storage\OwnerMarker;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\WriteGuard;
use NetworkMediaOffload\Support\InstallFingerprint;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Safety Rule 13 (plan/12-STAGING-AND-DISASTER-RECOVERY.md Part B): the
 * pure state decision, the marker, the install fingerprint, and the
 * `SpacesClient` backstop that refuses a write before any request is sent.
 */
final class BucketOwnershipTest extends TestCase
{
    private const ME = 'aaaa1111';
    private const OTHER = 'bbbb2222';

    public function test_no_marker_yet_is_current(): void
    {
        $this->assertSame(O::CURRENT, O::evaluate(null, new BucketState('b'), self::ME));
    }

    public function test_a_marker_at_or_below_this_databases_sequence_is_current(): void
    {
        $this->assertSame(O::CURRENT, O::evaluate($this->marker(self::ME, 5), new BucketState('b', sequence: 5), self::ME));
        $this->assertSame(O::CURRENT, O::evaluate($this->marker(self::ME, 4), new BucketState('b', sequence: 5), self::ME));
    }

    public function test_a_marker_ahead_of_this_database_means_behind(): void
    {
        // Live wrote to the bucket after this database was taken.
        $this->assertSame(O::BEHIND, O::evaluate($this->marker(self::ME, 6), new BucketState('b', sequence: 5), self::ME));
    }

    public function test_once_behind_it_stays_behind_until_marked_current(): void
    {
        // Pushing while behind raises the sequence past the marker's, but
        // the database is still older than the bucket.
        $this->assertSame(O::BEHIND, O::evaluate($this->marker(self::ME, 7), new BucketState('b', sequence: 7, behindSince: '2026-10-30 10:00:00'), self::ME));
    }

    public function test_a_marker_naming_another_install_is_a_conflict_whatever_the_sequence(): void
    {
        $this->assertSame(O::CONFLICT, O::evaluate($this->marker(self::OTHER, 1), new BucketState('b', sequence: 9), self::ME));
    }

    public function test_the_marker_survives_a_round_trip_and_garbage_reads_as_no_marker(): void
    {
        $marker = OwnerMarker::fromJson($this->marker(self::ME, 3)->toJson());

        $this->assertSame([self::ME, 3, 'example.com (web1)'], [$marker->fingerprint, $marker->sequence, $marker->label]);
        $this->assertNull(OwnerMarker::fromJson('not json'));
        $this->assertNull(OwnerMarker::fromJson('{"fingerprint":"","sequence":1}'));
        $this->assertNull(OwnerMarker::fromJson('{"fingerprint":"x","sequence":"1"}'));
        $this->assertNull(OwnerMarker::fromJson(null));
    }

    public function test_the_marker_key_can_never_collide_with_a_generated_key(): void
    {
        $this->assertStringStartsWith('.', OwnerMarker::KEY);
    }

    public function test_the_fingerprint_changes_with_the_connection_prefix_path_or_install_id_but_not_the_domain(): void
    {
        $base = InstallFingerprint::hash('localhost', 'wp', 'user', 'wp_', '/var/www/html/', null);

        $this->assertNotSame($base, InstallFingerprint::hash('localhost', 'wp_staging', 'user', 'wp_', '/var/www/html/', null));
        $this->assertNotSame($base, InstallFingerprint::hash('localhost', 'wp', 'user', 'stg_', '/var/www/html/', null));
        $this->assertNotSame($base, InstallFingerprint::hash('db.internal', 'wp', 'user', 'wp_', '/var/www/html/', null));
        $this->assertNotSame($base, InstallFingerprint::hash('localhost', 'wp', 'user', 'wp_', '/var/www/staging/', null));
        $this->assertNotSame($base, InstallFingerprint::hash('localhost', 'wp', 'user', 'wp_', '/var/www/html/', 'live'));
        // Formatting that doesn't change which install it is.
        $this->assertSame($base, InstallFingerprint::hash(' LOCALHOST ', 'wp', 'user', 'wp_', '/var/www/html', null));
        $this->assertSame(64, strlen($base));
        $this->assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', InstallFingerprint::shortId($base));
    }

    public function test_every_bucket_write_asks_the_guard_first_and_a_refusal_sends_nothing(): void
    {
        $guard = new class () implements WriteGuard {
            /** @var array<int, string> */
            public array $asked = [];

            public function beforeWrite(string $bucket): void
            {
                $this->asked[] = 'write ' . $bucket;

                throw new BucketWriteRefused($bucket, O::COPY);
            }

            public function beforeDelete(string $bucket): void
            {
                $this->asked[] = 'delete ' . $bucket;

                throw new BucketWriteRefused($bucket, O::BEHIND);
            }
        };
        // An empty mock queue: any request actually sent would fail with
        // a different exception.
        $handler = new MockHandler();
        $client = new SpacesClient('https://nyc3.digitaloceanspaces.com', 'nyc3', 'key', 'secret', 'live-bucket', ['handler' => $handler], $guard);
        $local = (string) tempnam(sys_get_temp_dir(), 'nmo');

        $attempts = [
            static fn () => $client->put('k', $local, 'text/plain'),
            static fn () => $client->copy('backup', 'k', 'k'),
            static fn () => $client->delete('k'),
            static fn () => $client->deletePrefix('archive/2026-01-01/'),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('The write was not refused.');
            } catch (BucketWriteRefused) {
            }
        }

        @unlink($local);
        $this->assertSame(['write live-bucket', 'write live-bucket', 'delete live-bucket', 'delete live-bucket'], $guard->asked);
        $this->assertSame(0, $handler->count());
    }

    public function test_a_copy_claims_only_jobs_that_never_write_to_a_bucket(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        (new MediaJobRepository())->claimBatch(5, ['remove_local_copy', 'pull_attachment']);

        $this->assertStringContainsString("AND job_type IN ('remove_local_copy','pull_attachment')", $wpdb->queries[0]);
        $this->assertSame([], (new MediaJobRepository())->claimBatch(5, []));
    }

    public function test_a_released_job_gets_its_attempt_back_and_waits_only_if_this_worker_still_holds_it(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        (new MediaJobRepository())->release(12, 'token-1', 300, 'Waiting');

        $sql = $wpdb->queries[0];
        $this->assertStringContainsString("status = 'pending'", $sql);
        $this->assertStringContainsString('attempts = GREATEST(attempts, 1) - 1', $sql);
        $this->assertStringContainsString("last_error_code = 'waiting_for_owner'", $sql);
        $this->assertStringContainsString("WHERE id = 12 AND lock_token = 'token-1'", $sql);
    }

    private function marker(string $fingerprint, int $sequence): OwnerMarker
    {
        return new OwnerMarker($fingerprint, $sequence, 'example.com (web1)', '2026-10-30 12:00:00');
    }
}
