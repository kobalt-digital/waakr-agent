<?php

namespace KobaltDigital\Waakr\Scheduling;

use Closure;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use KobaltDigital\Waakr\Delivery\Outbox;
use KobaltDigital\Waakr\Server;
use KobaltDigital\Waakr\Transport;
use Throwable;
use WeakMap;

/**
 * Sends Check-ins from the scheduler process itself, never from the queue,
 * so a Check-in arrives even when the workers are down.
 */
class ReportScheduledTasks
{
    public const CHECK_IN_PATH = 'api/agent/check-in';

    public const MESSAGE_MAX_LENGTH = 255;

    public const BACKGROUND_RUN_ID_SECONDS = 86400;

    public const TIME_FORMAT = 'Y-m-d\TH:i:s.vp';

    public const DUE_AGAIN_SOON_SECONDS = 120;

    /** @var WeakMap<Event, TaskRun> */
    private WeakMap $runs;

    public function __construct(
        private Transport $transport,
        private ScheduledTasks $tasks,
        private Repository $cache,
        private Outbox $outbox,
        private LastRuns $lastRuns,
    ) {
        $this->runs = new WeakMap;
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(): array
    {
        return [
            ScheduledTaskStarting::class => 'starting',
            ScheduledTaskFinished::class => 'finished',
            ScheduledTaskFailed::class => 'failed',
            ScheduledTaskSkipped::class => 'skipped',
            ScheduledBackgroundTaskFinished::class => 'backgroundFinished',
        ];
    }

    /**
     * The scheduler waits for every request, so a task that runs all the time
     * and was done in seconds last time leaves out its `start`. Its finish
     * tells the whole story.
     */
    public function starting(ScheduledTaskStarting $event): void
    {
        $this->safely(function () use ($event) {
            $run = TaskRun::new(startedAt: $this->now());

            $this->runs[$event->task] = $run;

            if ($event->task->runInBackground) {
                $this->cache->put($this->backgroundRunIdKey($event->task), $run->toArray(), self::BACKGROUND_RUN_ID_SECONDS);
            }

            $task = $this->tasks->find($event->task);

            if ($task === null) {
                $this->logUnnamedClosure($event->task);

                return;
            }

            $last = $this->isDueAgainSoon($event->task, $task) ? $this->lastRuns->of($event->task) : null;

            if ($last === null) {
                $this->sendStart($task, $run);

                return;
            }

            if ($last->unreported !== null) {
                $this->sendStart($task, $last->unreported);
            }

            if ($last->wasShort && $this->lastRuns->begin($event->task, $run, startLeftOut: true)) {
                return;
            }

            $this->sendStart($task, $run);

            $this->lastRuns->begin($event->task, $run, startLeftOut: false);
        });
    }

    /**
     * A command that exits non zero is followed by ScheduledTaskFailed, which
     * reports it. A background task has only been started when this fires;
     * `schedule:finish` reports it later. Any other task without an exit code
     * did not run: it found itself overlapping after it started.
     */
    public function finished(ScheduledTaskFinished $event): void
    {
        if ($event->task->runInBackground) {
            return;
        }

        $this->safely(function () use ($event) {
            if ($event->task->exitCode === null) {
                $this->finish($event->task, CheckInSignal::SKIPPED);

                return;
            }

            if ($event->task->exitCode !== 0) {
                return;
            }

            $this->finish($event->task, CheckInSignal::SUCCESS, wasShort: $event->runtime < LastRuns::SHORT_SECONDS);
        });
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $this->safely(fn () => $this->finish($event->task, CheckInSignal::FAIL, message: $event->exception->getMessage()));
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->safely(function () use ($event) {
            $skippedAt = $this->now();

            $task = $this->tasks->find($event->task);

            if ($task === null) {
                return;
            }

            if (! $event->task->runInBackground) {
                $this->sendStartLeftOut($event->task, $task);
            }

            $this->checkIn($task, CheckInSignal::SKIPPED, TaskRun::new(), $skippedAt);
        });
    }

    /**
     * Fires in the `schedule:finish` process that follows a background task,
     * so the run of the start comes from the cache.
     */
    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $this->safely(function () use ($event) {
            $run = TaskRun::fromStored($this->cache->pull($this->backgroundRunIdKey($event->task)));

            if ($run !== null) {
                $this->runs[$event->task] = $run;
            }

            $this->finish($event->task, $event->task->exitCode === 0 ? CheckInSignal::SUCCESS : CheckInSignal::FAIL);
        });
    }

