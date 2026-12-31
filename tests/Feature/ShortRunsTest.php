<?php

use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use KobaltDigital\Waakr\Delivery\Outbox;
use KobaltDigital\Waakr\Scheduling\ReportScheduledTasks;

const SHORT_RUN_CHECK_IN_URL = 'https://ping.waakr.com/api/agent/check-in';

/**
 * A day of schedulers on several servers, as their events tell it. The
 * released Agent sends a `start` and a finish for each run at the moment they
 * happen, so `released()` is also what it tells Waakr.
 */
class SchedulerDay
{
    /** @var array<int, array{began: string, ended: ?string, signal: ?string}> */
    private array $runs = [];

    /** @var array<int, int> */
    private array $runOfTask = [];

    private int $skips = 0;

    public function at(string $time, string $server = 'web-1'): self
    {
        Date::setTestNow(Date::parse("2026-11-12 {$time}", 'UTC'));

        $GLOBALS['fakeHostname'] = $server;

        return $this;
    }

    public function begin(Event $task): void
    {
        $this->runs[] = ['began' => $this->now(), 'ended' => null, 'signal' => null];
        $this->runOfTask[spl_object_id($task)] = array_key_last($this->runs);

        event(new ScheduledTaskStarting($task));
    }

    public function finish(Event $task, float $seconds = 1.0, int $exitCode = 0): void
    {
        $this->end($task, $exitCode === 0 ? 'success' : 'fail');

        $task->exitCode = $exitCode;

        event(new ScheduledTaskFinished($task, $seconds));

        if ($exitCode !== 0) {
            event(new ScheduledTaskFailed($task, new Exception('Failed')));
        }
    }

    public function overlap(Event $task): void
    {
        $this->end($task, 'skipped');

        $task->exitCode = null;

        event(new ScheduledTaskFinished($task, 0.0));
    }

    public function skip(Event $task): void
    {
        $this->skips++;

        event(new ScheduledTaskSkipped($task));
    }

    /** Begins and finishes a run of the given length, and moves the clock along. */
    public function run(Event $task, float $seconds = 1.0, int $exitCode = 0): void
    {
        $this->begin($task);

        Date::setTestNow(Date::now()->addMilliseconds((int) ($seconds * 1000)));

        $this->finish($task, $seconds, $exitCode);
    }

    /**
     * Every run with when it began, when it ended and how.
     *
     * @return array<int, array{began: ?string, ended: ?string, signal: ?string}>
     */
    public function released(): array
    {
        return $this->sorted($this->runs);
    }

    /**
     * The same, read from the Check-ins Waakr received.
     *
     * @return array<int, array{began: ?string, ended: ?string, signal: ?string}>
     */
    public function received(): array
    {
        $runs = [];

        foreach (receivedByWaakr() as $checkIn) {
            $run = $runs[$checkIn['run_id']] ?? ['began' => null, 'ended' => null, 'signal' => null];

            $runs[$checkIn['run_id']] = $checkIn['signal'] === 'start'
                ? [...$run, 'began' => $checkIn['occurred_at']]
                : ['began' => $run['began'] ?? $checkIn['started_at'], 'ended' => $checkIn['occurred_at'], 'signal' => $checkIn['signal']];
        }

        $began = array_filter($runs, fn (array $run) => $run['began'] !== null);

        expect(count($runs) - count($began))->toBe($this->skips);

        return $this->sorted($began);
    }

    private function end(Event $task, string $signal): void
    {
        $run = $this->runOfTask[spl_object_id($task)];

        $this->runs[$run] = [...$this->runs[$run], 'ended' => $this->now(), 'signal' => $signal];
    }

    private function now(): string
    {
        return Date::now()->utc()->format('Y-m-d\TH:i:s.vp');
    }

    /**
     * @param  array<array-key, array{began: ?string, ended: ?string, signal: ?string}>  $runs
     * @return array<int, array{began: ?string, ended: ?string, signal: ?string}>
     */
    private function sorted(array $runs): array
    {
        return collect($runs)->sortBy([['began', 'asc'], ['ended', 'asc']])->values()->all();
    }
}

beforeEach(function () {
    config()->set('waakr-agent.key', 'waakr_agent_test');

    Http::fake(['https://ping.waakr.com/*' => Http::response()]);

    $this->day = (new SchedulerDay)->at('09:00:00.250');
});

afterEach(function () {
    unset($GLOBALS['fakeHostname']);
});

/** A task of its own object, as every scheduler process has. */
function scheduledTask(string $cron = '* * * * *'): Event
{
    return app(Schedule::class)->command('queue:prune')->cron($cron);
}

/**
 * @return array<int, array<string, mixed>>
 */
