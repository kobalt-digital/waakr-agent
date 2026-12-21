<?php

namespace KobaltDigital\PingPong;

use Illuminate\Support\ServiceProvider;
use KobaltDigital\Waakr\WaakrServiceProvider;

class PingPongServiceProvider extends ServiceProvider
{
    public const LOCK_EXPIRES_AFTER_MINUTES = WaakrServiceProvider::LOCK_EXPIRES_AFTER_MINUTES;

    public function register(): void
    {
        // A manually registered provider can coexist with package discovery.
        $this->app->register(WaakrServiceProvider::class);
    }
}
