<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaJobRepository;
use NetworkMediaOffload\Queue\JobDispatcher;
use NetworkMediaOffload\Support\RunState;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drives the network settings screen's "Process queue now" button.
 * Unlike the other three batch popups, there is no admin-selected list
 * of candidates here — this doesn't create any new jobs, it just runs
 * the same dispatcher the cron schedule uses, repeatedly, until nothing
 * is left `pending` network-wide or the admin stops watching. Stop
 * here only ever means "stop polling from this popup" — it never
 * cancels a job, since every job it processes already existed before
 * this popup opened (queued by an upload, an edit, or one of the other
 * batch flows) and isn't this popup's to cancel.
 */
final class QueueDrainService
{
    private const STATE_KEY = 'network_media_offload_queue_drain';
    private const STATE_TTL = DAY_IN_SECONDS;

    public function __construct(
        private readonly JobDispatcher $dispatcher = new JobDispatcher(),
        private readonly MediaJobRepository $jobs = new MediaJobRepository()
    ) {
    }

    /**
     * @return array{processed: int, remaining: int, done: bool}
     */
    public function start(): array
    {
        RunState::set(self::STATE_KEY, ['processed' => 0], self::STATE_TTL);

        return $this->tick() ?? ['processed' => 0, 'remaining' => $this->jobs->countPending(), 'done' => true];
    }

    /**
     * @return array{processed: int, remaining: int, done: bool}|null
     */
    public function tick(): ?array
    {
        $state = RunState::get(self::STATE_KEY);

        if ($state === false) {
            return null;
        }

        $state['processed'] += $this->dispatcher->dispatch();
        $remaining = $this->jobs->countPending();
        // Jobs held back for the bucket's owner wait with a later due
        // time, so they count as remaining without keeping this running.
        $done = $this->jobs->countDuePending() === 0;

        if ($done) {
            RunState::delete(self::STATE_KEY);
        } else {
            RunState::set(self::STATE_KEY, $state, self::STATE_TTL);
        }

        return ['processed' => $state['processed'], 'remaining' => $remaining, 'done' => $done];
    }

    /**
     * @return array{processed: int, remaining: int, done: bool}
     */
    public function stop(): array
    {
        $state = RunState::get(self::STATE_KEY);
        RunState::delete(self::STATE_KEY);

        return [
            'processed' => $state !== false ? $state['processed'] : 0,
            'remaining' => $this->jobs->countPending(),
            'done' => true,
        ];
    }
}