function receivedByWaakr(): array
{
    return Http::recorded(fn ($request) => $request->url() === SHORT_RUN_CHECK_IN_URL)
        ->map(fn (array $pair) => $pair[0]->data())
        ->values()
        ->all();
}

/**
 * @return array<int, string>
 */
function receivedSignals(int $skip = 0): array
{
    return array_slice(array_column(receivedByWaakr(), 'signal'), $skip);
}

it('reports a run in one Check-in once the last one was done in seconds', function () {
    $task = scheduledTask();

    foreach (['09:00:00.250', '09:01:00.250', '09:02:00.250'] as $time) {
        $this->day->at($time)->run($task, seconds: 1.5);
    }

    expect(receivedSignals())->toBe(['start', 'success', 'success', 'success'])
        ->and(receivedByWaakr()[2])->toMatchArray([
            'signal' => 'success',
            'started_at' => '2026-11-12T09:01:00.250Z',
            'occurred_at' => '2026-11-12T09:01:01.750Z',
        ])
        ->and($this->day->received())->toBe($this->day->released());
});

it('sends the start of a run whose last one was slow, failed or did not run', function (Closure $lastRun) {
    $task = scheduledTask();

    $this->day->run($task);
    $lastRun($this->day->at('09:01:00.250'), $task);
    $before = count(receivedByWaakr());
    $this->day->at('09:02:00.250')->run($task);

    expect(receivedSignals(skip: $before))->toBe(['start', 'success'])
        ->and($this->day->received())->toBe($this->day->released());
})->with([
    'took 5 seconds' => [fn (SchedulerDay $day, Event $task) => $day->run($task, seconds: 5.0)],
    'failed' => [fn (SchedulerDay $day, Event $task) => $day->run($task, exitCode: 1)],
    'overlapped after it started' => [function (SchedulerDay $day, Event $task) {
        $day->begin($task);
        $day->overlap($task);
    }],
]);

it('only leaves out the start of a task that is due again within 2 minutes', function (string $cron, string $lastRun, string $thisRun, bool $leavesOut, ?int $grace = null) {
    $task = scheduledTask($cron)->waakr(grace: $grace);

    $this->day->at("{$lastRun}:00.250")->run($task);
    $this->day->at("{$thisRun}:00.250")->run($task);

    expect(receivedSignals(skip: 2))->toBe($leavesOut ? ['success'] : ['start', 'success']);
})->with([
    'every minute' => ['* * * * *', '09:00', '09:01', true],
    'every 2 minutes' => ['*/2 * * * *', '09:00', '09:02', true],
    'every 3 minutes' => ['*/3 * * * *', '09:00', '09:03', false],
    'hourly' => ['0 * * * *', '09:00', '10:00', false],
    'the last run before a long wait' => ['* 9-16 * * *', '16:58', '16:59', false],
    'a grace that passes before the task is due again' => ['* * * * *', '09:00', '09:01', false, 2],
    'a longer grace' => ['* * * * *', '09:00', '09:01', true, 3],
]);

it('reads the schedule in the timezone of the task', function () {
    $task = scheduledTask('* 9-17 * * *')->timezone('Europe/Amsterdam');

    $this->day->at('16:58:00.250')->run($task);
    $this->day->at('16:59:00.250')->run($task);

    expect(receivedSignals())->toBe(['start', 'success', 'start', 'success']);
});

it('always sends the start of a background task', function () {
    $task = scheduledTask()->runInBackground();

    foreach (range(1, 2) as $run) {
        event(new ScheduledTaskStarting($task));
        $task->exitCode = 0;
        event(new ScheduledBackgroundTaskFinished($task));
    }

    expect(receivedSignals())->toBe(['start', 'success', 'start', 'success']);
});

it('tells at once of a daily run that hangs while another server is skipped for it', function () {
    foreach (['03:00:00.250', '03:00:02.250'] as $time) {
        $this->day->at($time)->run(scheduledTask('0 3 * * *')->onOneServer());
    }

    $this->day->at('03:00:04.250', 'web-1')->begin(scheduledTask('0 3 * * *')->onOneServer());
    $this->day->at('03:00:04.500', 'web-2')->skip(scheduledTask('0 3 * * *')->onOneServer());

    expect($this->day->received())->toBe($this->day->released())
        ->and($this->day->released()[2]['ended'])->toBeNull();
});

it('tells at once of an hourly run that takes longer than its grace', function () {
    $task = scheduledTask('0 * * * *');

    $this->day->at('09:00:00.250')->run($task);
    $this->day->at('10:00:00.250')->begin($task);

    expect($this->day->received())->toBe($this->day->released());

    $this->day->at('10:10:00.250')->finish($task, seconds: 600.0);

    expect($this->day->received())->toBe($this->day->released());
});

