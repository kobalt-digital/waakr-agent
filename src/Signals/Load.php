<?php

namespace KobaltDigital\Waakr\Signals;

use KobaltDigital\Waakr\Contracts\MachineSignal;
use KobaltDigital\Waakr\Host;

class Load implements MachineSignal
{
    public function __construct(private Host $host) {}

    public function name(): string
    {
        return 'load';
    }

    /** @return array{'1m': float, '5m': float, '15m': float}|null */
    public function collect(): ?array
    {
        return $this->host->loadAverage();
    }
}
