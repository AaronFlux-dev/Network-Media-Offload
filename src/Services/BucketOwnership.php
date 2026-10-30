<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\BucketState;
use NetworkMediaOffload\Persistence\BucketStateRepository;
use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Storage\BucketWriteRefused;
use NetworkMediaOffload\Storage\OwnerMarker;
use NetworkMediaOffload\Storage\SpacesClient;
use NetworkMediaOffload\Storage\SpacesEndpoint;
use NetworkMediaOffload\Storage\WriteGuard;
use NetworkMediaOffload\Support\InstallFingerprint;
use NetworkMediaOffload\Support\NamedLock;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Safety Rule 13: only the owning install changes a bucket. A copy of the
 * database (staging, a local copy) never writes to one, and the owner,
 * running on a database older than the bucket, never deletes from it
 * until an audit has reconciled the two. See
 * plan/12-STAGING-AND-DISASTER-RECOVERY.md Part B.
 *
 * Two records decide it. The database names its owner
 * (`owner_fingerprint`), so a copy knows it is one without a bucket call.
 * Each bucket holds a marker (`OwnerMarker`) naming its owner and a
 * sequence raised by every request that writes to it, so a database
 * older than the bucket finds the marker ahead of its own sequence.
 *
 * Services check `isBlocked()` before starting work, so blocked work is
 * never started and never uses up a retry. `SpacesClient` asks
 * `beforeWrite()`/`beforeDelete()` before every write as the backstop,
 * and the first write to a bucket in a request raises the sequence.
 */
final class BucketOwnership implements WriteGuard
{
    // Install level.
    public const OWNER = 'owner';
    public const COPY = 'copy';
    public const UNCLAIMED = 'unclaimed';

    // Bucket level, for an owner.
    public const CURRENT = 'current';
    public const BEHIND = 'behind';
    public const CONFLICT = 'conflict';
    public const UNREACHABLE = 'unreachable';

    private const MARKER_LOCK_WAIT_SECONDS = 5;
    // Taking over from an owner that wrote this recently needs the network
    // domain typed: that install is probably still running.
    private const RECENT_OWNER_HOURS = 24;

    private static ?self $instance = null;

    private ?string $fingerprint = null;

    /** @var array<string, string> state per bucket, for this request */
    private array $states = [];

    /** @var array<string, true> buckets whose marker this request has raised */
    private array $raised = [];

    /** @var array<string, OwnerMarker|\Throwable|null> each marker as read this request */
    private array $markers = [];

    /** @var array<string, SpacesClient> */
    private array $markerClients = [];

    private bool $checkedAll = false;