it('tells of a run that died with its container, whose lock skips every run in the next one', function () {
    $this->day->at('09:00:00.250', 'container-1')->run(scheduledTask()->withoutOverlapping());
    $this->day->at('09:01:00.250', 'container-1')->begin(scheduledTask()->withoutOverlapping());

    File::deleteDirectory(storage_path());

    $this->day->at('09:02:00.250', 'container-2')->skip(scheduledTask()->withoutOverlapping());

    expect($this->day->received())->toBe($this->day->released())
        ->and(receivedSignals())->toBe(['start', 'success', 'start', 'skipped']);

    $this->day->at('09:03:00.250', 'container-2')->skip(scheduledTask()->withoutOverlapping());

    expect(receivedSignals(skip: 4))->toBe(['skipped']);
});

it('tells of a run that hangs, also when it finishes after all', function () {
    $hanging = scheduledTask()->withoutOverlapping();

    $this->day->at('09:00:00.250')->run(scheduledTask()->withoutOverlapping());
    $this->day->at('09:01:00.250')->begin($hanging);
    $this->day->at('09:02:00.250')->skip(scheduledTask()->withoutOverlapping());

    expect($this->day->received())->toBe($this->day->released());

    $this->day->at('09:02:30.250')->finish($hanging, seconds: 90.0);
    $this->day->at('09:03:00.250')->run(scheduledTask()->withoutOverlapping());
    $this->day->at('09:04:00.250')->run(scheduledTask()->withoutOverlapping());

    expect($this->day->received())->toBe($this->day->released())
        ->and(receivedSignals(skip: 2))->toBe(['start', 'skipped', 'success', 'start', 'success', 'success']);
});

it('tells of a run whose process was killed when the next one begins', function () {
    $this->day->at('09:00:00.250')->run(scheduledTask());
    $this->day->at('09:01:00.250')->begin(scheduledTask());
    $this->day->at('09:02:00.250')->run(scheduledTask());
    $this->day->at('09:03:00.250')->run(scheduledTask());

    expect($this->day->received())->toBe($this->day->released())
        ->and(receivedSignals(skip: 2))->toBe(['start', 'start', 'success', 'success']);
});

it('keeps a hanging run unfinished when an older one finishes after it began', function () {
    $older = scheduledTask();

    $this->day->at('09:00:00.250')->run(scheduledTask());
    $this->day->at('09:01:00.250')->begin($older);
    $this->day->at('09:02:00.250')->run(scheduledTask());
    $this->day->at('09:03:00.250')->begin(scheduledTask());
    $this->day->at('09:03:30.250')->finish($older, seconds: 150.0);
    $this->day->at('09:04:00.250')->run(scheduledTask());

    expect($this->day->received())->toBe($this->day->released());
});

it('keeps the runs of two servers apart', function () {
    foreach (['web-1', 'web-2'] as $server) {
        $this->day->at('09:00:00.250', $server)->run(scheduledTask());
    }

    $this->day->at('09:01:00.250', 'web-1')->begin(scheduledTask());
    $this->day->at('09:01:00.500', 'web-2')->run(scheduledTask());
    $this->day->at('09:02:00.250', 'web-2')->run(scheduledTask());

    expect(receivedSignals(skip: 4))->toBe(['success', 'success']);

    $this->day->at('09:02:00.250', 'web-1')->run(scheduledTask());

    expect($this->day->received())->toBe($this->day->released());
});

it('leaves a run on another server alone while it may still be short', function () {
    $running = scheduledTask()->withoutOverlapping();

    $this->day->at('09:00:00.250', 'web-1')->run(scheduledTask()->withoutOverlapping());
    $this->day->at('09:01:00.250', 'web-1')->begin($running);
    $this->day->at('09:01:00.500', 'web-2')->skip(scheduledTask()->withoutOverlapping());
    $this->day->at('09:01:01.250', 'web-1')->finish($running);

    expect(receivedSignals(skip: 2))->toBe(['skipped', 'success'])
        ->and($this->day->received())->toBe($this->day->released());
});

it('costs a short run one read and two writes, and a rarer task nothing', function (string $cron, array $operations) {
    $this->day->at('09:00:00.250')->run(scheduledTask($cron));

    $counted = [];
    Events::listen([RetrievingKey::class, RetrievingManyKeys::class], function () use (&$counted) {
        $counted[] = 'read';
    });
    Events::listen(WritingKey::class, function () use (&$counted) {
        $counted[] = 'write';
    });

    $this->day->at('09:01:00.250')->run(scheduledTask($cron));

    expect($counted)->toBe($operations);
})->with([
    'every minute' => ['* * * * *', ['read', 'write', 'write']],
    'hourly' => ['0 * * * *', []],
]);

