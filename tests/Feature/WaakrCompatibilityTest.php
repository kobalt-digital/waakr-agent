<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use KobaltDigital\PingPong\Contracts\Collector as LegacyCollector;
use KobaltDigital\PingPong\Jobs\ReportQueueCanary as LegacyCanary;
use KobaltDigital\PingPong\Metrics as LegacyMetrics;
use KobaltDigital\PingPong\PingPongServiceProvider;
use KobaltDigital\PingPong\Signals\AppState as LegacyAppState;
use KobaltDigital\Waakr\Actions\CollectSignals;
use KobaltDigital\Waakr\Contracts\Collector;
use KobaltDigital\Waakr\Jobs\ReportQueueCanary;
use KobaltDigital\Waakr\Metrics;
use KobaltDigital\Waakr\Signals\AppState;
use KobaltDigital\Waakr\WaakrServiceProvider;

it('updates inherited production defaults without overriding explicit destinations', function (?string $published, ?string $legacy, ?string $current, string $expected): void {
    config()->set('pingpong-agent', ['endpoint' => $published, 'enabled' => false, 'key' => 'existing']);

    $settings = withEnv([
        'PINGPONG_ENDPOINT' => $legacy,
        'WAAKR_ENDPOINT' => $current,
    ], fn () => require __DIR__.'/../../config/waakr-agent.php');

    expect($settings)->toMatchArray(['endpoint' => $expected, 'enabled' => false, 'key' => 'existing']);
})->with([
    'new install' => [null, null, null, 'https://ping.waakr.com'],
    'original published default' => ['https://pingpong.kobaltdigital.nl', null, null, 'https://ping.waakr.com'],
    'previous API default' => ['https://api.waakr.com/', null, null, 'https://ping.waakr.com'],
    'explicit original address' => ['https://pingpong.kobaltdigital.nl', 'https://pingpong.kobaltdigital.nl', null, 'https://pingpong.kobaltdigital.nl'],
    'explicit staging address' => ['https://pingpong.kobaltdigital.nl', 'https://staging.example', null, 'https://staging.example'],
    'published custom path' => ['https://api.waakr.com/custom', 'https://other.example', null, 'https://api.waakr.com/custom'],
    'Waakr override' => ['https://custom.example', 'https://other.example', 'https://new.example', 'https://new.example'],
]);

it('discovers the Waakr provider and schedules just one tick with both provider names', function (): void {
    $manifest = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true);
    expect($manifest['extra']['laravel']['providers'])->toBe([WaakrServiceProvider::class]);

    config()->set('waakr-agent.key', 'waakr_agent_test');
    app()->register(PingPongServiceProvider::class);

    $ticks = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command, ':ping'));

    expect($ticks)->toHaveCount(1)
        ->and($ticks->first()->command)->toContain('waakr:ping')
        ->and(app()->call(fn (LegacyMetrics $metrics) => $metrics))->toBe(app(Metrics::class));
});

it('collects signals from both published configurations and the original contract', function (): void {
    expect(config('waakr-agent.signals'))->toContain(AppState::class);

    $custom = new class implements LegacyCollector
    {
        public function name(): string
        {
            return 'custom';
        }

        public function collect(): array
        {
            return ['ok' => true];
        }
    };

    app()->instance($custom::class, $custom);
    config()->set('pingpong-agent.signals', [LegacyAppState::class, $custom::class]);

    expect($custom)->toBeInstanceOf(Collector::class)
        ->and(app(CollectSignals::class)->execute())->toHaveKeys(['app', 'custom']);
});

it('allows workers on either release to read the queue canary', function (): void {
    config()->set('waakr-agent.key', 'waakr_agent_test');
    Http::fake(['https://ping.waakr.com/api/agent/canary' => Http::response()]);

    $serialized = serialize(new LegacyCanary('original', '2026-09-25T12:00:00.250Z', 'web-01'));
    $job = unserialize($serialized);

    expect($serialized)->toContain(LegacyCanary::class)
        ->and($job)->toBeInstanceOf(ReportQueueCanary::class);

    app()->call([$job, 'handle']);

    Http::assertSent(fn (Request $request) => $request['canary_id'] === 'original');
});
