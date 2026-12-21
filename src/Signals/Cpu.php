<?php

namespace KobaltDigital\Waakr\Signals;

use KobaltDigital\Waakr\Contracts\MachineSignal;
use KobaltDigital\Waakr\Host;

/**
 * CPU time since boot, in jiffies. Waakr takes the difference between two
 * ticks of the same server.
 */
class Cpu implements MachineSignal
{
    public function __construct(private Host $host) {}

    public function name(): string
    {
        return 'cpu';
    }

    /** @return array{user: int, nice: int, system: int, idle: int, iowait: int, irq: int, softirq: int, steal: int}|null */
    public function collect(): ?array
    {
        return $this->host->cpuTimes();
    }
}
