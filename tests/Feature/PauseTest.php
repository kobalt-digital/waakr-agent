<?php

use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use KobaltDigital\Waakr\Actions\SendTick;
use KobaltDigital\Waakr\Delivery\Connectivity;
use KobaltDigital\Waakr\Delivery\Outbox;
use KobaltDigital\Waakr\Delivery\Pause;
use KobaltDigital\Waakr\Scheduling\ReportScheduledTasks;
use KobaltDigital\Waakr\Tests\Fakes\FakePause;

beforeEach(function () {
    config()->set('waakr-agent.key', 'waakr_agent_test');

    $this->pause = new FakePause;
    $this->answers = [];
    $this->tried = [];

    app()->instance(Pause::class, $this->pause);

    // The scheduler subscriber already holds a Transport with the real one.
    app()->forgetInstance(ReportScheduledTasks::class);

    useSettledStorage();

    Http::fake([
        'https://ping.waakr.com/api/agent/check-in' => function (Request $request) {
            $this->tried[] = $request->data();

            return answer(array_shift($this->answers) ?? 200);
        },
        'https://ping.waakr.com/api/agent/tick' => fn () => answer($this->tick ?? 200),
    ]);
});

function answer(int|string $answer): mixed
{
    return is_string($answer) ? throw new ConnectionException($answer) : Http::response(status: $answer);
}

/**
 * A server that has had its directory since long before this process.
 */
function useSettledStorage(): void
{
    $server = storage_path('framework/waakr-agent/'.gethostname());

    File::ensureDirectoryExists($server);

    touch(dirname($server), time() - 86400);
}

const TIMED_OUT = 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received';

function runTaskNamed(string $name): void
{
    $task = app(Schedule::class)->command($name)->everyMinute();

    event(new ScheduledTaskStarting($task));

    $task->exitCode = 0;

    event(new ScheduledTaskFinished($task, 0.5));
}

/**
 * @param  array<int, array<string, mixed>>  $checkIns
 * @return array<int, string>
 */
function signals(array $checkIns): array
{
    return array_map(fn (array $checkIn) => "{$checkIn['slug']} {$checkIn['signal']}", $checkIns);
}

function waiting(): array
{
    return array_column(app(Outbox::class)->oldest(Outbox::MAX_ENTRIES), 'payload');
}

it('tries no more Check-ins after two in a row went unanswered, and keeps them all in order', function (string $error) {
    $this->answers = array_fill(0, 10, $error);

    foreach (['a', 'b', 'c'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(2)
        ->and(signals(waiting()))->toBe(['a start', 'a success', 'b start', 'b success', 'c start', 'c success'])
        ->and(app(Connectivity::class)->report()['failed_attempts'])->toBe(2);
})->with([
    'timeout' => TIMED_OUT,
    'connect timeout' => 'cURL error 28: Connection timed out after 2001 milliseconds',
    'refused' => 'cURL error 7: Failed to connect to ping.waakr.com port 443',
]);

it('goes on trying when the two failures were not in a row', function () {
    $this->answers = [TIMED_OUT, 200, TIMED_OUT, 422, TIMED_OUT, 503];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(8);
});

it('goes on trying a Waakr that answers with an error', function (int $status) {
    $this->answers = array_fill(0, 6, $status);

    foreach (['a', 'b', 'c'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(6);
})->with([401, 422, 429, 500, 503]);

it('tries one Check-in after a minute, and waits again when that goes unanswered too', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');
    $this->pause->passes(59.9);
    runTaskNamed('b');

    expect($this->tried)->toHaveCount(2);

    $this->pause->passes(0.1);
    runTaskNamed('c');

    expect($this->tried)->toHaveCount(3)
        ->and(waiting())->toHaveCount(6);
});

it('sends directly again once Waakr answered after the pause', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');
    $this->pause->passes(60);
    runTaskNamed('b');
    runTaskNamed('c');

    expect(signals($this->tried))->toBe(['a start', 'a success', 'b start', 'b success', 'c start', 'c success'])
        ->and(signals(waiting()))->toBe(['a start', 'a success']);
});

it('sends the tick during a pause and replays every kept Check-in once, with its own run and times', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    foreach (['a' => '09:42:07.250', 'b' => '09:42:09.500'] as $name => $time) {
        Date::setTestNow(Date::parse("2026-11-12 {$time}", 'UTC'));
        runTaskNamed($name);
    }

    $kept = waiting();
    $this->tried = [];

    Date::setTestNow(Date::parse('2026-11-12 09:43:00', 'UTC'));

    expect($this->pause->isActive())->toBeTrue()
        ->and(app(SendTick::class)->execute())->toBeTrue()
        ->and($this->pause->isActive())->toBeFalse()
        ->and(waiting())->toBeEmpty()
        ->and(array_map(fn (array $checkIn) => array_intersect_key($checkIn, $kept[0]), $this->tried))->toBe($kept)
        ->and($this->tried[2]['occurred_at'])->toBe('2026-11-12T09:42:09.500Z')
        ->and($this->tried[3]['run_id'])->toBe($this->tried[2]['run_id']);
});

it('tries the tick every time, also when it keeps failing during a pause', function () {
    $this->tick = TIMED_OUT;

    foreach (range(1, 4) as $minute) {
        app(SendTick::class)->execute();
    }

    Http::assertSentCount(0);
    expect(app(Connectivity::class)->report()['failed_attempts'])->toBe(4);
});

it('tries during a pause when the outbox was emptied by a tick of another process', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');

    foreach (app(Outbox::class)->oldest(10) as $entry) {
        app(Outbox::class)->remove($entry['id']);
    }

    runTaskNamed('b');

    expect($this->tried)->toHaveCount(4)
        ->and(waiting())->toBeEmpty();
});

