<?php

namespace KobaltDigital\Waakr\Scheduling;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Repository;
use KobaltDigital\Waakr\Server;
use Throwable;
use WeakMap;

/**
 * Remembers in the cache which run of a task began last and which finished
 * last. When those are the same and it was short, the next run can leave out
 * its `start`. When they differ, the one that began hangs or was killed, and
 * its `start` can still be sent.
 *
 * Both are entries of their own, so a run that finishes never writes over
 * what is known of one that began after it.
 *
 * In the cache and not on disk: the lock of `withoutOverlapping` lives there
 * too, and while that outlives its process every next run is skipped.
 *
 * A cache that fails remembers nothing, and the run sends its `start`. That is
 * not logged: it would be a line for every run of every task. It is not asked
 * again in this process either, so a cache that blocks before it fails holds
 * up the scheduler once and not once per task.
 */
class LastRuns
{
    public const SHORT_SECONDS = 5;

    public const REMEMBERED_SECONDS = 86400;

    /** @var WeakMap<Event, bool> Whether the run this process began left out its start. */
    private WeakMap $startsLeftOut;

    private bool $hasCacheFailed = false;

    public function __construct(private Repository $cache)
    {
        $this->startsLeftOut = new WeakMap;
    }

    /**
     * Null when the cache cannot be read.
     */
    public function of(Event $event): ?LastRun
    {
        if ($this->hasCacheFailed) {
            return null;
        }

        $beganKey = $this->key('began', $event);
        $finishedKey = $this->key('finished', $event);

        try {
            $stored = [...$this->cache->getMultiple([$beganKey, $finishedKey])];
        } catch (Throwable) {
            $this->hasCacheFailed = true;

            return null;
        }

        $began = $stored[$beganKey] ?? null;
        $finished = $stored[$finishedKey] ?? null;

        $run = TaskRun::fromStored($began);

        if ($run === null || ! is_array($began)) {
            return new LastRun(unreported: null, wasShort: false);
        }

        if (is_array($finished) && ($finished['id'] ?? null) === $run->id) {
            return new LastRun(unreported: null, wasShort: ($finished['short'] ?? false) === true);
        }

        return new LastRun(
            unreported: ($began['start_left_out'] ?? false) === true ? $run : null,
            wasShort: false,
        );
    }

    public function begin(Event $event, TaskRun $run, bool $startLeftOut): bool
    {
        if (! $this->rememberBegan($event, $run, $startLeftOut)) {
            return false;
        }

        $this->startsLeftOut[$event] = $startLeftOut;

        return true;
    }

    /**
     * The `start` this run left out has been sent after all.
     */
    public function reported(Event $event, TaskRun $run): void
    {
        $this->rememberBegan($event, $run, startLeftOut: false);
    }

    /**
     * A run that sent its `start` and was not short needs no record: the one
     * after it sends its `start` either way.
     */
    public function finish(Event $event, TaskRun $run, bool $wasShort): void
    {
        $startLeftOut = $this->startsLeftOut[$event] ?? null;

        unset($this->startsLeftOut[$event]);

        if ($startLeftOut === null || (! $startLeftOut && ! $wasShort)) {
            return;
        }

        $this->put($this->key('finished', $event), ['id' => $run->id, 'short' => $wasShort]);
    }

    private function rememberBegan(Event $event, TaskRun $run, bool $startLeftOut): bool
    {
        return $this->put($this->key('began', $event), [...$run->toArray(), 'start_left_out' => $startLeftOut]);
    }

    /**
     * @param  array<string, bool|string|null>  $value
     */
    private function put(string $key, array $value): bool
    {
        if ($this->hasCacheFailed) {
            return false;
        }

        try {
            $isKept = $this->cache->put($key, $value, self::REMEMBERED_SECONDS);
        } catch (Throwable) {
            $isKept = false;
        }

        $this->hasCacheFailed = ! $isKept;

        return $isKept;
    }

    /**
     * Every server remembers its own runs. Only a task that never overlaps
     * with itself is remembered once for all servers, as its lock is: the
     * server that comes by next may be a new container, skipped for a run
     * that died with the old one.
     */
    private function key(string $what, Event $event): string
    {
        $key = "pingpong-agent:{$what}:{$event->mutexName()}";

        return $event->withoutOverlapping ? $key : "{$key}:".Server::name();
    }
}
