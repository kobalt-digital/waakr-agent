<?php

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use KobaltDigital\Waakr\Actions\CollectSignals;
use KobaltDigital\Waakr\DatabaseProbe;
use KobaltDigital\Waakr\Signals\Database;
use KobaltDigital\Waakr\Signals\FailedJobs;
use KobaltDigital\Waakr\Signals\Queue;

it('reports the database as reachable with its latency', function () {
    $signal = app(Database::class)->collect();

    expect($signal['reachable'])->toBeTrue()
        ->and($signal['latency_ms'])->toBeFloat()->toBeGreaterThanOrEqual(0)
        ->and($signal['error'])->toBeNull();
});

it('reports an unreachable database as a fact', function () {
    config()->set('database.connections.testing.database', '/nonexistent/waakr.sqlite');

    DB::purge();

    $signal = app(Database::class)->collect();

    expect($signal['reachable'])->toBeFalse()
        ->and($signal['latency_ms'])->toBeNull()
        ->and($signal['error'])->toContain('waakr.sqlite');
});

it('keeps the error short enough for Waakr to store', function () {
    config()->set('database.connections.testing.database', '/nonexistent/'.str_repeat('a', 300).'.sqlite');

    DB::purge();

    $signal = app(Database::class)->collect();

    expect($signal['reachable'])->toBeFalse()
        ->and(mb_strlen($signal['error']))->toBeLessThanOrEqual(255);
});

it('connects to a dead database once per tick, however many signals need it', function () {
    config()->set('database.default', 'mysql');
    config()->set('queue.default', 'database');
    config()->set('queue.failed.database', 'mysql');
    config()->set('waakr-agent.signals', [Database::class, FailedJobs::class, Queue::class]);

    $attempts = 0;

    $deadDatabase = function (array $config) use (&$attempts) {
        return new MySqlConnection(function () use (&$attempts) {
            $attempts++;

            throw new PDOException('SQLSTATE[HY000] [2002] Connection timed out');
        }, 'app', '', $config);
    };

    app('db')->extend('mysql', $deadDatabase);
    app('db')->extend(DatabaseProbe::CONNECTION_NAME, $deadDatabase);

    expect(app(CollectSignals::class)->execute())->toBe([
        'database' => [
            'reachable' => false,
            'latency_ms' => null,
            'error' => 'SQLSTATE[HY000] [2002] Connection timed out',
        ],
        'failed_jobs' => [
            'new' => null,
            'error' => 'SQLSTATE[HY000] [2002] Connection timed out',
        ],
        'queue' => [
            'connection' => 'database',
            'driver' => 'database',
            'canary_id' => null,
            'error' => 'SQLSTATE[HY000] [2002] Connection timed out',
        ],
    ])->and($attempts)->toBe(1);
});
