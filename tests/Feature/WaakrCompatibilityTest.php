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
