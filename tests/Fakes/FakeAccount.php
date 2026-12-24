<?php

namespace KobaltDigital\Waakr\Tests\Fakes;

use KobaltDigital\Waakr\Account;

class FakeAccount extends Account
{
    public function __construct(private ?string $name = 'shop') {}

    public function name(): ?string
    {
        return $this->name;
    }
}
