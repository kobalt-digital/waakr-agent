<?php

namespace KobaltDigital\Waakr\Scheduling;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;

/**
 * The tasks in the app's schedule as Waakr knows them. Waakr archives
 * a task that is missing from the list. A task limited to other environments
 * never runs here, so listing it would have Waakr report every run as missed.
 */
class ScheduleManifest
{
    public function __construct(
        private Schedule $schedule,
        private ScheduledTasks $tasks,
        private Application $app,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        $environment = $this->app->environment();

        return array_values(collect($this->schedule->events())
            ->filter(fn (Event $event) => $event->runsInEnvironment($environment))
            ->map(fn (Event $event) => $this->tasks->find($event))
            ->filter()
            ->unique(fn (ScheduledTask $task) => $task->slug)
            ->sortBy(fn (ScheduledTask $task) => $task->slug)
            ->map(fn (ScheduledTask $task) => $task->toManifestEntry())
            ->all());
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    public function hash(array $entries): string
    {
        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }
}
