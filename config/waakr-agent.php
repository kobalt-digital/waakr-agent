<?php

use KobaltDigital\Waakr\Signals;

$legacy = config()->array('pingpong-agent', []);

// Older published configs include a production fallback even when no
// endpoint was set. Keep explicit environment values and custom routes.
$endpoint = $legacy['endpoint'] ?? null;
if (is_string($endpoint) && in_array(rtrim($endpoint, '/'), ['https://pingpong.kobaltdigital.nl', 'https://api.waakr.com'], true)) {
    $endpoint = null;
}

return [

    /*
     * Switch the Agent off without removing the key. It is also silent
     * while the app runs its unit tests, whatever this says.
     */
    'enabled' => env('WAAKR_ENABLED', $legacy['enabled'] ?? env('PINGPONG_ENABLED', true)),

    /*
     * Where Waakr lives. Only change this to point an app at a local or
     * staging Waakr.
     */
    'endpoint' => env('WAAKR_ENDPOINT', $endpoint ?? env('PINGPONG_ENDPOINT', 'https://ping.waakr.com')),

    /*
     * The Agent key of this app's Monitor, shown once when it is created in
     * Waakr. Without a key the Agent sends nothing and schedules nothing.
     */
    'key' => env('WAAKR_KEY', $legacy['key'] ?? env('PINGPONG_KEY')),

    /*
     * How often the scheduler sends a tick, in minutes. Must divide 60, so
     * 1, 2, 3, 4, 5, 6, 10, 12, 15, 20 or 30. Any other value ticks every
     * minute.
     */
    'tick_minutes' => env('WAAKR_TICK_MINUTES', $legacy['tick_minutes'] ?? env('PINGPONG_TICK_MINUTES', 1)),

    /*
     * The stable name of the instances this app runs as, so Waakr keeps
     * them as one server while each new one gets another hostname. The
     * Agent finds it by itself on ECS and for a Kubernetes Deployment; set
     * it on any other platform that replaces its instances on every deploy.
     */
    'fleet' => env('WAAKR_FLEET', $legacy['fleet'] ?? env('PINGPONG_FLEET')),

    /*
     * Health signals the tick carries, one class per signal. Remove one to
     * stop sending it. Checks report their own failure and platform facts
     * leave themselves out, so a collector never needs removing because the
     * server lacks something.
     */
    'signals' => $legacy['signals'] ?? [
        Signals\Database::class,
        Signals\Cache::class,
        Signals\Disk::class,
        Signals\FailedJobs::class,
        Signals\Queue::class,
        Signals\Load::class,
        Signals\Memory::class,
        Signals\Cpu::class,
        Signals\Pressure::class,
        Signals\HostState::class,
        Signals\AppState::class,
        Signals\Pm2::class,
        Signals\Supervisor::class,
        Signals\Flare::class,
    ],

];
