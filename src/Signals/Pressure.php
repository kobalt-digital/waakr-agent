<?php

namespace KobaltDigital\Waakr\Signals;

use KobaltDigital\Waakr\Contracts\MachineSignal;
use KobaltDigital\Waakr\Host;

/**
 * Pressure stall information: the percentage of the last minute in which
 * tasks waited on CPU, memory or IO.
 */
class Pressure implements MachineSignal
{
    public function __construct(private Host $host) {}

    public function name(): string
    {
        return 'pressure';
    }

    /** @return array{cpu_some: ?float, memory_some: ?float, memory_full: ?float, io_some: ?float, io_full: ?float}|null */
    public function collect(): ?array
    {
        return $this->host->pressure();
    }
}