it('says in every finish when the run began, at the very moment of its start', function (Closure $finish) {
    $task = scheduledTask();

    $this->day->begin($task);
    $finish($this->day->at('09:00:09.250'), $task);

    [$start, $end] = receivedByWaakr();

    expect($start['started_at'])->toBeNull()
        ->and($end['started_at'])->toBe($start['occurred_at'])
        ->and($end['occurred_at'])->toBe('2026-11-12T09:00:09.250Z');
})->with([
    'success' => [fn (SchedulerDay $day, Event $task) => $day->finish($task, seconds: 9.0)],
    'fail' => [fn (SchedulerDay $day, Event $task) => $day->finish($task, seconds: 9.0, exitCode: 1)],
]);

it('says when a background run began, unless an older Agent started it', function (Closure $keep, ?string $startedAt) {
    $task = scheduledTask()->runInBackground();

    event(new ScheduledTaskStarting($task));
    $keep($task, receivedByWaakr()[0]['run_id']);
    $task->exitCode = 0;
    event(new ScheduledBackgroundTaskFinished($task));

    expect(receivedByWaakr()[1])->toMatchArray(['signal' => 'success', 'started_at' => $startedAt, 'run_id' => receivedByWaakr()[0]['run_id']]);
})->with([
    'this Agent' => [fn () => null, '2026-11-12T09:00:00.250Z'],
    'an older Agent' => [
        fn (Event $task, string $runId) => app(Repository::class)->put("pingpong-agent:run-id:{$task->mutexName()}:web-1", $runId),
        null,
    ],
]);

it('keeps an undelivered finish with when it began, and leaves out the next start', function () {
    $task = scheduledTask();
    $this->day->run($task);

    Http::swap(new Factory);
    Http::fake([SHORT_RUN_CHECK_IN_URL => Http::response(status: 503)]);

    $this->day->at('09:01:00.250')->run($task);
    $this->day->at('09:02:00.250')->run($task);

    $kept = array_column(app(Outbox::class)->oldest(10), 'payload');

    expect(array_column($kept, 'signal'))->toBe(['success', 'success'])
        ->and($kept[0]['started_at'])->toBe('2026-11-12T09:01:00.250Z');
});

it('sends every start, throws nothing, logs nothing and asks once when the cache fails', function (Closure $break) {
    Log::spy();
    $break($this->mock(Repository::class));
    app()->forgetInstance(ReportScheduledTasks::class);

    foreach (['09:00:00.250', '09:01:00.250', '09:02:00.250'] as $time) {
        $this->day->at($time)->run(scheduledTask());
    }

    expect(receivedSignals())->toBe(['start', 'success', 'start', 'success', 'start', 'success']);

    Log::shouldNotHaveReceived('warning');
})->with([
    'it cannot be read' => [fn ($cache) => $cache->shouldReceive('getMultiple')->once()->andThrow(new RuntimeException('Connection refused'))],
    'it cannot be written' => [function ($cache) {
        $cache->shouldReceive('getMultiple')->once()->andReturnUsing(fn (array $keys) => array_fill_keys($keys, null));
        $cache->shouldReceive('put')->once()->andThrow(new RuntimeException('READONLY'));
    }],
    'it keeps nothing' => [function ($cache) {
        $cache->shouldReceive('getMultiple')->once()->andReturnUsing(fn (array $keys) => array_fill_keys($keys, null));
        $cache->shouldReceive('put')->once()->andReturnFalse();
    }],
    'it holds something else' => [function ($cache) {
        $cache->shouldReceive('getMultiple')->andReturnUsing(fn (array $keys) => array_fill_keys($keys, ['id' => 7]));
        $cache->shouldReceive('put')->andReturnTrue();
    }],
]);

it('sends the start again after the cache was cleared', function () {
    $this->day->at('09:00:00.250')->run(scheduledTask());
    $this->day->at('09:01:00.250')->run(scheduledTask());
    Cache::flush();
    $this->day->at('09:02:00.250')->run(scheduledTask());

    expect(receivedSignals())->toBe(['start', 'success', 'success', 'start', 'success']);
});

it('reports the tasks schedule:run runs every minute in one Check-in', function () {
    app(Schedule::class)->call(fn () => null)->name('prune')->everyMinute();

    $this->artisan('schedule:run')->assertSuccessful();
    $this->artisan('schedule:run')->assertSuccessful();

    expect(receivedSignals())->toBe(['start', 'success', 'success']);
});