    /**
     * @param (\Closure(NetworkSettings, string): SpacesClient)|null $markerClientFactory
     *     only passed by tests; defaults to an unguarded client
     */
    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BucketStateRepository $bucketStates = new BucketStateRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository(),
        private readonly ?\Closure $markerClientFactory = null
    ) {
    }

    /**
     * One per request, so the marker is read once per bucket and raised
     * once per bucket no matter how many clients write.
     */
    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Forgets everything cached for this request: tests acting as another
     * install, and the admin actions below, which change the answer.
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint ??= InstallFingerprint::compute();
    }

    /**
     * From the database alone: no bucket call.
     */
    public function installState(): string
    {
        $owner = $this->networkSettings->get()->ownerFingerprint;

        if ($owner === '') {
            return self::UNCLAIMED;
        }

        return hash_equals($owner, $this->fingerprint()) ? self::OWNER : self::COPY;
    }

    /**
     * COPY or UNCLAIMED for a non-owner install. For the owner, the
     * bucket's marker is read once per request.
     */
    public function state(string $bucket): string
    {
        $install = $this->installState();

        if ($install !== self::OWNER) {
            return $install;
        }

        if (isset($this->states[$bucket])) {
            return $this->states[$bucket];
        }

        try {
            $marker = $this->readMarker($bucket);
        } catch (\Throwable) {
            return $this->states[$bucket] = self::UNREACHABLE;
        }

        return $this->states[$bucket] = $this->record($bucket, $marker);
    }

    /**
     * Whether ownership forbids this. An unreachable bucket isn't blocked
     * here: the work is tried and fails as a connection failure, the same
     * as before Phase 8 (E8), and the write itself is still refused.
     */
    public function isBlocked(string $bucket, bool $deletes): bool
    {
        $state = $this->state($bucket);

        return in_array($state, [self::COPY, self::UNCLAIMED, self::CONFLICT], true)
            || ($deletes && $state === self::BEHIND);
    }

    /**
     * Why this install may not do this, in plain language, or null when
     * it may. One message per state, shared by every screen and service
     * that refuses work.
     */
    public function refusal(string $bucket, bool $deletes): ?string
    {
        if (! $this->isBlocked($bucket, $deletes)) {
            return null;
        }

        return match ($this->state($bucket)) {
            self::COPY => __('This site is running on a copy of the live database (staging, a local copy, or a backup restored on another server), so it never changes the buckets. Do this on the live site.', 'network-media-offload'),
            self::UNCLAIMED => __('No install has claimed this network\'s buckets yet, so nothing is uploaded or deleted. A network admin claims them on the Network Media Offload network screen, on the live site only.', 'network-media-offload'),
            self::CONFLICT => sprintf(
                /* translators: %s: bucket name */
                __('Another install now owns the bucket "%s", so this one changes nothing in it. See the Network Media Offload network screen.', 'network-media-offload'),
                $bucket
            ),
            default => sprintf(
                /* translators: %s: bucket name */
                __('This database is older than the bucket "%s" (a restored backup, or a staging site pushed to live). Uploads still go to the bucket, but deletes, backups and restores wait until "Audit all sites using this bucket" has run and a network admin has marked this database as current.', 'network-media-offload'),
                $bucket
            ),
        };
    }

    /**
     * The first refusal among several buckets, for work that spans them
     * (the backup sweep and a restore delete from live buckets and the
     * backup bucket).
     *
     * @param array<int, string> $buckets
     */
    public function firstRefusal(array $buckets, bool $deletes): ?string
    {
        foreach (array_unique(array_filter($buckets, static fn (string $name) => $name !== '')) as $bucket) {
            $refusal = $this->refusal($bucket, $deletes);

            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The pure decision, for one bucket of an owner install. A marker
     * naming another install wins; a marker ahead of this database means
     * live wrote to the bucket after this database was taken; and once
     * found behind, it stays behind until an admin marks it current.
     */
    public static function evaluate(?OwnerMarker $marker, BucketState $row, string $fingerprint): string
    {
        if ($marker !== null && ! hash_equals($marker->fingerprint, $fingerprint)) {
            return self::CONFLICT;
        }

        if (($marker !== null && $marker->sequence > $row->sequence) || $row->behindSince !== null) {
            return self::BEHIND;
        }

        return self::CURRENT;
    }

    public function beforeWrite(string $bucket): void
    {
        if (isset($this->raised[$bucket])) {
            return;
        }

        $state = $this->state($bucket);

        if (in_array($state, [self::COPY, self::UNCLAIMED, self::CONFLICT], true)) {
            throw new BucketWriteRefused($bucket, $state);
        }

        $this->raiseMarker($bucket);
    }

    public function beforeDelete(string $bucket): void
    {
        if ($this->state($bucket) === self::BEHIND) {
            throw new BucketWriteRefused($bucket, self::BEHIND);
        }

        $this->beforeWrite($bucket);

        if ($this->states[$bucket] === self::BEHIND) {
            throw new BucketWriteRefused($bucket, self::BEHIND);
        }
    }

    /**
     * B3: under a per-bucket lock, read the marker fresh, decide again,
     * raise this database's sequence first and then the marker's. A crash
     * between the two leaves the database ahead, which is harmless; the
     * reverse order would make the owner flag itself as behind. If the
     * marker can't be written, nothing is written to the bucket.
     */
    private function raiseMarker(string $bucket): void
    {
        $lock = 'owner_marker_' . $bucket;

        if (! NamedLock::acquire($lock, self::MARKER_LOCK_WAIT_SECONDS)) {
            throw new BucketWriteRefused($bucket, 'busy');
        }

        try {
            $marker = $this->readMarker($bucket, true);
            $row = $this->bucketStates->get($bucket);
            $state = $this->states[$bucket] = $this->record($bucket, $marker);

            if ($state === self::CONFLICT) {
                throw new BucketWriteRefused($bucket, $state);
            }

            if ($marker === null && $row->sequence > 0) {
                $this->noticeIfBucketEmptied($bucket);
            }

            $next = max($row->sequence, $marker?->sequence ?? 0) + 1;
            $this->bucketStates->saveSequence($bucket, $next);
            $this->writeMarker($bucket, new OwnerMarker($this->fingerprint(), $next, $this->label(), gmdate('Y-m-d H:i:s')));
            $this->raised[$bucket] = true;
        } finally {
            NamedLock::release($lock);
        }
    }

    /**
     * E5/E6: a marker this database wrote before is gone. If the most
     * recently verified file is gone too, the bucket was probably emptied
     * or re-created, and the screen says to run the audit.
     */
    private function noticeIfBucketEmptied(string $bucket): void
    {
        $latest = $this->objectFiles->findLatestVerifiedInBucket($bucket);

        if ($latest !== null && $this->markerClient($bucket)->head($latest->objectKey) === null) {
            $this->bucketStates->markMarkerLost($bucket);
        }
    }

    private function record(string $bucket, ?OwnerMarker $marker): string
    {
        $row = $this->bucketStates->get($bucket);
        $state = self::evaluate($marker, $row, $this->fingerprint());

        $this->bucketStates->recordCheck(
            $bucket,
            $state === self::CONFLICT ? ($marker->label !== '' ? $marker->label : InstallFingerprint::shortId($marker->fingerprint)) : null,
            $marker !== null && $marker->writtenAt !== '' ? $marker->writtenAt : null
        );

        if ($state === self::BEHIND && $row->behindSince === null) {
            $this->bucketStates->markBehind($bucket);
        }

        return $state;
    }

    /**
     * "Claim these buckets for this install", on an unclaimed network.
     *
     * @return string|null why it didn't happen
     */
    public function claim(): ?string
    {
        if ($this->installState() !== self::UNCLAIMED) {
            return __('This network already has an owner. Reload this page.', 'network-media-offload');
        }

        $this->networkSettings->saveOwnerFingerprint($this->fingerprint());
        $this->forget();
        $this->checkAll();

        return null;
    }

    /**
     * B6 silent adoption: an unclaimed database whose buckets' markers
     * already name this install. Happens when live claimed first and a
     * database from before Phase 8 was then restored or pushed onto it.
     * Any marker naming another install stops it.
     */
    public function adoptIfMarkersNameThisInstall(): bool
    {
        if ($this->installState() !== self::UNCLAIMED) {
            return false;
        }

        $namesThisInstall = false;

        foreach ($this->knownBuckets() as $bucket) {
            try {
                $marker = $this->readMarker($bucket);
            } catch (\Throwable) {
                continue;
            }

            if ($marker === null) {
                continue;
            }

            if (! hash_equals($marker->fingerprint, $this->fingerprint())) {
                return false;
            }

            $namesThisInstall = true;
        }

        if ($namesThisInstall) {
            $this->networkSettings->saveOwnerFingerprint($this->fingerprint());
            $this->forget();
        }

        return $namesThisInstall;
    }

    /**
     * The owner that last wrote a bucket, if it's another install and it
     * wrote within the last day. Taking over from it needs the network
     * domain typed.
     */
    public function recentOtherOwner(): ?OwnerMarker
    {
        foreach ($this->knownBuckets() as $bucket) {
            try {
                $marker = $this->readMarker($bucket);
            } catch (\Throwable) {
                continue;
            }

            if ($marker !== null
                && ! hash_equals($marker->fingerprint, $this->fingerprint())
                && strtotime($marker->writtenAt . ' UTC') > time() - self::RECENT_OWNER_HOURS * HOUR_IN_SECONDS
            ) {
                return $marker;
            }
        }

        return null;
    }

    /**
     * "Make this the live install", for a real move (a new server, a new
     * host) or a Conflict. Each marker naming another install is rewritten
     * to name this one, keeping its sequence, so a database older than the
     * bucket is still found behind afterwards. The old install becomes
     * Conflict on its next request and writes nothing.
     *
     * @return string|null why it didn't happen
     */
    public function takeOver(string $typedDomain): ?string
    {
        if ($this->recentOtherOwner() !== null && strtolower(trim($typedDomain)) !== strtolower($this->networkDomain())) {
            return __('Type this network\'s domain exactly to confirm. Another install wrote to these buckets within the last day, so it is probably still running.', 'network-media-offload');
        }

        foreach ($this->knownBuckets() as $bucket) {
            try {
                $marker = $this->readMarker($bucket);

                if ($marker !== null && ! hash_equals($marker->fingerprint, $this->fingerprint())) {
                    $this->writeMarker($bucket, new OwnerMarker($this->fingerprint(), $marker->sequence, $this->label(), gmdate('Y-m-d H:i:s')));
                }
            } catch (\Throwable) {
                return sprintf(
                    /* translators: %s: bucket name */
                    __('The bucket "%s" could not be reached, so nothing was changed. Check the connection and try again.', 'network-media-offload'),
                    $bucket
                );
            }
        }

        $this->networkSettings->saveOwnerFingerprint($this->fingerprint());
        $this->bucketStates->clearConflicts();
        $this->forget();
        $this->checkAll();

        return null;
    }

    /**
     * "Mark this database as current": only after an audit of the bucket
     * was started since it was found behind, and every audit job from it
     * finished without failing.
     *
     * @return string|null why it didn't happen
     */
    public function markCurrent(string $bucket): ?string
    {
        if ($this->state($bucket) !== self::BEHIND) {
            return __('This bucket is not waiting to be marked current. Reload this page.', 'network-media-offload');
        }

        if (! $this->auditFinishedSinceBehind($bucket)) {
            return __('Run "Audit all sites using this bucket" first, and wait until it has finished without failures.', 'network-media-offload');
        }

        try {
            $marker = $this->readMarker($bucket, true);
        } catch (\Throwable) {
            return __('The bucket could not be reached. Try again.', 'network-media-offload');
        }

        $this->bucketStates->markCurrent($bucket, max($this->bucketStates->get($bucket)->sequence, $marker?->sequence ?? 0));
        $this->forget();

        return null;
    }

    public function auditFinishedSinceBehind(string $bucket): bool
    {
        $row = $this->bucketStates->get($bucket);

        return $row->behindSince !== null
            && $row->auditStartedAt !== null
            && strcmp($row->auditStartedAt, $row->behindSince) >= 0
            && $this->jobs->countUnfinishedAuditsInBucketSince($bucket, $row->auditStartedAt) === 0;
    }

    public function recordAuditStarted(string $bucket): void
    {
        $this->bucketStates->markAuditStarted($bucket);
    }

    /**
     * Reads every known bucket's marker and records what it says. Run by
     * the hourly cron and when the network screen loads, so a database
     * that went behind is flagged even if nothing tries to write. Never
     * writes to a bucket.
     */
    public function checkAll(): void
    {
        // Once per request: the network screen's notices and the screen
        // itself both ask, and each marker read is a bucket request.
        if ($this->checkedAll) {
            return;
        }

        $this->checkedAll = true;

        if ($this->installState() === self::UNCLAIMED) {
            $this->adoptIfMarkersNameThisInstall();
        }

        if ($this->installState() !== self::OWNER) {
            return;
        }

        foreach ($this->knownBuckets() as $bucket) {
            unset($this->states[$bucket]);
            $this->state($bucket);
        }
    }

    /**
     * Every bucket this network writes to: those holding tracked files,
     * the configured live buckets, and the backup bucket.
     *
     * @return array<int, string>
     */
    public function knownBuckets(): array
    {
        $settings = $this->networkSettings->get();
        $buckets = $this->objectFiles->bucketsInUse();

        if ($settings->bucketMode === 'dedicated') {
            foreach ($this->siteSettings->getAllForNetwork() as $site) {
                $buckets[] = $site->dedicatedBucketName;
            }
        } else {
            $buckets[] = $settings->sharedBucketName;
        }

        $buckets[] = $settings->backupBucketName;
        $buckets = array_values(array_unique(array_filter($buckets, static fn (string $name) => $name !== '')));
        sort($buckets);

        return $buckets;
    }

    /**
     * Network domain and server hostname: for messages only, never for
     * deciding anything (B1).
     */
    public function label(): string
    {
        return $this->networkDomain() . ' (' . (gethostname() ?: '?') . ')';
    }

    public function networkDomain(): string
    {
        $network = function_exists('get_network') ? get_network() : null;

        return $network !== null ? (string) $network->domain : '';
    }

    /**
     * Read once per request per bucket, unreachable included (each read is
     * a bucket request). `$fresh` for the moments that decide a write:
     * the handshake and "mark current".
     */
    private function readMarker(string $bucket, bool $fresh = false): ?OwnerMarker
    {
        if ($fresh || ! array_key_exists($bucket, $this->markers)) {
            try {
                $this->markers[$bucket] = OwnerMarker::fromJson($this->markerClient($bucket)->readOwnerMarker());
            } catch (\Throwable $exception) {
                $this->markers[$bucket] = $exception;
            }
        }

        if ($this->markers[$bucket] instanceof \Throwable) {
            throw $this->markers[$bucket];
        }

        return $this->markers[$bucket];
    }

    private function writeMarker(string $bucket, OwnerMarker $marker): void
    {
        $this->markerClient($bucket)->writeOwnerMarker($marker->toJson());
        $this->markers[$bucket] = $marker;
    }

    /**
     * Unguarded: the marker is what the guard itself relies on.
     */
    private function markerClient(string $bucket): SpacesClient
    {
        if (isset($this->markerClients[$bucket])) {
            return $this->markerClients[$bucket];
        }

        $settings = $this->networkSettings->get();

        return $this->markerClients[$bucket] = $this->markerClientFactory !== null
            ? ($this->markerClientFactory)($settings, $bucket)
            : new SpacesClient(
                SpacesEndpoint::forRegion($settings->region),
                $settings->region,
                $settings->accessKey,
                $settings->secretKey,
                $bucket
            );
    }

    private function forget(): void
    {
        $this->states = [];
        $this->raised = [];
        $this->markers = [];
        $this->checkedAll = false;
    }
}