it('goes on trying when Check-ins cannot be kept, so none is lost without an attempt', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    useUnwritableStorage();

    foreach (['a', 'b', 'c'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(6);
});

it('goes on trying when the outbox can be read but not written', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');

    chmod(storage_path('framework/waakr-agent/'.gethostname().'/outbox.json'), 0444);

    runTaskNamed('b');

    expect($this->tried)->toHaveCount(4);
})->skipOnWindows();

it('never pauses a second process on what the first one met', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');

    expect($this->pause->isActive())->toBeTrue()
        ->and((new Pause)->isActive())->toBeFalse();
});

it('goes on trying in a container that began with this scheduler, since its outbox ends with it', function () {
    $this->answers = array_fill(0, 6, TIMED_OUT);

    File::deleteDirectory(storage_path('framework'));

    foreach (['a', 'b', 'c'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(6);
});

it('goes on trying when only other servers kept their storage, as with a new hostname on a shared volume', function () {
    $this->answers = array_fill(0, 6, TIMED_OUT);

    $servers = storage_path('framework/waakr-agent');
    File::deleteDirectory($servers.'/'.gethostname());
    File::ensureDirectoryExists("{$servers}/another-server");
    touch($servers, time() - 86400);

    foreach (['a', 'b', 'c'] as $name) {
        runTaskNamed($name);
    }

    expect($this->tried)->toHaveCount(6);
});

it('lets the reported gap last until the last Check-in it kept, without counting an attempt', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    Date::setTestNow(Date::parse('2026-11-12 09:42:07', 'UTC'));
    runTaskNamed('a');

    Date::setTestNow(Date::parse('2026-11-12 09:42:55', 'UTC'));
    runTaskNamed('b');

    expect(app(Connectivity::class)->report())->toMatchArray([
        'unreachable_since' => '2026-11-12T09:42:07Z',
        'unreachable_until' => '2026-11-12T09:42:55Z',
        'failed_attempts' => 2,
        'last_error' => 'timeout',
    ]);
});

it('tries again during a pause once a tick of another process got through, also while older Check-ins wait', function () {
    $this->answers = [TIMED_OUT, TIMED_OUT];

    runTaskNamed('a');

    $connectivity = app(Connectivity::class);
    $connectivity->clear($connectivity->report());

    runTaskNamed('b');

    expect($this->tried)->toHaveCount(4)
        ->and(signals(waiting()))->toBe(['a start', 'a success'])
        ->and($connectivity->report())->toBeNull();
});