    /**
     * Runs inside the host app's scheduler, so nothing may escape from here.
     */
    private function safely(Closure $report): void
    {
        if (! $this->transport->shouldSend()) {
            return;
        }

        try {
            $report();
        } catch (Throwable $exception) {
            Log::warning('Waakr Agent could not send a Check-in.', [
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * The run is remembered as finished only after its Check-in went out. When
     * the process is killed in between, its `start` is sent later on.
     */
    private function finish(Event $event, CheckInSignal $signal, bool $wasShort = false, ?string $message = null): void
    {
        $finishedAt = $this->now();

        $task = $this->tasks->find($event);

        if ($task === null) {
            return;
        }

        $exitCode = $signal === CheckInSignal::FAIL ? $event->exitCode : null;

        $run = $this->runs[$event] ?? TaskRun::new();

        $this->checkIn($task, $signal, $run, $finishedAt, $exitCode, $message);

        $this->lastRuns->finish($event, $run, $wasShort);
    }

    /**
     * A task may be skipped because its last run hangs or was killed and still
     * holds the lock. Every skip answers a run Waakr waits for, so without the
     * `start` that run left out Waakr would never hear of it. A run that began
     * just now, on another server, may still turn out short.
     */
    private function sendStartLeftOut(Event $event, ScheduledTask $task): void
    {
        $unreported = $this->lastRuns->of($event)?->unreported;

        if ($unreported === null || Date::parse($unreported->startedAt)->addSeconds(LastRuns::SHORT_SECONDS)->isFuture()) {
            return;
        }

        $this->sendStart($task, $unreported);

        $this->lastRuns->reported($event, $unreported);
    }

    /**
     * Whether the scheduler comes by this task again before anyone misses a
     * run that hangs. A rarer task always sends its `start`, and so does one
     * whose own grace would pass first.
     */
    private function isDueAgainSoon(Event $event, ScheduledTask $task): bool
    {
        if ($event->runInBackground) {
            return false;
        }

        if ($task->grace !== null && $task->grace * 60 <= self::DUE_AGAIN_SOON_SECONDS) {
            return false;
        }

        $now = Date::now()->setTimezone($task->timezone);

        try {
            $dueAgainAt = $event->nextRunDate($now);
        } catch (Throwable) {
            return false;
        }

        return $now->diffInSeconds($dueAgainAt) <= self::DUE_AGAIN_SOON_SECONDS;
    }

    private function sendStart(ScheduledTask $task, TaskRun $run): void
    {
        $this->checkIn($task, CheckInSignal::START, $run, $run->startedAt ?? $this->now());
    }

    private function checkIn(
        ScheduledTask $task,
        CheckInSignal $signal,
        TaskRun $run,
        string $occurredAt,
        ?int $exitCode = null,
        ?string $message = null,
    ): void {
        $payload = [
            'slug' => $task->slug,
            'signal' => $signal->value,
            'run_id' => $run->id,
            'cron' => $task->cron,
            'timezone' => $task->timezone,
            'overrides' => [
                'max_runtime' => $task->maxRuntime,
                'grace' => $task->grace,
            ],
            'exit_code' => $exitCode,
            'message' => $message === null ? null : Str::limit($message, self::MESSAGE_MAX_LENGTH - 3),
            'occurred_at' => $occurredAt,
            'started_at' => $signal === CheckInSignal::START ? null : $run->startedAt,
        ];

        if (! $this->transport->attempt(self::CHECK_IN_PATH, $payload)->undelivered()) {
            return;
        }

        $this->outbox->push($payload);
    }

    private function now(): string
    {
        return Date::now()->utc()->format(self::TIME_FORMAT);
    }

    private function backgroundRunIdKey(Event $event): string
    {
        return "pingpong-agent:run-id:{$event->mutexName()}:".Server::name();
    }

    /**
     * Once per run, at its start.
     */
    private function logUnnamedClosure(Event $event): void
    {
        if (! $this->tasks->isUnnamedClosure($event)) {
            return;
        }

        Log::info('Waakr Agent skipped a scheduled closure without a name. Give it one with ->name() to follow it in Waakr.');
    }
}
