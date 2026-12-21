<?php

use KobaltDigital\Waakr\Host;
use KobaltDigital\Waakr\Machine\ProcessReport;
use KobaltDigital\Waakr\Machine\ProcessTable;
use KobaltDigital\Waakr\Machine\Users;

it('shares the machine readings and process report contract with the Linux binary', function () {
    $fixture = json_decode(file_get_contents(__DIR__.'/../../../machine/contract/linux.json'), true, flags: JSON_THROW_ON_ERROR);
    $host = new Host;
    $table = new ProcessTable;

    expect($host->parseCpuTimes($fixture['stat']))->toBe($fixture['cpu'])
        ->and($host->parseMemInfo($fixture['meminfo']))->toBe($fixture['memory'])
        ->and($host->parseUpgradableSummary($fixture['apt']))->toBe($fixture['updates']);

    foreach ($fixture['names'] as [$command, $arguments, $expected]) {
        expect($table->normalizeName($command, $arguments))->toBe($expected);
    }

    $passwd = tempnam(sys_get_temp_dir(), 'machine-passwd');
    file_put_contents($passwd, $fixture['passwd']);

    try {
        $report = (new ProcessReport(new Users($passwd, usePosix: false)))->build(
            $fixture['processes'], $fixture['previous'], 1000, 5000, true,
            ['idle'], [['user' => 'shop', 'process' => 'redis-server']],
        );

        expect($report['report'])->toEqual($fixture['report']);
    } finally {
        unlink($passwd);
    }
});
