<?php

namespace KobaltDigital\Waakr\Tests\Fakes;

use KobaltDigital\Waakr\Delivery\Pause;

class FakePause extends Pause
{
    private float $now = 1000.0;

    public function passes(float $seconds): void
    {
        $this->now += $seconds;
    }

    protected function seconds(): float
    {
        return $this->now;
    }
}
